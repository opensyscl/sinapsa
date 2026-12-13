<?php

namespace Tests\Feature\Channels;

use App\Jobs\SendOutboundMessage;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SendOutboundMessageTest extends TestCase
{
    use RefreshDatabase;

    private function outbound(string $type, array $attrs = []): Message
    {
        $workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        WebhookEndpoint::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'url' => 'https://cliente.test/hook',
            'events' => ['message.failed'],
            'secret_encrypted' => Crypt::encryptString('whsec'),
            'status' => WebhookEndpoint::STATUS_ACTIVE,
        ]);
        $channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'type' => 'instagram',
            'external_id' => '178',
            'display_name' => 'Instagram @tienda',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
        $contact = Contact::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'name' => 'Ana',
            'identifiers' => ['instagram' => '151'],
        ]);
        $conversation = Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'external_thread_id' => '151',
            'status' => 'open',
        ]);

        return Message::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'conversation_id' => $conversation->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'status' => Message::STATUS_QUEUED,
            'type' => $type,
        ] + $attrs);
    }

    public function test_image_sends_the_link_to_instagram(): void
    {
        Http::fake(['*' => Http::response(['message_id' => 'mid.1'])]);
        $message = $this->outbound('image', ['media_url' => 'https://cdn.test/foto.jpg']);

        app()->call([new SendOutboundMessage($message->id), 'handle']);

        $this->assertSame(Message::STATUS_SENT, $message->refresh()->status);
        Http::assertSent(fn (Request $r) => data_get($r->data(), 'message.attachment.payload.url') === 'https://cdn.test/foto.jpg');
    }

    public function test_unsupported_type_fails_and_notifies_webhook(): void
    {
        Queue::fake();
        Http::fake();
        $message = $this->outbound('audio', ['media_url' => 'https://cdn.test/nota.ogg']);

        app()->call([new SendOutboundMessage($message->id), 'handle']);

        $message->refresh();
        $this->assertSame(Message::STATUS_FAILED, $message->status);
        $this->assertSame('unsupported_message_type', $message->error_code);
        Http::assertNothingSent();
        $this->assertSame('message.failed', WebhookDelivery::withoutGlobalScopes()->value('event_type'));
    }

    public function test_exhausted_retries_mark_message_failed(): void
    {
        Queue::fake();
        $message = $this->outbound('text', ['body' => 'Hola']);

        (new SendOutboundMessage($message->id))->failed(new \RuntimeException('Meta send failed [2]: Service unavailable'));

        $message->refresh();
        $this->assertSame(Message::STATUS_FAILED, $message->status);
        $this->assertSame('send_failed', $message->error_code);
        $this->assertSame(1, WebhookDelivery::withoutGlobalScopes()->where('event_type', 'message.failed')->count());
    }
}
