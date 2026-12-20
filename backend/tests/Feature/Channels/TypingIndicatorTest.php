<?php

namespace Tests\Feature\Channels;

use App\Jobs\SendTypingIndicator;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** "Escribiendo…": POST /v1/messages/{id}/typing y el aviso a Meta en cada canal. */
class TypingIndicatorTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $this->contact = Contact::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Ana',
            'phone' => '+56911111111',
            'identifiers' => ['instagram' => '151', 'messenger' => '251', 'whatsapp' => '56911111111'],
        ]);
    }

    private function channel(string $type, string $externalId, string $status = Channel::STATUS_CONNECTED): Channel
    {
        return Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => $type,
            'external_id' => $externalId,
            'display_name' => ucfirst($type),
            'status' => $status,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
    }

    private function message(Channel $channel, string $direction = 'inbound', ?\DateTimeInterface $at = null, ?int $workspaceId = null): Message
    {
        $conversation = Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $workspaceId ?? $this->workspace->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact->id,
            'external_thread_id' => $channel->type === 'whatsapp' ? '56911111111' : $this->contact->identifiers[$channel->type],
            'status' => 'open',
        ]);
        $m = Message::withoutGlobalScopes()->create([
            'workspace_id' => $workspaceId ?? $this->workspace->id,
            'conversation_id' => $conversation->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact->id,
            'direction' => $direction,
            'status' => $direction === 'inbound' ? 'received' : 'sent',
            'type' => 'text',
            'body' => 'Hola',
            'external_id' => 'wamid.IN1',
        ]);
        if ($at) {
            $m->forceFill(['created_at' => $at])->save();
        }

        return $m;
    }

    private function typing(int $messageId, array $scopes = ['messages:write'], ?int $workspaceId = null)
    {
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue($workspaceId ?? $this->workspace->id, 'test', $scopes)['plain'];

        return $this->postJson("/api/v1/messages/{$messageId}/typing", [], ['Authorization' => "Bearer {$plain}"]);
    }

    // ── API ───────────────────────────────────────────────────────

    public function test_typing_on_an_inbound_message_is_queued(): void
    {
        Queue::fake();
        $m = $this->message($this->channel('whatsapp', 'PNID'));

        $this->typing($m->id)->assertStatus(202)->assertJson(['object' => 'typing', 'message_id' => $m->id, 'status' => 'queued']);

        Queue::assertPushed(SendTypingIndicator::class, fn ($job) => $job->messageId === $m->id);
    }

    public function test_outbound_message_is_rejected(): void
    {
        Queue::fake();
        $m = $this->message($this->channel('whatsapp', 'PNID'), 'outbound');

        $this->typing($m->id)->assertStatus(422)->assertJsonPath('error.code', 'typing_requires_inbound_message');
        Queue::assertNothingPushed();
    }

    public function test_disconnected_channel_is_rejected(): void
    {
        Queue::fake();
        $m = $this->message($this->channel('whatsapp', 'PNID', Channel::STATUS_DISCONNECTED));

        $this->typing($m->id)->assertStatus(422)->assertJsonPath('error.code', 'channel_not_connected');
        Queue::assertNothingPushed();
    }

    public function test_message_older_than_24h_is_rejected(): void
    {
        Queue::fake();
        $m = $this->message($this->channel('whatsapp', 'PNID'), 'inbound', now()->subHours(25));

        $this->typing($m->id)->assertStatus(422)->assertJsonPath('error.code', 'outside_24h_window');
        Queue::assertNothingPushed();
    }

    public function test_message_from_another_workspace_is_not_found(): void
    {
        Queue::fake();
        $m = $this->message($this->channel('whatsapp', 'PNID'));
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);

        $this->typing($m->id, workspaceId: $other->id)->assertStatus(404);
        Queue::assertNothingPushed();
    }

    public function test_requires_messages_write_scope(): void
    {
        Queue::fake();
        $m = $this->message($this->channel('whatsapp', 'PNID'));

        $this->typing($m->id, ['messages:read'])->assertStatus(403);
        Queue::assertNothingPushed();
    }

    // ── Job: lo que se manda a Meta ───────────────────────────────

    public function test_whatsapp_marks_read_and_shows_typing(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $m = $this->message($this->channel('whatsapp', 'PNID'));

        app()->call([new SendTypingIndicator($m->id), 'handle']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/PNID/messages') && $r->data() === [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => 'wamid.IN1',
            'typing_indicator' => ['type' => 'text'],
        ]);
    }

    public function test_instagram_and_messenger_send_typing_on_to_the_contact(): void
    {
        Http::fake(['*' => Http::response(['recipient_id' => 'x'])]);
        $ig = $this->message($this->channel('instagram', '178'));
        $fb = $this->message($this->channel('messenger', 'PAGE1'));

        app()->call([new SendTypingIndicator($ig->id), 'handle']);
        app()->call([new SendTypingIndicator($fb->id), 'handle']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/178/messages') && $r->data() === ['recipient' => ['id' => '151'], 'sender_action' => 'typing_on']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/PAGE1/messages') && $r->data() === ['recipient' => ['id' => '251'], 'sender_action' => 'typing_on']);
    }

    public function test_meta_error_is_logged_and_not_retried(): void
    {
        Http::fake(['*' => Http::response(['error' => ['code' => 131009, 'message' => 'Parameter value is not valid']], 400)]);
        $m = $this->message($this->channel('whatsapp', 'PNID'));

        app()->call([new SendTypingIndicator($m->id), 'handle']);

        $this->assertSame(1, (new SendTypingIndicator($m->id))->tries);
        Http::assertSentCount(1);
    }

    public function test_channel_disconnected_after_queueing_sends_nothing(): void
    {
        Http::fake();
        $channel = $this->channel('whatsapp', 'PNID');
        $m = $this->message($channel);
        $channel->forceFill(['status' => Channel::STATUS_DISCONNECTED])->save();

        app()->call([new SendTypingIndicator($m->id), 'handle']);

        Http::assertNothingSent();
    }
}
