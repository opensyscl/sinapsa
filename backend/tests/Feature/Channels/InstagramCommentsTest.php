<?php

namespace Tests\Feature\Channels;

use App\Channels\Instagram\InstagramInboundParser;
use App\Jobs\PerformCommentAction;
use App\Jobs\ProcessIncomingMetaWebhook;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Comment;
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

class InstagramCommentsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        WebhookEndpoint::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'url' => 'https://cliente.test/hook',
            'events' => ['comment.*'],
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
            'config' => ['username' => 'tienda', 'comments_enabled' => true],
        ]);
    }

    private function webhookPayload(array $value, string $field = 'comments'): array
    {
        return ['object' => 'instagram', 'entry' => [[
            'id' => '178',
            'time' => 1797187710,
            'changes' => [['field' => $field, 'value' => $value]],
        ]]];
    }

    private function commentValue(array $overrides = []): array
    {
        return array_merge([
            'id' => '1801',
            'text' => '¿Precio?',
            'from' => ['id' => '151', 'username' => 'ana'],
            'media' => ['id' => 'm-9', 'media_product_type' => 'FEED'],
        ], $overrides);
    }

    private function inbound(array $attrs = []): Comment
    {
        return Comment::withoutGlobalScopes()->create(array_merge([
            'workspace_id' => $this->workspace->id,
            'channel_id' => $this->channel->id,
            'direction' => Comment::DIRECTION_INBOUND,
            'external_id' => '1801',
            'media_id' => 'm-9',
            'media_type' => 'FEED',
            'author_external_id' => '151',
            'author_username' => 'ana',
            'text' => '¿Precio?',
            'status' => Comment::STATUS_RECEIVED,
            'commented_at' => now(),
        ], $attrs));
    }

    private function api(array $scopes = ['comments:read', 'comments:write'], ?Workspace $workspace = null): array
    {
        // Mismo proceso para varias peticiones: que el guard no recuerde el token anterior
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue(($workspace ?? $this->workspace)->id, 'test', $scopes)['plain'];

        return ['Authorization' => "Bearer {$plain}"];
    }

    private function events(): array
    {
        return WebhookDelivery::withoutGlobalScopes()->pluck('event_type')->all();
    }

    // ─── Parser ──────────────────────────────────────────────────

    public function test_parser_reads_comments_and_live_comments(): void
    {
        $parser = new InstagramInboundParser;

        $c = $parser->parse($this->webhookPayload($this->commentValue(['parent_id' => '1700'])))->comments[0];
        $this->assertSame('1801', $c->external_id);
        $this->assertSame('¿Precio?', $c->text);
        $this->assertSame('151', $c->author_external_id);
        $this->assertSame('ana', $c->author_username);
        $this->assertSame('m-9', $c->media_id);
        $this->assertSame('FEED', $c->media_type);
        $this->assertSame('1700', $c->parent_external_id);

        $this->assertCount(1, $parser->parse($this->webhookPayload($this->commentValue(), 'live_comments'))->comments);
    }

    public function test_parser_skips_own_comments_and_comments_without_id(): void
    {
        $parser = new InstagramInboundParser;

        $this->assertTrue($parser->parse($this->webhookPayload($this->commentValue(['from' => ['id' => '178', 'username' => 'tienda']])))->isEmpty());
        $this->assertTrue($parser->parse($this->webhookPayload($this->commentValue(['id' => null])))->isEmpty());
    }

    // ─── Ingesta ─────────────────────────────────────────────────

    public function test_ingest_saves_once_and_notifies_once(): void
    {
        Queue::fake();
        $payload = $this->webhookPayload($this->commentValue());

        foreach ([1, 2] as $_) {
            $log = WebhookInboundLog::create(['source' => 'meta', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id, 'payload' => $payload, 'created_at' => now()]);
            app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'instagram'), 'handle']);
        }

        $comment = Comment::withoutGlobalScopes()->sole();
        $this->assertSame(Comment::DIRECTION_INBOUND, $comment->direction);
        $this->assertSame(Comment::STATUS_RECEIVED, $comment->status);
        $this->assertSame(['comment.received'], $this->events());
    }

    public function test_ingest_links_reply_to_known_parent(): void
    {
        Queue::fake();
        $parent = $this->inbound(['external_id' => '1700']);
        $log = WebhookInboundLog::create(['source' => 'meta', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id,
            'payload' => $this->webhookPayload($this->commentValue(['parent_id' => '1700'])), 'created_at' => now()]);

        app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'instagram'), 'handle']);

        $this->assertSame($parent->id, Comment::withoutGlobalScopes()->where('external_id', '1801')->value('parent_id'));
    }

    // ─── API ─────────────────────────────────────────────────────

    public function test_list_and_show_only_this_workspace(): void
    {
        $comment = $this->inbound();
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);

        $this->getJson('/api/v1/comments?media_id=m-9', $this->api())
            ->assertOk()
            ->assertJsonPath('data.0.id', $comment->id)
            ->assertJsonPath('data.0.author.username', 'ana');
        $this->getJson("/api/v1/comments/{$comment->id}", $this->api())->assertOk()->assertJsonPath('object', 'comment');

        $this->getJson('/api/v1/comments', $this->api(workspace: $other))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/comments/{$comment->id}", $this->api(workspace: $other))->assertForbidden();
    }

    public function test_scopes_are_required(): void
    {
        $comment = $this->inbound();

        $this->getJson('/api/v1/comments', $this->api(['messages:read']))->assertForbidden();
        $this->postJson("/api/v1/comments/{$comment->id}/reply", ['text' => 'Hola'], $this->api(['comments:read']))->assertForbidden();
    }

    public function test_reply_queues_outbound_comment(): void
    {
        Queue::fake();
        $comment = $this->inbound();

        $res = $this->postJson("/api/v1/comments/{$comment->id}/reply", ['text' => 'Te escribimos'], $this->api())
            ->assertStatus(202)
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('direction', 'outbound');

        $reply = Comment::withoutGlobalScopes()->findOrFail($res->json('id'));
        $this->assertSame($comment->id, $reply->parent_id);
        Queue::assertPushedOn('outbound', PerformCommentAction::class, fn ($job) => $job->commentId === $reply->id && $job->action === 'reply');
    }

    public function test_reply_to_a_reply_goes_to_the_top_comment(): void
    {
        Queue::fake();
        $top = $this->inbound(['external_id' => '1700']);
        $child = $this->inbound(['external_id' => '1801', 'parent_external_id' => '1700', 'parent_id' => $top->id]);

        $res = $this->postJson("/api/v1/comments/{$child->id}/reply", ['text' => 'Hola'], $this->api())->assertStatus(202);

        $this->assertSame('1700', $res->json('parent_external_id'));
    }

    public function test_reply_validates_text(): void
    {
        $comment = $this->inbound();

        $this->postJson("/api/v1/comments/{$comment->id}/reply", ['text' => '  '], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'missing_text');
        $this->postJson("/api/v1/comments/{$comment->id}/reply", ['text' => str_repeat('a', 2201)], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'text_too_long');
    }

    public function test_actions_are_rejected_when_comment_or_channel_cannot_act(): void
    {
        $deleted = $this->inbound(['external_id' => '1', 'deleted_at' => now()]);
        $this->postJson("/api/v1/comments/{$deleted->id}/hide", ['hidden' => true], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'comment_deleted');

        $comment = $this->inbound(['external_id' => '2']);

        $this->channel->forceFill(['config' => ['comments_enabled' => false]])->save();
        $this->deleteJson("/api/v1/comments/{$comment->id}", [], $this->api())
            ->assertForbidden()->assertJsonPath('error.code', 'comments_not_enabled');

        $this->channel->forceFill(['status' => Channel::STATUS_DISCONNECTED, 'config' => ['comments_enabled' => true]])->save();
        $this->deleteJson("/api/v1/comments/{$comment->id}", [], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'channel_not_connected');
    }

    public function test_private_reply_once_and_within_seven_days(): void
    {
        Queue::fake();
        $comment = $this->inbound();

        $this->postJson("/api/v1/comments/{$comment->id}/private-reply", ['text' => 'Te paso el precio'], $this->api())
            ->assertStatus(202)->assertJsonPath('private_reply.status', 'queued');
        Queue::assertPushed(PerformCommentAction::class, fn ($job) => $job->action === 'private_reply' && $job->text === 'Te paso el precio');

        $this->postJson("/api/v1/comments/{$comment->id}/private-reply", ['text' => 'Otra vez'], $this->api())
            ->assertStatus(409)->assertJsonPath('error.code', 'private_reply_already_sent');

        $old = $this->inbound(['external_id' => '9', 'commented_at' => now()->subDays(8)]);
        $this->postJson("/api/v1/comments/{$old->id}/private-reply", ['text' => 'Hola'], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'private_reply_window_expired');
    }

    public function test_private_reply_can_be_retried_after_failure(): void
    {
        Queue::fake();
        $comment = $this->inbound(['private_reply_status' => Comment::STATUS_FAILED]);

        $this->postJson("/api/v1/comments/{$comment->id}/private-reply", ['text' => 'Hola'], $this->api())->assertStatus(202);
    }

    public function test_hide_and_private_reply_only_for_inbound(): void
    {
        $ours = $this->inbound(['direction' => Comment::DIRECTION_OUTBOUND, 'status' => Comment::STATUS_SENT]);

        $this->postJson("/api/v1/comments/{$ours->id}/hide", ['hidden' => true], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'comment_not_inbound');
        $this->postJson("/api/v1/comments/{$ours->id}/private-reply", ['text' => 'x'], $this->api())
            ->assertStatus(422)->assertJsonPath('error.code', 'comment_not_inbound');
    }

    // ─── Job ─────────────────────────────────────────────────────

    public function test_job_reply_publishes_and_notifies_sent(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['id' => '1900'])]);
        $top = $this->inbound();
        $reply = $this->inbound(['direction' => Comment::DIRECTION_OUTBOUND, 'external_id' => null,
            'parent_id' => $top->id, 'text' => 'Te escribimos', 'status' => Comment::STATUS_QUEUED]);

        app()->call([new PerformCommentAction($reply->id, 'reply'), 'handle']);

        $reply->refresh();
        $this->assertSame(Comment::STATUS_SENT, $reply->status);
        $this->assertSame('1900', $reply->external_id);
        Http::assertSent(fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/1801/replies')
            && $r['message'] === 'Te escribimos');
        $this->assertSame(['comment.sent'], $this->events());
    }

    public function test_job_private_reply_hide_and_delete(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['success' => true, 'message_id' => 'mid.1'])]);
        $comment = $this->inbound();

        app()->call([new PerformCommentAction($comment->id, 'private_reply', 'Hola'), 'handle']);
        app()->call([new PerformCommentAction($comment->id, 'hide'), 'handle']);
        $this->assertNotNull($comment->refresh()->hidden_at);
        app()->call([new PerformCommentAction($comment->id, 'unhide'), 'handle']);
        app()->call([new PerformCommentAction($comment->id, 'delete'), 'handle']);

        $comment->refresh();
        $this->assertSame(Comment::STATUS_SENT, $comment->private_reply_status);
        $this->assertSame('mid.1', $comment->private_reply_message_id);
        $this->assertNull($comment->hidden_at);
        $this->assertNotNull($comment->deleted_at);
        Http::assertSent(fn (Request $r) => data_get($r->data(), 'recipient.comment_id') === '1801');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE');
        $this->assertSame(['comment.sent', 'comment.hidden', 'comment.unhidden', 'comment.deleted'], $this->events());
    }

    public function test_job_permanent_error_fails_without_retry(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['error' => ['code' => 10, 'message' => 'No permission']], 403)]);
        $comment = $this->inbound();

        app()->call([new PerformCommentAction($comment->id, 'private_reply', 'Hola'), 'handle']);

        $comment->refresh();
        $this->assertSame(Comment::STATUS_FAILED, $comment->private_reply_status);
        $this->assertSame(Comment::STATUS_RECEIVED, $comment->status);
        $this->assertSame(['comment.failed'], $this->events());
    }

    public function test_job_temporary_error_retries_and_fails_at_the_end(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['error' => ['code' => 4, 'message' => 'Rate limit']], 400)]);
        $comment = $this->inbound();
        $job = new PerformCommentAction($comment->id, 'hide');

        try {
            app()->call([$job, 'handle']);
            $this->fail('Debía lanzar para que la cola reintente');
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $this->events());

        $job->failed(new \RuntimeException('agotado'));
        $this->assertSame('send_failed', $comment->refresh()->error_code);
        $this->assertSame(['comment.failed'], $this->events());
    }

    public function test_job_fails_when_channel_disconnected(): void
    {
        Queue::fake();
        Http::fake();
        $this->channel->forceFill(['status' => Channel::STATUS_DISCONNECTED])->save();
        $comment = $this->inbound();

        app()->call([new PerformCommentAction($comment->id, 'delete'), 'handle']);

        $this->assertSame('channel_not_connected', $comment->refresh()->error_code);
        Http::assertNothingSent();
        $this->assertSame(['comment.failed'], $this->events());
    }

    // ─── Publicaciones ───────────────────────────────────────────

    public function test_media_lists_posts_of_the_account(): void
    {
        Http::fake(['*' => Http::response([
            'data' => [['id' => 'm-9', 'caption' => 'Nuevo', 'media_type' => 'IMAGE', 'media_product_type' => 'FEED',
                'media_url' => 'https://cdn.test/a.jpg', 'permalink' => 'https://instagram.com/p/x', 'timestamp' => '2026-12-13T10:00:00+0000', 'comments_count' => 3]],
            'paging' => ['cursors' => ['after' => 'AFT'], 'next' => 'https://graph/next'],
        ])]);

        $this->getJson("/api/v1/channels/{$this->channel->id}/media", $this->api(['channels:read']))
            ->assertOk()
            ->assertJsonPath('data.0.id', 'm-9')
            ->assertJsonPath('data.0.product_type', 'FEED')
            ->assertJsonPath('data.0.comments_count', 3)
            ->assertJsonPath('meta.next_cursor', 'AFT');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/178/media') && str_contains($r->url(), 'fields='));
    }

    public function test_media_errors(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 190, 'message' => 'Token expired']], 400)]);
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);

        $this->getJson("/api/v1/channels/{$this->channel->id}/media", $this->api(['channels:read']))
            ->assertStatus(502)->assertJsonPath('error.code', 'instagram_error');
        $this->getJson("/api/v1/channels/{$this->channel->id}/media", $this->api(['channels:read'], $other))
            ->assertNotFound();

        $this->channel->forceFill(['status' => Channel::STATUS_ERROR])->save();
        $this->getJson("/api/v1/channels/{$this->channel->id}/media", $this->api(['channels:read']))
            ->assertStatus(422)->assertJsonPath('error.code', 'channel_not_connected');
    }
}
