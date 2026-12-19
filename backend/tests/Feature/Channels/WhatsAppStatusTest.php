<?php

namespace Tests\Feature\Channels;

use App\Jobs\ProcessIncomingMetaWebhook;
use App\Jobs\SendOutboundMessage;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookInboundLog;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Estados de los mensajes salientes de WhatsApp: enviado, entregado, leído y fallido. */
class WhatsAppStatusTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;
    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        WebhookEndpoint::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'url' => 'https://cliente.test/hook',
            'events' => ['message.*'],
            'secret_encrypted' => Crypt::encryptString('whsec'),
            'status' => WebhookEndpoint::STATUS_ACTIVE,
        ]);
        $this->channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => 'whatsapp',
            'external_id' => 'PHONE_ID',
            'display_name' => 'WhatsApp',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
        $contact = Contact::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Marta',
            'phone' => '+34666123456',
            'identifiers' => ['whatsapp' => '34666123456'],
        ]);
        $conversation = Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $contact->id,
            'external_thread_id' => '34666123456',
            'status' => 'open',
        ]);
        $this->message = Message::create([
            'workspace_id' => $this->workspace->id,
            'conversation_id' => $conversation->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $contact->id,
            'direction' => 'outbound',
            'status' => 'sent',
            'type' => 'text',
            'body' => 'Hola Marta',
            'external_id' => 'wamid.OUT',
            'sent_at' => now()->subMinute(),
        ]);
    }

    private function metaStatus(string $status, array $extra = [], string $wamid = 'wamid.OUT', int $secondsAgo = 0): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'WABA',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => 'PHONE_ID'],
                        'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) (now()->timestamp - $secondsAgo), 'recipient_id' => '34666123456'] + $extra],
                    ],
                ]],
            ]],
        ];
        $log = WebhookInboundLog::create(['source' => 'whatsapp', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id, 'payload' => $payload, 'created_at' => now()]);
        app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'whatsapp'), 'handle']);
    }

    /** @return list<string> */
    private function events(): array
    {
        return WebhookDelivery::withoutGlobalScopes()->orderBy('id')->pluck('event_type')->all();
    }

    public function test_delivered_then_read(): void
    {
        $this->metaStatus('delivered');
        $this->assertSame('delivered', $this->message->fresh()->status);
        $this->assertNotNull($this->message->fresh()->delivered_at);

        $this->metaStatus('read');
        $m = $this->message->fresh();
        $this->assertSame('read', $m->status);
        $this->assertNotNull($m->read_at);

        $this->assertSame(['message.delivered', 'message.read'], $this->events());
    }

    public function test_status_webhook_carries_the_message(): void
    {
        $this->metaStatus('delivered');

        $payload = WebhookDelivery::withoutGlobalScopes()->sole()->payload;
        $this->assertSame('message.delivered', $payload['type']);
        $this->assertSame($this->message->id, data_get($payload, 'data.message.id'));
        $this->assertSame('delivered', data_get($payload, 'data.message.status'));
        $this->assertNotNull(data_get($payload, 'data.message.delivered_at'));
    }

    public function test_read_without_delivered_also_marks_delivered(): void
    {
        $this->metaStatus('read');

        $m = $this->message->fresh();
        $this->assertSame('read', $m->status);
        $this->assertNotNull($m->delivered_at);
        $this->assertEquals($m->read_at, $m->delivered_at);
    }

    public function test_out_of_order_status_does_not_go_back(): void
    {
        $this->metaStatus('read');
        $this->metaStatus('delivered', secondsAgo: 5);
        $this->metaStatus('sent', secondsAgo: 10);

        $this->assertSame('read', $this->message->fresh()->status);
        $this->assertSame(['message.read'], $this->events());
    }

    public function test_repeated_status_is_notified_once(): void
    {
        $this->metaStatus('delivered');
        $this->metaStatus('delivered');

        $this->assertSame(['message.delivered'], $this->events());
    }

    public function test_sent_status_after_our_own_send_is_not_notified_twice(): void
    {
        // El job ya marcó sent y avisó message.sent; Meta confirma con su propio "sent"
        $this->metaStatus('sent');

        $this->assertSame([], $this->events());
    }

    public function test_failed_saves_meta_code_and_reason(): void
    {
        $this->metaStatus('failed', ['errors' => [['code' => 131047, 'title' => 'Re-engagement message', 'message' => 'Re-engagement message', 'error_data' => ['details' => 'More than 24 hours have passed']]]]);

        $m = $this->message->fresh();
        $this->assertSame('failed', $m->status);
        $this->assertSame('131047', $m->error_code);
        $this->assertSame('Re-engagement message', $m->error_message);
        $this->assertNotNull($m->failed_at);

        $payload = WebhookDelivery::withoutGlobalScopes()->sole()->payload;
        $this->assertSame('message.failed', $payload['type']);
        $this->assertSame('131047', data_get($payload, 'data.message.error_code'));
    }

    public function test_failed_after_delivered_is_applied(): void
    {
        $this->metaStatus('delivered');
        $this->metaStatus('failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);

        $this->assertSame('failed', $this->message->fresh()->status);
        $this->assertSame(['message.delivered', 'message.failed'], $this->events());
    }

    public function test_failed_without_errors_gets_a_generic_code(): void
    {
        $this->metaStatus('failed');

        $this->assertSame('send_failed', $this->message->fresh()->error_code);
    }

    public function test_repeated_failed_is_notified_once(): void
    {
        $err = ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]];
        $this->metaStatus('failed', $err);
        $this->metaStatus('failed', $err);

        $this->assertSame(['message.failed'], $this->events());
    }

    public function test_delivered_after_failed_clears_the_error(): void
    {
        $this->metaStatus('failed', ['errors' => [['code' => 131000, 'title' => 'Something went wrong']]]);
        $this->metaStatus('delivered');

        $m = $this->message->fresh();
        $this->assertSame('delivered', $m->status);
        $this->assertNull($m->error_code);
        $this->assertNull($m->failed_at);
        $this->assertSame(['message.failed', 'message.delivered'], $this->events());
    }

    public function test_unknown_wamid_is_ignored(): void
    {
        $this->metaStatus('delivered', wamid: 'wamid.DE_OTRO_LADO');

        $this->assertSame('sent', $this->message->fresh()->status);
        $this->assertSame([], $this->events());
    }

    public function test_status_of_another_channel_message_is_ignored(): void
    {
        $this->message->forceFill(['channel_id' => Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id, 'type' => 'whatsapp', 'external_id' => 'OTRO', 'display_name' => 'Otro',
            'status' => Channel::STATUS_CONNECTED, 'access_token_encrypted' => Crypt::encryptString('tok'),
        ])->id])->save();

        $this->metaStatus('delivered');

        $this->assertSame('sent', $this->message->fresh()->status);
    }

    public function test_unknown_status_name_is_ignored(): void
    {
        $this->metaStatus('deleted');

        $this->assertSame('sent', $this->message->fresh()->status);
        $this->assertSame([], $this->events());
    }

    public function test_read_message_is_not_sent_again_if_the_job_runs_twice(): void
    {
        Http::fake();
        $this->metaStatus('read');

        app()->call([new SendOutboundMessage($this->message->id), 'handle']);

        Http::assertNothingSent();
        $this->assertSame('read', $this->message->fresh()->status);
    }
}
