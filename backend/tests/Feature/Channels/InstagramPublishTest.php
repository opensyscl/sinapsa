<?php

namespace Tests\Feature\Channels;

use App\Jobs\PublishInstagramMedia;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Publication;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InstagramPublishTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        WebhookEndpoint::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'url' => 'https://cliente.test/hook',
            'events' => ['media.*'],
            'secret_encrypted' => Crypt::encryptString('whsec'),
            'status' => WebhookEndpoint::STATUS_ACTIVE,
        ]);
        $this->channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => 'instagram',
            'external_id' => '178',
            'display_name' => 'Instagram @tienda',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
            'config' => ['username' => 'tienda', 'publish_enabled' => true],
        ]);
    }

    private function api(array $scopes = ['publications:read', 'publications:write'], ?Workspace $workspace = null): array
    {
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue(($workspace ?? $this->workspace)->id, 'test', $scopes)['plain'];

        return ['Authorization' => "Bearer {$plain}"];
    }

    private function publish(array $body, ?array $headers = null)
    {
        return $this->postJson("/api/v1/channels/{$this->channel->id}/publications", $body, $headers ?? $this->api());
    }

    private function publication(array $attrs = []): Publication
    {
        return Publication::withoutGlobalScopes()->create(array_merge([
            'workspace_id' => $this->workspace->id,
            'channel_id' => $this->channel->id,
            'type' => Publication::TYPE_IMAGE,
            'caption' => 'Nueva colección',
            'items' => [['type' => 'image', 'url' => 'https://cdn.test/a.jpg', 'container_id' => null]],
            'status' => Publication::STATUS_QUEUED,
        ], $attrs));
    }

    private function runJob(Publication $pub): void
    {
        app()->call([new PublishInstagramMedia($pub->id), 'handle']);
    }

    private function events(): array
    {
        return WebhookDelivery::withoutGlobalScopes()->pluck('event_type')->all();
    }

    private function param(Request $r, string $key): mixed
    {
        return $r->data()[$key] ?? null;
    }

    private function path(Request $r): string
    {
        return (string) parse_url($r->url(), PHP_URL_PATH);
    }

    private string $igStatus = 'FINISHED';
    private array $igPublish = ['id' => 'm1'];
    private ?array $igError = null;
    private bool $igFaked = false;
    private int $igContainers = 0;

    /**
     * Instagram de mentira: crea contenedores c1, c2…, responde el estado pedido y publica m1.
     * Con $error, todas las llamadas fallan con ese error. Se puede volver a llamar para cambiar
     * la respuesta (Http::fake acumula y gana el primero, por eso se registra una sola vez).
     */
    private function fakeInstagram(string $status = 'FINISHED', array $publish = ['id' => 'm1'], ?array $error = null, int $httpStatus = 400): void
    {
        $this->igStatus = $status;
        $this->igPublish = $publish;
        $this->igError = $error ? ['body' => ['error' => $error], 'status' => $httpStatus] : null;
        if ($this->igFaked) {
            return;
        }
        $this->igFaked = true;

        Http::fake(function (Request $r) {
            if ($this->igError) {
                return Http::response($this->igError['body'], $this->igError['status']);
            }
            $path = $this->path($r);

            return match (true) {
                str_ends_with($path, '/178/media_publish') => Http::response($this->igPublish, isset($this->igPublish['error']) ? 400 : 200),
                str_ends_with($path, '/178/media') => Http::response(['id' => 'c' . (++$this->igContainers)]),
                str_ends_with($path, '/m1') => Http::response(['permalink' => 'https://www.instagram.com/p/XYZ/']),
                default => Http::response(['status_code' => $this->igStatus, 'status' => $this->igStatus === 'ERROR' ? 'ERROR: 2207026' : $this->igStatus]),
            };
        });
    }

    // ─── API ─────────────────────────────────────────────────────

    public function test_store_queues_an_image_post(): void
    {
        Queue::fake();

        $res = $this->publish([
            'type' => 'image',
            'caption' => 'Nueva colección',
            'media' => [['type' => 'image', 'url' => 'https://cdn.test/a.jpg']],
            'client_reference' => 'post-42',
        ]);

        $res->assertStatus(202)
            ->assertJsonPath('object', 'publication')
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('media.0.url', 'https://cdn.test/a.jpg')
            ->assertJsonPath('client_reference', 'post-42')
            ->assertJsonPath('share_to_feed', null);
        Queue::assertPushedOn('outbound', PublishInstagramMedia::class);
    }

    public function test_store_accepts_carousel_reel_and_story(): void
    {
        Queue::fake();

        $this->publish(['type' => 'carousel', 'caption' => 'Varias', 'media' => [
            ['type' => 'image', 'url' => 'https://cdn.test/a.jpg'],
            ['type' => 'video', 'url' => 'https://cdn.test/b.mp4'],
        ]])->assertStatus(202);
        $this->publish(['type' => 'reel', 'share_to_feed' => false, 'media' => [['type' => 'video', 'url' => 'https://cdn.test/b.mp4']]])
            ->assertStatus(202)->assertJsonPath('share_to_feed', false);
        $this->publish(['type' => 'story', 'media' => [['type' => 'video', 'url' => 'https://cdn.test/b.mp4']]])->assertStatus(202);

        Queue::assertPushed(PublishInstagramMedia::class, 3);
    }

    public function test_store_validates_the_body(): void
    {
        Queue::fake();
        $img = ['type' => 'image', 'url' => 'https://cdn.test/a.jpg'];
        $vid = ['type' => 'video', 'url' => 'https://cdn.test/b.mp4'];

        $cases = [
            [['type' => 'gif', 'media' => [$img]], 'invalid_type'],
            [['type' => 'image'], 'missing_media'],
            [['type' => 'image', 'media' => [['type' => 'audio', 'url' => 'https://cdn.test/a.mp3']]], 'invalid_media_type'],
            [['type' => 'image', 'media' => [['type' => 'image', 'url' => 'http://cdn.test/a.jpg']]], 'invalid_media_url'],
            [['type' => 'image', 'media' => [['type' => 'image', 'url' => 'no es url']]], 'invalid_media_url'],
            [['type' => 'image', 'media' => [$vid]], 'invalid_media'],
            [['type' => 'image', 'media' => [$img, $img]], 'invalid_media'],
            [['type' => 'reel', 'media' => [$img]], 'invalid_media'],
            [['type' => 'story', 'media' => [$img, $vid]], 'invalid_media'],
            [['type' => 'carousel', 'media' => [$img]], 'invalid_media'],
            [['type' => 'carousel', 'media' => array_fill(0, 11, $img)], 'invalid_media'],
            [['type' => 'story', 'caption' => 'Hola', 'media' => [$img]], 'caption_not_allowed'],
            [['type' => 'image', 'caption' => str_repeat('a', 2201), 'media' => [$img]], 'caption_too_long'],
            [['type' => 'image', 'caption' => ['x'], 'media' => [$img]], 'invalid_caption'],
        ];

        foreach ($cases as [$body, $code]) {
            $this->publish($body)->assertStatus(422)->assertJsonPath('error.code', $code);
        }
        Queue::assertNothingPushed();
        $this->assertSame(0, Publication::withoutGlobalScopes()->count());
    }

    public function test_store_checks_scope_channel_and_permission(): void
    {
        Queue::fake();
        $body = ['type' => 'image', 'media' => [['type' => 'image', 'url' => 'https://cdn.test/a.jpg']]];

        $this->publish($body, $this->api(['publications:read']))->assertStatus(403)->assertJsonPath('error.code', 'missing_scope');

        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);
        // El canal de otra cuenta no existe para esta clave
        $this->publish($body, $this->api(['publications:write'], $other))->assertStatus(404);

        $this->channel->forceFill(['config' => ['publish_enabled' => false]])->save();
        $this->publish($body)->assertStatus(403)->assertJsonPath('error.code', 'publish_not_enabled');

        $this->channel->forceFill(['config' => ['publish_enabled' => true], 'status' => Channel::STATUS_DISCONNECTED])->save();
        $this->publish($body)->assertStatus(422)->assertJsonPath('error.code', 'channel_not_connected');

        $this->channel->forceFill(['type' => 'whatsapp', 'status' => Channel::STATUS_CONNECTED])->save();
        $this->publish($body)->assertStatus(422)->assertJsonPath('error.code', 'channel_type_not_supported');

        Queue::assertNothingPushed();
    }

    public function test_index_and_show_only_see_own_workspace(): void
    {
        $a = $this->publication(['status' => Publication::STATUS_PUBLISHED, 'media_id' => 'm1']);
        $b = $this->publication(['type' => Publication::TYPE_REEL, 'items' => [['type' => 'video', 'url' => 'https://cdn.test/b.mp4']]]);

        $this->getJson('/api/v1/publications', $this->api())->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/v1/publications?status=published', $this->api())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
        $this->getJson('/api/v1/publications?type=reel', $this->api())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b->id);
        $this->getJson("/api/v1/publications/{$a->id}", $this->api())->assertOk()->assertJsonPath('media_id', 'm1');

        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);
        $this->getJson("/api/v1/publications/{$a->id}", $this->api(['publications:read'], $other))->assertStatus(403);
        $this->getJson('/api/v1/publications', $this->api(['publications:read'], $other))->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/publications', $this->api(['publications:write']))->assertStatus(403);
    }

    // ─── Job ─────────────────────────────────────────────────────

    public function test_job_publishes_an_image_and_notifies(): void
    {
        $this->fakeInstagram();
        $pub = $this->publication();

        $this->runJob($pub);

        $pub->refresh();
        $this->assertSame(Publication::STATUS_PUBLISHED, $pub->status);
        $this->assertSame('c1', $pub->container_id);
        $this->assertSame('m1', $pub->media_id);
        $this->assertSame('https://www.instagram.com/p/XYZ/', $pub->permalink);
        Http::assertSent(fn (Request $r) => str_ends_with($this->path($r), '/178/media')
            && $this->param($r, 'image_url') === 'https://cdn.test/a.jpg' && $this->param($r, 'caption') === 'Nueva colección');
        Http::assertSent(fn (Request $r) => str_ends_with($this->path($r), '/178/media_publish') && $this->param($r, 'creation_id') === 'c1');
        $this->assertSame(['media.published'], $this->events());

        $payload = WebhookDelivery::withoutGlobalScopes()->first()->payload;
        $this->assertSame('https://www.instagram.com/p/XYZ/', data_get($payload, 'data.publication.permalink'));
        $this->assertSame($this->channel->id, data_get($payload, 'data.channel.id'));

        // Ya publicada: correr de nuevo no hace nada
        $this->runJob($pub);
        Http::assertSentCount(4);
    }

    public function test_job_publishes_a_carousel_with_its_children(): void
    {
        $this->fakeInstagram();
        $pub = $this->publication(['type' => Publication::TYPE_CAROUSEL, 'items' => [
            ['type' => 'image', 'url' => 'https://cdn.test/a.jpg', 'container_id' => null],
            ['type' => 'video', 'url' => 'https://cdn.test/b.mp4', 'container_id' => null],
        ]]);

        $this->runJob($pub);

        $pub->refresh();
        $this->assertSame(Publication::STATUS_PUBLISHED, $pub->status);
        $this->assertSame(['c1', 'c2'], array_column($pub->items, 'container_id'));
        $this->assertSame('c3', $pub->container_id);
        Http::assertSent(fn (Request $r) => $this->param($r, 'image_url') === 'https://cdn.test/a.jpg' && $this->param($r, 'is_carousel_item') === 'true');
        Http::assertSent(fn (Request $r) => $this->param($r, 'media_type') === 'VIDEO' && $this->param($r, 'video_url') === 'https://cdn.test/b.mp4' && $this->param($r, 'is_carousel_item') === 'true');
        Http::assertSent(fn (Request $r) => $this->param($r, 'media_type') === 'CAROUSEL' && $this->param($r, 'children') === 'c1,c2' && $this->param($r, 'caption') === 'Nueva colección');
    }

    public function test_job_sends_reel_and_story_params(): void
    {
        $this->fakeInstagram();
        $reel = $this->publication(['type' => Publication::TYPE_REEL, 'share_to_feed' => false,
            'items' => [['type' => 'video', 'url' => 'https://cdn.test/b.mp4', 'container_id' => null]]]);
        $story = $this->publication(['type' => Publication::TYPE_STORY, 'caption' => null,
            'items' => [['type' => 'image', 'url' => 'https://cdn.test/a.jpg', 'container_id' => null]]]);

        $this->runJob($reel);
        $this->runJob($story);

        Http::assertSent(fn (Request $r) => $this->param($r, 'media_type') === 'REELS' && $this->param($r, 'video_url') === 'https://cdn.test/b.mp4' && $this->param($r, 'share_to_feed') === 'false');
        Http::assertSent(fn (Request $r) => $this->param($r, 'media_type') === 'STORIES' && $this->param($r, 'image_url') === 'https://cdn.test/a.jpg' && $this->param($r, 'caption') === null);
        $this->assertSame(['media.published', 'media.published'], $this->events());
    }

    public function test_job_waits_while_the_video_is_processing_and_resumes(): void
    {
        $this->fakeInstagram('IN_PROGRESS');
        $pub = $this->publication(['type' => Publication::TYPE_REEL, 'items' => [['type' => 'video', 'url' => 'https://cdn.test/b.mp4', 'container_id' => null]]]);

        $this->runJob($pub);

        $pub->refresh();
        $this->assertSame(Publication::STATUS_PROCESSING, $pub->status);
        $this->assertSame('c1', $pub->container_id);
        Http::assertNotSent(fn (Request $r) => str_ends_with($this->path($r), '/media_publish'));
        $this->assertSame([], $this->events());

        // Siguiente vuelta: listo. No vuelve a crear el contenedor.
        $this->fakeInstagram();
        $this->runJob($pub);

        $pub->refresh();
        $this->assertSame(Publication::STATUS_PUBLISHED, $pub->status);
        $this->assertSame(1, $this->igContainers);
    }

    public function test_job_gives_up_when_processing_takes_too_long(): void
    {
        $this->fakeInstagram('IN_PROGRESS');
        $pub = $this->publication(['status' => Publication::STATUS_PROCESSING, 'container_id' => 'c9',
            'processing_started_at' => now()->subMinutes(PublishInstagramMedia::PROCESSING_TIMEOUT_MINUTES + 1)]);

        $this->runJob($pub);

        $this->assertSame('media_processing_timeout', $pub->refresh()->error_code);
        $this->assertSame(Publication::STATUS_FAILED, $pub->status);
        $this->assertSame(['media.publish_failed'], $this->events());
    }

    public function test_job_fails_when_instagram_cannot_process_the_file_or_it_expired(): void
    {
        $this->fakeInstagram('ERROR');
        $pub = $this->publication();
        $this->runJob($pub);
        $this->assertSame('media_processing_failed', $pub->refresh()->error_code);
        $this->assertStringContainsString('2207026', $pub->error_message);

        $this->fakeInstagram('EXPIRED');
        $old = $this->publication();
        $this->runJob($old);
        $this->assertSame('container_expired', $old->refresh()->error_code);

        $this->assertSame(['media.publish_failed', 'media.publish_failed'], $this->events());
    }

    public function test_job_permanent_errors_get_a_clear_code(): void
    {
        $cases = [
            [['code' => 100, 'error_subcode' => 2207052, 'message' => 'Media download failed'], 'media_invalid'],
            [['code' => 9, 'error_subcode' => 2207042, 'message' => 'Publishing limit'], 'publish_limit_reached'],
            [['code' => 10, 'message' => 'No permission'], 'publish_not_enabled'],
            [['code' => 190, 'message' => 'Token expired'], '190'],
        ];

        foreach ($cases as [$error, $code]) {
            $this->fakeInstagram(error: $error);
            $pub = $this->publication();
            $this->runJob($pub);

            $pub->refresh();
            $this->assertSame(Publication::STATUS_FAILED, $pub->status, $code);
            $this->assertSame($code, $pub->error_code);
            $this->assertSame($error['message'], $pub->error_message);
        }
        $this->assertCount(4, $this->events());
    }

    public function test_job_temporary_errors_retry_then_fail(): void
    {
        $this->fakeInstagram(error: ['code' => 4, 'message' => 'Rate limit']);
        $pub = $this->publication();

        foreach (PublishInstagramMedia::BACKOFF as $i => $_) {
            $this->runJob($pub);
            $pub->refresh();
            $this->assertSame(Publication::STATUS_PROCESSING, $pub->status);
            $this->assertSame($i + 1, $pub->error_retries);
        }
        $this->assertSame([], $this->events());

        $this->runJob($pub);
        $this->assertSame(Publication::STATUS_FAILED, $pub->refresh()->status);
        $this->assertSame('4', $pub->error_code);
        $this->assertSame(['media.publish_failed'], $this->events());
    }

    public function test_job_retries_after_a_temporary_error_and_succeeds(): void
    {
        $this->fakeInstagram(error: ['code' => 2, 'message' => 'Service unavailable'], httpStatus: 500);
        $pub = $this->publication();
        $this->runJob($pub);
        $this->assertSame(1, $pub->refresh()->error_retries);

        $this->fakeInstagram();
        $this->runJob($pub);

        $pub->refresh();
        $this->assertSame(Publication::STATUS_PUBLISHED, $pub->status);
        $this->assertNull($pub->error_code);
    }

    public function test_job_waits_when_publish_says_media_not_ready(): void
    {
        $this->fakeInstagram('FINISHED', ['error' => ['code' => 9007, 'error_subcode' => 2207027, 'message' => 'Media ID is not available']]);
        $pub = $this->publication();

        $this->runJob($pub);

        $pub->refresh();
        $this->assertSame(Publication::STATUS_PROCESSING, $pub->status);
        $this->assertSame(0, $pub->error_retries);
        $this->assertSame([], $this->events());
    }

    public function test_job_fails_without_calling_instagram_when_channel_cannot_publish(): void
    {
        Http::fake();
        $pub = $this->publication();
        $this->channel->forceFill(['status' => Channel::STATUS_DISCONNECTED])->save();
        $this->runJob($pub);
        $this->assertSame('channel_not_connected', $pub->refresh()->error_code);

        $this->channel->forceFill(['status' => Channel::STATUS_CONNECTED, 'config' => ['publish_enabled' => false]])->save();
        $other = $this->publication();
        $this->runJob($other);
        $this->assertSame('publish_not_enabled', $other->refresh()->error_code);

        Http::assertNothingSent();
        $this->assertSame(['media.publish_failed', 'media.publish_failed'], $this->events());
    }

    public function test_failed_hook_marks_the_publication_failed(): void
    {
        $pub = $this->publication(['status' => Publication::STATUS_PROCESSING]);

        (new PublishInstagramMedia($pub->id))->failed(new \RuntimeException('Se acabó el tiempo'));

        $this->assertSame('send_failed', $pub->refresh()->error_code);
        $this->assertSame(['media.publish_failed'], $this->events());
    }
}
