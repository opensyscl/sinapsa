<?php

namespace Tests\Feature\Channels;

use App\Connect\ConnectSessionTokenService;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\ConnectSession;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstagramBusinessLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sinapsa.instagram_login.app_id' => 'ig-app',
            'sinapsa.instagram_login.app_secret' => 'ig-secret',
            'sinapsa.instagram_login.redirect_uri' => 'https://api.test/api/oauth/instagram/callback',
            'sinapsa.connect.hosted_url_base' => 'https://app.test',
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

    private function fakeInstagram(?array $permissions = null): void
    {
        $short = ['access_token' => 'short-tok', 'user_id' => 111];
        if ($permissions !== null) {
            $short['permissions'] = $permissions;
        }
        Http::fake([
            'api.instagram.com/oauth/access_token' => Http::response($short),
            'graph.instagram.com/access_token*' => Http::response(['access_token' => 'long-tok', 'expires_in' => 5184000]),
            'graph.instagram.com/*/me/subscribed_apps*' => Http::response(['success' => true]),
            'graph.instagram.com/*/me*' => Http::response(['user_id' => '17841400000000001', 'username' => 'tienda', 'account_type' => 'BUSINESS']),
        ]);
    }

    public function test_info_says_if_instagram_login_is_enabled(): void
    {
        [, , $jwt] = $this->connectSession();

        $this->getJson("/api/v1/connect-sessions/{$jwt}/info")
            ->assertOk()
            ->assertJsonPath('instagram_login.enabled', true)
            ->assertJsonPath('app.name', 'Cliente A');
    }

    public function test_authorize_returns_instagram_url_with_state(): void
    {
        [, , $jwt] = $this->connectSession();

        $url = $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")
            ->assertOk()
            ->json('url');

        $this->assertStringStartsWith('https://www.instagram.com/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('ig-app', $q['client_id']);
        $this->assertSame($jwt, $q['state']);
        $this->assertStringContainsString('instagram_business_manage_messages', $q['scope']);
        // Comentarios apagados por defecto: pedirlo sin aprobación de Meta rompe el alta
        $this->assertStringNotContainsString('instagram_business_manage_comments', $q['scope']);
    }

    public function test_authorize_asks_for_comments_when_enabled(): void
    {
        config(['sinapsa.instagram_login.comments_enabled' => true]);
        [, , $jwt] = $this->connectSession();

        $url = $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringContainsString('instagram_business_manage_comments', $q['scope']);
    }

    public function test_callback_with_comments_enabled_subscribes_comments(): void
    {
        config(['sinapsa.instagram_login.comments_enabled' => true]);
        $this->fakeInstagram();
        [, , $jwt] = $this->connectSession();

        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertTrue($channel->config['comments_enabled']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/subscribed_apps')
            && str_contains($r->url(), 'comments') && str_contains($r->url(), 'mentions'));
    }

    public function test_insights_are_asked_and_saved_when_enabled(): void
    {
        config(['sinapsa.instagram_login.insights_enabled' => true]);
        [, , $jwt] = $this->connectSession();
        $url = $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringContainsString('instagram_business_manage_insights', $q['scope']);

        $this->fakeInstagram(['instagram_business_basic', 'instagram_business_manage_messages', 'instagram_business_manage_insights']);
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertTrue($channel->config['insights_enabled']);
    }

    public function test_insights_off_when_not_granted_or_disabled(): void
    {
        [, , $jwt] = $this->connectSession();
        $url = $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")->json('url');
        $this->assertStringNotContainsString('manage_insights', $url);

        config(['sinapsa.instagram_login.insights_enabled' => true]);
        $this->fakeInstagram(['instagram_business_basic', 'instagram_business_manage_messages']);
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertFalse($channel->config['insights_enabled']);
    }

    public function test_publish_is_asked_and_saved_when_enabled(): void
    {
        config(['sinapsa.instagram_login.publish_enabled' => true]);
        [, , $jwt] = $this->connectSession();
        $url = $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringContainsString('instagram_business_content_publish', $q['scope']);

        $this->fakeInstagram(['instagram_business_basic', 'instagram_business_manage_messages', 'instagram_business_content_publish']);
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertTrue($channel->config['publish_enabled']);
    }

    public function test_publish_off_when_not_granted_or_disabled(): void
    {
        [, , $jwt] = $this->connectSession();
        $url = $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")->json('url');
        $this->assertStringNotContainsString('content_publish', $url);

        config(['sinapsa.instagram_login.publish_enabled' => true]);
        $this->fakeInstagram(['instagram_business_basic', 'instagram_business_manage_messages']);
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertFalse($channel->config['publish_enabled']);
    }

    public function test_callback_without_comments_permission_keeps_comments_off(): void
    {
        config(['sinapsa.instagram_login.comments_enabled' => true]);
        $this->fakeInstagram(['instagram_business_basic', 'instagram_business_manage_messages']);
        [, , $jwt] = $this->connectSession();

        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertFalse($channel->config['comments_enabled']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/subscribed_apps')
            && str_contains($r->url(), 'comments'));
    }

    public function test_authorize_rejects_session_without_instagram(): void
    {
        [, , $jwt] = $this->connectSession(['whatsapp']);

        $this->getJson("/api/v1/connect-sessions/{$jwt}/instagram/authorize")->assertForbidden();
    }

    public function test_callback_creates_channel_and_completes_session(): void
    {
        $this->fakeInstagram();
        [$workspace, $session, $jwt] = $this->connectSession();

        $response = $this->get('/api/oauth/instagram/callback?code=abc%23_&state=' . $jwt);

        $response->assertRedirect();
        $this->assertStringStartsWith('https://app.test/connect/done?', $response->headers->get('Location'));
        $this->assertStringContainsString('status=connected', $response->headers->get('Location'));

        $channel = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->firstOrFail();
        $this->assertSame($workspace->id, $channel->workspace_id);
        $this->assertSame('instagram_login', $channel->config['connected_via']);
        $this->assertSame('Instagram @tienda', $channel->display_name);
        $this->assertSame('u-123', $channel->end_user_id);
        $this->assertSame('long-tok', $channel->getAccessToken());
        $this->assertTrue($channel->token_expires_at->isAfter(now()->addDays(59)));
        $this->assertSame(ConnectSession::STATUS_COMPLETED, $session->refresh()->status);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.instagram.com/oauth/access_token'
            && $r['code'] === 'abc');
        $this->assertFalse($channel->config['comments_enabled']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/subscribed_apps')
            && str_contains($r->url(), 'messages')
            && ! str_contains($r->url(), 'comments') && ! str_contains($r->url(), 'mentions'));
    }

    public function test_callback_with_user_denied_is_cancelled(): void
    {
        [, $session, $jwt] = $this->connectSession();

        $response = $this->get('/api/oauth/instagram/callback?error=access_denied&error_reason=user_denied&state=' . $jwt);

        $this->assertStringContainsString('status=cancelled', $response->headers->get('Location'));
        $this->assertSame(ConnectSession::STATUS_PENDING, $session->refresh()->status);
    }

    public function test_refresh_command_renews_tokens_close_to_expiry(): void
    {
        $this->fakeInstagram();
        [, , $jwt] = $this->connectSession();
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $channel = Channel::withoutGlobalScopes()->firstOrFail();
        $channel->forceFill(['token_expires_at' => now()->addDays(5)])->save();

        Http::fake([
            'graph.instagram.com/refresh_access_token*' => Http::response(['access_token' => 'new-tok', 'expires_in' => 5184000]),
        ]);

        Artisan::call('instagram:refresh-tokens');

        $channel->refresh();
        $this->assertSame('new-tok', $channel->getAccessToken());
        $this->assertTrue($channel->token_expires_at->isAfter(now()->addDays(59)));
    }

    public function test_api_key_lists_connected_channels_of_an_end_user(): void
    {
        $this->fakeInstagram();
        [$workspace, , $jwt] = $this->connectSession();
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        $other = Workspace::create(['slug' => 'cliente-b', 'name' => 'Cliente B', 'status' => 'active']);
        $key = ApiToken::issue($workspace->id, 'test', ['channels:read'])['plain'];

        $this->withToken($key)->getJson('/api/v1/channels?end_user_id=u-123')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.external_id', '17841400000000001')
            ->assertJsonPath('data.0.config.connected_via', 'instagram_login');

        $this->withToken($key)->getJson('/api/v1/channels?end_user_id=otro')->assertJsonCount(0, 'data');

        $otherKey = ApiToken::issue($other->id, 'test', ['channels:read'])['plain'];
        $this->app['auth']->forgetGuards();
        $this->withToken($otherKey)->getJson('/api/v1/channels')->assertJsonCount(0, 'data');
        $channelId = Channel::withoutGlobalScopes()->value('id');
        $this->withToken($otherKey)->getJson("/api/v1/channels/{$channelId}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($key)->getJson("/api/v1/channels/{$channelId}")
            ->assertOk()
            ->assertJsonPath('channel.id', $channelId);

        $noScope = ApiToken::issue($workspace->id, 'test', ['messages:write'])['plain'];
        $this->app['auth']->forgetGuards();
        $this->withToken($noScope)->getJson('/api/v1/channels')->assertForbidden();
    }

    public function test_reconnecting_from_the_panel_keeps_the_end_user_of_the_account(): void
    {
        $this->fakeInstagram();
        [$workspace, $session, $jwt] = $this->connectSession();
        $this->get('/api/oauth/instagram/callback?code=abc&state=' . $jwt);

        // El panel abre la ventana sin usuario final
        $panel = ConnectSession::create([
            'workspace_id' => $workspace->id,
            'jti' => ConnectSessionTokenService::newJti(),
            'allowed_channel_types' => ['instagram'],
            'status' => ConnectSession::STATUS_PENDING,
            'expires_at' => now()->addMinutes(15),
        ]);
        $panelJwt = app(ConnectSessionTokenService::class)->issue($panel);
        $this->get('/api/oauth/instagram/callback?code=def&state=' . $panelJwt)->assertRedirect();

        $channels = Channel::withoutGlobalScopes()->where('external_id', '17841400000000001')->get();
        $this->assertCount(1, $channels);
        $this->assertSame('u-123', $channels[0]->end_user_id);
        $this->assertSame(ConnectSession::STATUS_COMPLETED, $panel->refresh()->status);
    }
}
