<?php

namespace Tests\Feature\Channels;

use App\Channels\Instagram\InstagramInboundParser;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Jobs\ProcessIncomingMetaWebhook;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Mention;
use App\Models\Message;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookInboundLog;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InstagramMentionsTest extends TestCase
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
            'events' => ['mention.*'],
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
            'config' => ['username' => 'tienda', 'comments_enabled' => true, 'connected_via' => InstagramBusinessLoginService::CONNECTED_VIA],
        ]);
    }

    private function mentionPayload(string $mediaId, ?string $commentId = null): array
    {
        return ['object' => 'instagram', 'entry' => [[
            'id' => '178',
            'time' => 1797187710,
            'changes' => [['field' => 'mentions', 'value' => array_filter(['media_id' => $mediaId, 'comment_id' => $commentId])]],
        ]]];
    }

    private function ingest(array $payload): void
    {
        $log = WebhookInboundLog::create(['source' => 'meta', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id, 'payload' => $payload, 'created_at' => now()]);
        app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'instagram'), 'handle']);
    }

    private function deliveries()
    {
        return WebhookDelivery::withoutGlobalScopes()->where('event_type', 'mention.received')->orderBy('id')->get();
    }

    private function fakeInstagram(bool $canRead = true): void
    {
        Http::fake(function (Request $r) use ($canRead) {
            if (! $canRead) {
                return Http::response(['error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'does not exist']], 400);
            }
            $path = parse_url($r->url(), PHP_URL_PATH);

            return str_ends_with($path, '/9001')
                ? Http::response(['text' => 'Miren esto @tienda', 'username' => 'ana'])
                : Http::response(['caption' => 'Me encantó @tienda', 'username' => 'bea', 'permalink' => 'https://instagram.com/p/X', 'media_url' => 'https://cdn.test/x.jpg']);
        });
    }

    public function test_parser_reads_mentions(): void
    {
        $result = (new InstagramInboundParser)->parse($this->mentionPayload('1801', '9001'));

        $this->assertCount(1, $result->mentions);
        $this->assertSame('1801', $result->mentions[0]->media_id);
        $this->assertSame('9001', $result->mentions[0]->comment_id);
        $this->assertSame('2026-12-13T18:48:30+00:00', $result->mentions[0]->timestamp);
        $this->assertFalse($result->isEmpty());
    }

    public function test_caption_mention_with_details(): void
    {
        $this->fakeInstagram();
        $this->ingest($this->mentionPayload('1801'));

        $m = Mention::withoutGlobalScopes()->sole();
        $this->assertSame(Mention::KIND_CAPTION, $m->kind);
        $this->assertSame('Me encantó @tienda', $m->text);
        $this->assertSame('bea', $m->author_username);
        $this->assertSame('https://instagram.com/p/X', $m->permalink);

        $p = $this->deliveries()->sole()->payload;
        $this->assertSame('mention.received', $p['type']);
        $this->assertSame('caption', data_get($p, 'data.mention.kind'));
        $this->assertSame('bea', data_get($p, 'data.mention.author.username'));
        $this->assertSame($this->channel->id, data_get($p, 'data.channel.id'));
    }

    public function test_comment_mention_and_repeats_are_ignored(): void
    {
        $this->fakeInstagram();
        $this->ingest($this->mentionPayload('1801', '9001'));
        $this->ingest($this->mentionPayload('1801', '9001')); // Meta repite el aviso

        $m = Mention::withoutGlobalScopes()->sole();
        $this->assertSame(Mention::KIND_COMMENT, $m->kind);
        $this->assertSame('Miren esto @tienda', $m->text);
        $this->assertSame('ana', $m->author_username);
        $this->assertCount(1, $this->deliveries());
    }

    public function test_unreadable_mention_is_saved_and_notified_with_ids_only(): void
    {
        $this->fakeInstagram(canRead: false);
        $this->ingest($this->mentionPayload('1801', '9001'));

        $m = Mention::withoutGlobalScopes()->sole();
        $this->assertNull($m->text);
        $this->assertNull($m->author_username);
        $this->assertSame('9001', data_get($this->deliveries()->sole()->payload, 'data.mention.comment_id'));
    }

    public function test_story_mention_comes_as_message_and_mention(): void
    {
        Http::fake();
        $this->ingest(['object' => 'instagram', 'entry' => [[
            'id' => '178',
            'time' => 1797187710,
            'messaging' => [[
                'sender' => ['id' => '151'], 'recipient' => ['id' => '178'], 'timestamp' => 1797187710678,
                'message' => ['mid' => 'mid.story', 'attachments' => [['type' => 'story_mention', 'payload' => ['url' => 'https://cdn.test/story.mp4']]]],
            ]],
        ]]]);

        $message = Message::withoutGlobalScopes()->where('external_id', 'mid.story')->sole();
        $m = Mention::withoutGlobalScopes()->sole();
        $this->assertSame(Mention::KIND_STORY, $m->kind);
        $this->assertSame($message->id, $m->message_id);
        $this->assertSame($message->contact_id, $m->contact_id);
        $this->assertSame('https://cdn.test/story.mp4', $m->media_url);
        $this->assertCount(1, $this->deliveries());
        // Sólo se pide el perfil de quien la mencionó; los detalles de la historia ya vienen en el webhook.
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/151?'));
    }

    public function test_api_lists_and_filters_mentions(): void
    {
        $this->fakeInstagram();
        $this->ingest($this->mentionPayload('1801'));
        $this->ingest($this->mentionPayload('1802', '9001'));
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);

        $this->getJson('/api/v1/mentions', $this->api())->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.object', 'mention');
        $this->getJson('/api/v1/mentions?kind=comment', $this->api())->assertJsonCount(1, 'data')->assertJsonPath('data.0.comment_id', '9001');
        $this->getJson('/api/v1/mentions?kind=otro', $this->api())->assertStatus(422);
        $this->getJson('/api/v1/mentions', $this->api(['comments:read']))->assertForbidden();
        $this->getJson('/api/v1/mentions', $this->api(workspace: $other))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_resubscribe_command_adds_mentions_and_survives_failures(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $this->artisan('instagram:resubscribe-webhooks')->assertSuccessful();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'subscribed_fields=') && str_contains($r->url(), 'mentions'));
        $this->assertNotNull($this->channel->refresh()->webhook_subscribed_at);
    }

    public function test_resubscribe_command_keeps_going_when_instagram_fails(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => 'expired']], 400)]);
        $this->artisan('instagram:resubscribe-webhooks')->assertSuccessful();
        $this->assertSame(Channel::STATUS_CONNECTED, $this->channel->refresh()->status);
    }

    private function api(array $scopes = ['mentions:read'], ?Workspace $workspace = null): array
    {
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue(($workspace ?? $this->workspace)->id, 'test', $scopes)['plain'];

        return ['Authorization' => "Bearer {$plain}"];
    }
}
