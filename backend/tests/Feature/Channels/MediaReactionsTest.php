<?php

namespace Tests\Feature\Channels;

use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaStat;
use App\Models\Message;
use App\Models\ReactionEvent;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MediaReactionsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;

    /** Lo que Instagram responde en GET /{ig}/media; se cambia entre revisiones. */
    private array $media = [];
    private ?array $error = null;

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
            'config' => ['username' => 'tienda'],
        ]);

        Http::fake(fn () => $this->error
            ? Http::response(['error' => $this->error], 400)
            : Http::response(['data' => $this->media]));
    }

    private function igPost(string $id, ?int $likes, ?int $comments): array
    {
        return [
            'id' => $id, 'media_type' => 'IMAGE', 'media_product_type' => 'FEED', 'caption' => "Post {$id}",
            'media_url' => "https://cdn.test/{$id}.jpg", 'permalink' => "https://instagram.com/p/{$id}",
            'like_count' => $likes, 'comments_count' => $comments, 'timestamp' => '2026-12-10T10:00:00+0000',
        ];
    }

    private function poll(): void
    {
        $this->artisan('instagram:poll-media')->assertSuccessful();
    }

    private function deliveries()
    {
        return WebhookDelivery::withoutGlobalScopes()->orderBy('id')->get();
    }

    public function test_first_check_only_saves_the_baseline(): void
    {
        $this->media = [$this->igPost('1801', 10, 2)];
        $this->poll();

        $stat = MediaStat::withoutGlobalScopes()->sole();
        $this->assertSame(10, $stat->like_count);
        $this->assertSame('https://cdn.test/1801.jpg', $stat->thumbnail_url);
        $this->assertCount(0, $this->deliveries());
        $this->assertSame(0, ReactionEvent::withoutGlobalScopes()->count());
    }

    public function test_changes_emit_event_and_history(): void
    {
        $this->media = [$this->igPost('1801', 10, 2), $this->igPost('1802', 5, 0)];
        $this->poll();

        $this->media = [$this->igPost('1801', 13, 1), $this->igPost('1802', 5, 0)];
        $this->poll();

        $deliveries = $this->deliveries();
        $this->assertCount(1, $deliveries);
        $p = $deliveries[0]->payload;
        $this->assertSame('media.reactions_updated', $p['type']);
        $this->assertSame('1801', data_get($p, 'data.media.id'));
        $this->assertSame('https://instagram.com/p/1801', data_get($p, 'data.media.permalink'));
        $this->assertEquals(['count' => 13, 'previous' => 10, 'delta' => 3], data_get($p, 'data.likes'));
        $this->assertEquals(['count' => 1, 'previous' => 2, 'delta' => -1], data_get($p, 'data.comments'));
        $this->assertSame($this->channel->id, data_get($p, 'data.channel.id'));

        $event = ReactionEvent::withoutGlobalScopes()->sole();
        $this->assertSame(ReactionEvent::KIND_MEDIA, $event->kind);
        $this->assertSame(3, $event->like_delta);
        $this->assertSame(-1, $event->comments_delta);

        // Sin cambios: nada nuevo
        $this->poll();
        $this->assertCount(1, $this->deliveries());
    }

    public function test_hidden_likes_and_deleted_posts_do_not_emit(): void
    {
        $this->media = [$this->igPost('1801', 10, 2), $this->igPost('1802', 5, 0)];
        $this->poll();

        // El dueño ocultó los me gusta de 1801 (like_count null) y borró 1802
        $this->media = [$this->igPost('1801', null, 2)];
        $this->poll();
        $this->assertCount(0, $this->deliveries());

        // Vuelve a mostrar los me gusta: no hay número anterior con qué comparar
        $this->media = [$this->igPost('1801', 12, 2)];
        $this->poll();
        $this->assertCount(0, $this->deliveries());

        // Solo cambian los comentarios: avisa con delta de me gusta en 0
        $this->media = [$this->igPost('1801', 12, 3)];
        $this->poll();
        $this->assertCount(1, $this->deliveries());
        $this->assertEquals(['count' => 12, 'previous' => 12, 'delta' => 0], data_get($this->deliveries()[0]->payload, 'data.likes'));
    }

    public function test_instagram_error_keeps_baseline_and_channel_status(): void
    {
        $this->media = [$this->igPost('1801', 10, 2)];
        $this->poll();

        $this->error = ['code' => 190, 'message' => 'Token expired'];
        $this->poll();

        $this->assertSame(10, MediaStat::withoutGlobalScopes()->sole()->like_count);
        $this->assertSame(Channel::STATUS_CONNECTED, $this->channel->refresh()->status);
        $this->assertCount(0, $this->deliveries());

        // Vuelve Instagram: compara contra la última base buena
        $this->error = null;
        $this->media = [$this->igPost('1801', 11, 2)];
        $this->poll();
        $this->assertEquals(['count' => 11, 'previous' => 10, 'delta' => 1], data_get($this->deliveries()[0]->payload, 'data.likes'));
    }

    public function test_disconnected_channels_are_skipped(): void
    {
        $this->channel->forceFill(['status' => Channel::STATUS_ERROR])->save();
        $this->media = [$this->igPost('1801', 10, 2)];
        $this->poll();

        Http::assertNothingSent();
    }

    public function test_is_scheduled_every_ten_minutes(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('instagram:poll-media')->assertSuccessful();
    }

    // ─── API ─────────────────────────────────────────────────────

    private function api(array $scopes = ['reactions:read'], ?Workspace $workspace = null): array
    {
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue(($workspace ?? $this->workspace)->id, 'test', $scopes)['plain'];

        return ['Authorization' => "Bearer {$plain}"];
    }

    public function test_api_lists_message_and_media_reactions(): void
    {
        $contact = Contact::withoutGlobalScopes()->create(['workspace_id' => $this->workspace->id, 'name' => 'Ana']);
        $conversation = Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id, 'channel_id' => $this->channel->id, 'contact_id' => $contact->id,
            'external_thread_id' => '151', 'status' => 'open',
        ]);
        $message = Message::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id, 'conversation_id' => $conversation->id, 'channel_id' => $this->channel->id,
            'contact_id' => $contact->id, 'direction' => 'outbound', 'status' => Message::STATUS_SENT, 'type' => 'text',
            'body' => 'Hola', 'external_id' => 'mid.1',
        ]);
        ReactionEvent::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id, 'channel_id' => $this->channel->id, 'kind' => 'message',
            'message_id' => $message->id, 'contact_id' => $contact->id, 'action' => 'react', 'by' => 'contact',
            'emoji' => '❤️', 'reaction' => 'love', 'occurred_at' => now()->subMinute(),
        ]);

        $this->media = [$this->igPost('1801', 10, 2)];
        $this->poll();
        $this->media = [$this->igPost('1801', 12, 2)];
        $this->poll();

        $this->getJson('/api/v1/reactions', $this->api())
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.kind', 'media')
            ->assertJsonPath('data.0.media.caption', 'Post 1801')
            ->assertJsonPath('data.0.likes', ['count' => 12, 'delta' => 2])
            ->assertJsonPath('data.1.kind', 'message')
            ->assertJsonPath('data.1.emoji', '❤️')
            ->assertJsonPath('data.1.message.text', 'Hola')
            ->assertJsonPath('data.1.contact.name', 'Ana');

        $this->getJson('/api/v1/reactions?kind=message', $this->api())->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'message');
        $this->getJson('/api/v1/reactions?kind=otro', $this->api())->assertStatus(422);
        $this->getJson('/api/v1/reactions?channel_id=999', $this->api())->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/reactions?limit=1', $this->api())->assertJsonCount(1, 'data')->assertJsonPath('meta.next_cursor', fn ($c) => is_string($c));
    }

    public function test_api_requires_scope_and_hides_other_workspaces(): void
    {
        ReactionEvent::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id, 'channel_id' => $this->channel->id, 'kind' => 'media',
            'media_id' => '1801', 'like_count' => 3, 'like_delta' => 1, 'occurred_at' => now(),
        ]);
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);

        $this->getJson('/api/v1/reactions', $this->api(['messages:read']))->assertForbidden();
        $this->getJson('/api/v1/reactions', $this->api(workspace: $other))->assertOk()->assertJsonCount(0, 'data');
    }
}
