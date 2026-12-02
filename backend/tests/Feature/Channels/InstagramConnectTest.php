<?php

namespace Tests\Feature\Channels;

use App\Connect\ConnectSessionTokenService;
use App\Models\Channel;
use App\Models\ConnectSession;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstagramConnectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sinapsa.meta.app_id' => 'app-1',
            'sinapsa.meta.app_secret' => 'secret-1',
            'sinapsa.meta.ig_embedded_signup_config_id' => 'cfg-ig',
        ]);
    }

    private function connectSession(array $types = ['instagram']): array
    {
        $workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $session = ConnectSession::create([
            'workspace_id' => $workspace->id,
            'jti' => ConnectSessionTokenService::newJti(),
            'allowed_channel_types' => $types,
            'end_user_id' => 'u-123',
            'status' => ConnectSession::STATUS_PENDING,
            'expires_at' => now()->addMinutes(15),
        ]);

        return [$workspace, $session, app(ConnectSessionTokenService::class)->issue($session)];
    }

    private function fakeMeta(array $pages): void
    {
        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'suat-token']),
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => $pages]),
            'graph.facebook.com/*/subscribed_apps*' => Http::response(['success' => true]),
        ]);
    }

    public function test_info_exposes_instagram_config_id(): void
    {
        [, , $jwt] = $this->connectSession();

        $this->getJson("/api/v1/connect-sessions/{$jwt}/info")
            ->assertOk()
            ->assertJsonPath('meta.ig_embedded_signup_config_id', 'cfg-ig');
    }

    public function test_complete_connects_instagram_profile(): void
    {
        [$workspace, $session, $jwt] = $this->connectSession();
        $this->fakeMeta([
            [
                'id' => 'page-1',
                'name' => 'Sinapsa',
                'access_token' => 'page-token-1',
                'instagram_business_account' => ['id' => 'ig-1', 'username' => 'marca'],
            ],
            // Página sin Instagram: se ignora
            ['id' => 'page-2', 'name' => 'Otra', 'access_token' => 'page-token-2'],
        ]);

        $this->postJson("/api/v1/connect-sessions/{$jwt}/complete", [
            'channel_type' => 'instagram',
            'code' => 'code-1',
        ])->assertOk()->assertJsonPath('channel.external_id', 'ig-1');

        $channel = Channel::withoutGlobalScopes()->where('workspace_id', $workspace->id)->sole();
        $this->assertSame('instagram', $channel->type->value ?? $channel->type);
        $this->assertSame('page-1', $channel->meta_business_id);
        $this->assertSame('Instagram @marca', $channel->display_name);
        $this->assertSame('u-123', $channel->end_user_id);
        $this->assertSame('page-token-1', $channel->getAccessToken());
        $this->assertSame(ConnectSession::STATUS_COMPLETED, $session->refresh()->status);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/page-1/subscribed_apps')
            && str_contains($r->url(), 'subscribed_fields=messages')
            && $r->hasHeader('Authorization', 'Bearer page-token-1'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/page-2/'));
        // El token de usuario se pasa a larga duración antes de pedir las páginas
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'grant_type=fb_exchange_token'));
    }

    public function test_complete_fails_when_no_instagram_profile_was_shared(): void
    {
        [, $session, $jwt] = $this->connectSession();
        $this->fakeMeta([['id' => 'page-2', 'name' => 'Otra', 'access_token' => 'page-token-2']]);

        $this->postJson("/api/v1/connect-sessions/{$jwt}/complete", [
            'channel_type' => 'instagram',
            'code' => 'code-1',
        ])->assertStatus(422)->assertJsonPath('error.code', 'connect_failed');

        $this->assertSame(ConnectSession::STATUS_FAILED, $session->refresh()->status);
        $this->assertSame(0, Channel::withoutGlobalScopes()->count());
    }

    public function test_instagram_requires_code(): void
    {
        [, , $jwt] = $this->connectSession();

        $this->postJson("/api/v1/connect-sessions/{$jwt}/complete", ['channel_type' => 'instagram'])
            ->assertStatus(422);
    }
}
