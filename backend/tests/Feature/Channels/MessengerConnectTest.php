<?php

namespace Tests\Feature\Channels;

use App\Connect\ConnectSessionTokenService;
use App\Jobs\ProcessIncomingMetaWebhook;
use App\Models\Channel;
use App\Models\ConnectSession;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Conectar páginas de Facebook para Messenger desde la ventana de conexión. */
class MessengerConnectTest extends TestCase
{
    use RefreshDatabase;

    private const PERMS = ['pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'business_management'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sinapsa.meta.app_id' => 'app-1',
            'sinapsa.meta.app_secret' => 'secret-1',
            'sinapsa.meta.messenger_config_id' => 'cfg-msg',
        ]);
    }

    private function connectSession(array $types = ['messenger']): array
    {
        $workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $session = ConnectSession::create([
            'workspace_id' => $workspace->id,
            'jti' => ConnectSessionTokenService::newJti(),
            'allowed_channel_types' => $types,
            'end_user_id' => 'u-123',
            'client_metadata' => ['plan' => 'pro'],
            'status' => ConnectSession::STATUS_PENDING,
            'expires_at' => now()->addMinutes(60),
        ]);

        return [$workspace, $session, app(ConnectSessionTokenService::class)->issue($session)];
    }

    private function fakeMeta(array $pages, array $perms = self::PERMS, int $subscribeStatus = 200): void
    {
        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'long-user-token']),
            'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => 'app-1']]),
            'graph.facebook.com/*/me/permissions*' => Http::response(['data' => array_map(fn ($p) => ['permission' => $p, 'status' => 'granted'], $perms)]),
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => $pages]),
            'graph.facebook.com/*/subscribed_apps*' => Http::response($subscribeStatus === 200 ? ['success' => true] : ['error' => ['code' => 200, 'message' => 'Permissions error']], $subscribeStatus),
        ]);
    }

    private function complete(string $jwt, array $body = ['channel_type' => 'messenger', 'access_token' => 'short-user-token'])
    {
        return $this->postJson("/api/v1/connect-sessions/{$jwt}/complete", $body);
    }

    public function test_info_exposes_messenger_config_id(): void
    {
        [, , $jwt] = $this->connectSession();

        $this->getJson("/api/v1/connect-sessions/{$jwt}/info")->assertOk()->assertJsonPath('meta.messenger_config_id', 'cfg-msg');
    }

    public function test_connects_every_shared_page(): void
    {
        Queue::fake();
        [$workspace, $session, $jwt] = $this->connectSession();
        $this->fakeMeta([
            ['id' => 'page-1', 'name' => 'Tienda Ana', 'access_token' => 'page-token-1'],
            ['id' => 'page-2', 'name' => 'Ana Eventos', 'access_token' => 'page-token-2'],
        ]);

        $this->complete($jwt)
            ->assertOk()
            ->assertJsonPath('channel.type', 'messenger')
            ->assertJsonPath('channel.external_id', 'page-1')
            ->assertJsonPath('channel.display_name', 'Messenger Tienda Ana');

        $channels = Channel::withoutGlobalScopes()->where('workspace_id', $workspace->id)->orderBy('id')->get();
        $this->assertSame(['page-1', 'page-2'], $channels->pluck('external_id')->all());
        foreach ($channels as $i => $c) {
            $this->assertSame('messenger', $c->type->value ?? $c->type);
            $this->assertSame('page-token-' . ($i + 1), $c->getAccessToken());
            $this->assertNull($c->token_expires_at);
            $this->assertSame('u-123', $c->end_user_id);
            $this->assertSame(['plan' => 'pro'], $c->client_metadata);
            $this->assertSame('facebook_login_for_business', $c->config['connected_via']);
        }
        $this->assertSame(ConnectSession::STATUS_COMPLETED, $session->refresh()->status);
        $this->assertSame($channels[0]->id, $session->completed_channel_id);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/debug_token') && str_contains($r->url(), 'input_token=short-user-token'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'grant_type=fb_exchange_token'));
        foreach (['1', '2'] as $n) {
            Http::assertSent(fn (Request $r) => str_contains($r->url(), "/page-{$n}/subscribed_apps")
                && str_contains(urldecode($r->url()), 'subscribed_fields=messages,messaging_postbacks,message_reactions')
                // messaging_seen es de Instagram; en páginas Meta responde #100
                && ! str_contains($r->url(), 'messaging_seen')
                && $r->hasHeader('Authorization', "Bearer page-token-{$n}"));
        }
    }

    public function test_connecting_the_same_page_again_reuses_the_channel(): void
    {
        [$workspace, , $jwt] = $this->connectSession();
        $this->fakeMeta([['id' => 'page-1', 'name' => 'Tienda Ana', 'access_token' => 'page-token-new']]);
        $old = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id, 'type' => 'messenger', 'external_id' => 'page-1',
            'display_name' => 'Messenger viejo', 'status' => Channel::STATUS_ERROR,
        ]);

        $this->complete($jwt)->assertOk()->assertJsonPath('channel.id', $old->id);

        $old->refresh();
        $this->assertSame(Channel::STATUS_CONNECTED, $old->status);
        $this->assertSame('page-token-new', $old->getAccessToken());
        $this->assertSame(1, Channel::withoutGlobalScopes()->count());
    }

    public function test_fails_without_pages_messaging_permission(): void
    {
        [, $session, $jwt] = $this->connectSession();
        $this->fakeMeta([['id' => 'page-1', 'name' => 'Tienda', 'access_token' => 't']], ['pages_show_list']);

        $this->complete($jwt)->assertStatus(422)->assertJsonPath('error.code', 'connect_failed')
            ->assertJsonPath('error.message', fn ($m) => str_contains($m, 'permiso'));

        $this->assertSame(ConnectSession::STATUS_FAILED, $session->refresh()->status);
        $this->assertSame(0, Channel::withoutGlobalScopes()->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/accounts'));
    }

    public function test_fails_when_no_page_was_chosen(): void
    {
        [, $session, $jwt] = $this->connectSession();
        $this->fakeMeta([]);

        $this->complete($jwt)->assertStatus(422)->assertJsonPath('error.message', fn ($m) => str_contains($m, 'ninguna página'));
        $this->assertSame(ConnectSession::STATUS_FAILED, $session->refresh()->status);
    }

    public function test_fails_if_meta_does_not_let_subscribe_the_page(): void
    {
        [, $session, $jwt] = $this->connectSession();
        $this->fakeMeta([['id' => 'page-1', 'name' => 'Tienda', 'access_token' => 't']], subscribeStatus: 403);

        $this->complete($jwt)->assertStatus(422)->assertJsonPath('error.code', 'connect_failed');
        $this->assertSame(0, Channel::withoutGlobalScopes()->count());
        $this->assertSame(ConnectSession::STATUS_FAILED, $session->refresh()->status);
    }

    public function test_rejects_token_from_another_app(): void
    {
        [, , $jwt] = $this->connectSession();
        Http::fake(['graph.facebook.com/*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'app_id' => 'otra-app']])]);

        $this->complete($jwt)->assertStatus(422);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/accounts'));
    }

    public function test_session_without_messenger_cannot_connect_it(): void
    {
        [, , $jwt] = $this->connectSession(['instagram']);
        Http::fake();

        $this->complete($jwt)->assertStatus(403)->assertJsonPath('error.code', 'channel_type_not_allowed');
        Http::assertNothingSent();
    }

    public function test_requires_a_token_or_code(): void
    {
        [, , $jwt] = $this->connectSession();

        $this->complete($jwt, ['channel_type' => 'messenger'])->assertStatus(422);
    }

    public static function webhookUrls(): array
    {
        // En la app de Meta el webhook de páginas apunta a /instagram
        return [['/webhooks/meta/messenger'], ['/webhooks/meta/instagram']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('webhookUrls')]
    public function test_messages_to_the_connected_page_reach_the_channel(string $url): void
    {
        Queue::fake();
        [$workspace, , $jwt] = $this->connectSession();
        $this->fakeMeta([['id' => 'page-1', 'name' => 'Tienda Ana', 'access_token' => 'page-token-1']]);
        $channelId = $this->complete($jwt)->json('channel.id');

        $raw = json_encode([
            'object' => 'page',
            'entry' => [[
                'id' => 'page-1',
                'time' => now()->getTimestampMs(),
                'messaging' => [[
                    'sender' => ['id' => 'psid-9'],
                    'recipient' => ['id' => 'page-1'],
                    'timestamp' => now()->getTimestampMs(),
                    'message' => ['mid' => 'm_1', 'text' => 'Hola, ¿tienen stock?'],
                ]],
            ]],
        ]);
        $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $raw, 'secret-1'),
        ], $raw)->assertOk();

        Queue::assertPushed(ProcessIncomingMetaWebhook::class, fn ($job) => $job->channelId === $channelId && $job->channelType === 'messenger');
    }
}
