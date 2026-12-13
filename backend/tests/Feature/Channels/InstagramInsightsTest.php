<?php

namespace Tests\Feature\Channels;

use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstagramInsightsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $this->channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => 'instagram',
            'external_id' => '178',
            'display_name' => 'Instagram @tienda',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
            'config' => ['username' => 'tienda', 'insights_enabled' => true],
        ]);
    }

    private function api(array $scopes = ['insights:read'], ?Workspace $workspace = null): array
    {
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue(($workspace ?? $this->workspace)->id, 'test', $scopes)['plain'];

        return ['Authorization' => "Bearer {$plain}"];
    }

    private function url(string $query = ''): string
    {
        return "/api/v1/channels/{$this->channel->id}/insights{$query}";
    }

    /** Instagram de mentira: `$reject` son métricas que responde con el error 100. */
    private function fakeInstagram(array $reject = [], ?array $error = null): void
    {
        Http::fake(function (Request $r) use ($reject, $error) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $path = parse_url($r->url(), PHP_URL_PATH);

            if ($error) {
                return Http::response(['error' => $error], 400);
            }
            if (str_ends_with($path, '/178')) {
                return Http::response(['followers_count' => 1500, 'follows_count' => 80, 'media_count' => 42]);
            }
            if (str_ends_with($path, '/insights')) {
                $metrics = explode(',', $q['metric']);
                if (array_intersect($metrics, $reject)) {
                    return Http::response(['error' => ['code' => 100, 'message' => 'metric not supported']], 400);
                }
                if ($metrics === ['follower_count']) {
                    return Http::response(['data' => [['name' => 'follower_count', 'values' => [
                        ['value' => 3, 'end_time' => '2026-12-11T08:00:00+0000'],
                        ['value' => 5, 'end_time' => '2026-12-12T08:00:00+0000'],
                    ]]]]);
                }

                return Http::response(['data' => array_map(fn ($m) => isset($q['metric_type'])
                    ? ['name' => $m, 'total_value' => ['value' => 10]]
                    : ['name' => $m, 'values' => [['value' => 7]]], $metrics)]);
            }

            return Http::response([], 404);
        });
    }

    public function test_account_insights_default_last_7_days(): void
    {
        $this->fakeInstagram();

        $res = $this->getJson($this->url(), $this->api())
            ->assertOk()
            ->assertJsonPath('object', 'insights')
            ->assertJsonPath('until', now('UTC')->toDateString())
            ->assertJsonPath('since', now('UTC')->subDays(6)->toDateString())
            ->assertJsonPath('profile.followers_count', 1500)
            ->assertJsonPath('metrics.reach', 10)
            ->assertJsonPath('followers.1.value', 5)
            ->assertJsonPath('unavailable', []);

        $this->assertCount(13, $res->json('metrics'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'metric_type=total_value') && str_contains($r->url(), 'period=day'));
    }

    public function test_metrics_instagram_rejects_are_listed_as_unavailable(): void
    {
        $this->fakeInstagram(reject: ['website_clicks', 'follower_count']);

        $res = $this->getJson($this->url(), $this->api())->assertOk();

        $this->assertSame(['website_clicks', 'follower_count'], $res->json('unavailable'));
        $this->assertArrayNotHasKey('website_clicks', $res->json('metrics'));
        $this->assertSame(10, $res->json('metrics.reach'));
        $this->assertNull($res->json('followers'));
    }

    public function test_range_is_validated(): void
    {
        $this->fakeInstagram();
        $today = now('UTC');

        foreach ([
            '?since=2026-13-01',
            '?since=' . $today->toDateString() . '&until=' . $today->copy()->subDay()->toDateString(),
            '?until=' . $today->copy()->addDay()->toDateString(),
            '?since=' . $today->copy()->subDays(30)->toDateString(),
            '?since=' . $today->copy()->subYears(3)->toDateString() . '&until=' . $today->copy()->subYears(3)->addDay()->toDateString(),
        ] as $query) {
            $this->getJson($this->url($query), $this->api())->assertStatus(422)->assertJsonPath('error.code', 'invalid_range');
        }

        $this->getJson($this->url('?since=' . $today->copy()->subDays(29)->toDateString()), $this->api())->assertOk();
    }

    public function test_requires_permission_scope_and_connection(): void
    {
        $this->fakeInstagram();
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);

        $this->getJson($this->url(), $this->api(['channels:read']))->assertForbidden();
        $this->getJson($this->url(), $this->api(workspace: $other))->assertNotFound();

        $this->channel->forceFill(['config' => ['insights_enabled' => false]])->save();
        $this->getJson($this->url(), $this->api())->assertForbidden()->assertJsonPath('error.code', 'insights_not_enabled');

        $this->channel->forceFill(['status' => Channel::STATUS_ERROR, 'config' => ['insights_enabled' => true]])->save();
        $this->getJson($this->url(), $this->api())->assertStatus(422)->assertJsonPath('error.code', 'channel_not_connected');
    }

    public function test_instagram_errors(): void
    {
        $this->fakeInstagram(error: ['code' => 10, 'message' => 'Permission denied']);
        $this->getJson($this->url(), $this->api())->assertForbidden()->assertJsonPath('error.code', 'insights_not_enabled');
    }

    public function test_instagram_down_or_token_expired_is_502(): void
    {
        $this->fakeInstagram(error: ['code' => 190, 'message' => 'Token expired']);
        $this->getJson($this->url('?since=' . now('UTC')->subDays(2)->toDateString()), $this->api())
            ->assertStatus(502)->assertJsonPath('error.code', 'instagram_error');
    }

    public function test_media_insights_reject_invalid_ids_without_calling_instagram(): void
    {
        Http::fake();

        $this->getJson("/api/v1/channels/{$this->channel->id}/media/abc/insights", $this->api())
            ->assertNotFound()->assertJsonPath('error.code', 'media_not_found');
        Http::assertNothingSent();
    }

    public function test_media_insights_ok_and_other_account(): void
    {
        Http::fake(function (Request $r) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (str_ends_with($path, '/1801')) {
                return Http::response(['id' => '1801', 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'owner' => ['id' => '178']]);
            }
            if (str_ends_with($path, '/1999')) {
                return Http::response(['id' => '1999', 'media_product_type' => 'FEED', 'owner' => ['id' => '999']]);
            }
            $metrics = explode(',', $q['metric']);
            if (in_array('ig_reels_video_view_total_time', $metrics, true)) {
                return Http::response(['error' => ['code' => 100, 'message' => 'no']], 400);
            }

            return Http::response(['data' => array_map(fn ($m) => ['name' => $m, 'values' => [['value' => 7]]], $metrics)]);
        });

        $this->getJson("/api/v1/channels/{$this->channel->id}/media/1801/insights", $this->api())
            ->assertOk()
            ->assertJsonPath('media.product_type', 'REELS')
            ->assertJsonPath('metrics.ig_reels_avg_watch_time', 7)
            ->assertJsonPath('unavailable', ['ig_reels_video_view_total_time']);

        $this->getJson("/api/v1/channels/{$this->channel->id}/media/1999/insights", $this->api())
            ->assertNotFound()->assertJsonPath('error.code', 'media_not_found');
    }
}
