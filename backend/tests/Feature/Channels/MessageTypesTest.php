<?php

namespace Tests\Feature\Channels;

use App\Channels\Instagram\InstagramInboundParser;
use App\Channels\Messenger\MessengerInboundParser;
use App\Jobs\ProcessIncomingMetaWebhook;
use App\Jobs\SendOutboundMessage;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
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

/** Audio y respuestas rápidas en Instagram y Messenger. */
class MessageTypesTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;
    private Contact $contact;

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
        $this->channel = $this->makeChannel('instagram', '178');
        $this->contact = Contact::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Ana',
            'phone' => '+56911111111',
            'identifiers' => ['instagram' => '151', 'messenger' => '251', 'whatsapp' => '56911111111'],
        ]);
    }

    private function makeChannel(string $type, string $externalId): Channel
    {
        return Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => $type,
            'external_id' => $externalId,
            'display_name' => ucfirst($type),
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
    }

    /** Conversación con un mensaje entrante reciente: ventana de 24 horas abierta. */
    private function openWindow(Channel $channel): void
    {
        Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact->id,
            'external_thread_id' => $channel->type === 'whatsapp' ? '56911111111' : $this->contact->identifiers[$channel->type],
            'status' => 'open',
            'metadata' => ['last_inbound_at' => now()->subHour()->toIso8601String()],
        ]);
    }

    private function send(array $body, ?Channel $channel = null)
    {
        $channel ??= $this->channel;
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue($this->workspace->id, 'test', ['messages:write'])['plain'];

        return $this->postJson('/api/v1/messages', ['channel_id' => $channel->id, 'to' => ['contact_id' => $this->contact->id]] + $body, [
            'Authorization' => "Bearer {$plain}",
        ]);
    }

    private function quickReplies(int $n = 2): array
    {
        return array_map(fn ($i) => ['title' => "Opción {$i}", 'payload' => "OPT_{$i}"], range(1, $n));
    }

    // ─── API ─────────────────────────────────────────────────────

    public function test_api_queues_audio_and_text_with_quick_replies(): void
    {
        $this->openWindow($this->channel);

        $this->send(['type' => 'audio', 'audio' => ['link' => 'https://cdn.test/nota.m4a']])
            ->assertStatus(202)
            ->assertJsonPath('type', 'audio')
            ->assertJsonPath('media.url', 'https://cdn.test/nota.m4a');

        $this->send(['type' => 'text', 'text' => ['body' => '¿Qué talla?'], 'quick_replies' => $this->quickReplies()])
            ->assertStatus(202)
            ->assertJsonPath('quick_replies.0', ['title' => 'Opción 1', 'payload' => 'OPT_1'])
            ->assertJsonPath('quick_reply_payload', null);

        Queue::assertPushed(SendOutboundMessage::class, 2);
    }

    public function test_api_rejects_what_the_channel_cannot_send(): void
    {
        $this->openWindow($this->channel);
        $qr = $this->quickReplies();

        $cases = [
            [['type' => 'audio', 'audio' => ['id' => 'media-1']], 'missing_media_link'],
            [['type' => 'audio'], 'missing_media_link'],
            [['type' => 'image', 'image' => ['link' => 'https://cdn.test/a.jpg'], 'quick_replies' => $qr], 'quick_replies_not_supported'],
            [['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => $this->quickReplies(14)], 'invalid_request'],
            [['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => []], 'invalid_request'],
            [['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => [['title' => str_repeat('a', 21), 'payload' => 'X']]], 'invalid_request'],
            [['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => [['title' => 'Sí']]], 'invalid_request'],
            [['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => [['title' => 'Sí', 'payload' => str_repeat('a', 1001)]]], 'invalid_request'],
        ];
        foreach ($cases as [$body, $code]) {
            $this->send($body)->assertStatus(422)->assertJsonPath('error.code', $code);
        }

        // WhatsApp no tiene respuestas rápidas en texto
        $wa = $this->makeChannel('whatsapp', 'pn-1');
        $this->openWindow($wa);
        $this->send(['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => $qr], $wa)
            ->assertStatus(422)->assertJsonPath('error.code', 'quick_replies_not_supported');

        Queue::assertNothingPushed();
        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    public function test_api_keeps_the_24h_window_for_audio_and_quick_replies(): void
    {
        $this->send(['type' => 'audio', 'audio' => ['link' => 'https://cdn.test/nota.m4a']])
            ->assertStatus(422)->assertJsonPath('error.code', 'outside_24h_window');
        $this->send(['type' => 'text', 'text' => ['body' => 'Hola'], 'quick_replies' => $this->quickReplies()])
            ->assertStatus(422)->assertJsonPath('error.code', 'outside_24h_window');
    }

    // ─── Envío a Meta ────────────────────────────────────────────

    private function outbound(Channel $channel, string $type, array $attrs): Message
    {
        $this->openWindow($channel);
        $conversation = Conversation::withoutGlobalScopes()->where('channel_id', $channel->id)->firstOrFail();

        return Message::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'conversation_id' => $conversation->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact->id,
            'direction' => 'outbound',
            'status' => Message::STATUS_QUEUED,
            'type' => $type,
        ] + $attrs);
    }

    public function test_job_sends_audio_to_instagram_and_messenger(): void
    {
        Http::fake(['*' => Http::response(['message_id' => 'mid.1'])]);
        $ig = $this->outbound($this->channel, 'audio', ['media_url' => 'https://cdn.test/nota.m4a']);
        $fb = $this->outbound($this->makeChannel('messenger', 'page-1'), 'audio', ['media_url' => 'https://cdn.test/nota.m4a']);

        app()->call([new SendOutboundMessage($ig->id), 'handle']);
        app()->call([new SendOutboundMessage($fb->id), 'handle']);

        $this->assertSame(Message::STATUS_SENT, $ig->refresh()->status);
        $this->assertSame(Message::STATUS_SENT, $fb->refresh()->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/178/messages')
            && data_get($r->data(), 'message.attachment.type') === 'audio'
            && data_get($r->data(), 'message.attachment.payload.url') === 'https://cdn.test/nota.m4a'
            && data_get($r->data(), 'recipient.id') === '151');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/page-1/messages')
            && data_get($r->data(), 'message.attachment.type') === 'audio');
    }

    public function test_messenger_documents_go_as_file(): void
    {
        Http::fake(['*' => Http::response(['message_id' => 'mid.1'])]);
        $fb = $this->outbound($this->makeChannel('messenger', 'page-1'), 'document', ['media_url' => 'https://cdn.test/catalogo.pdf']);

        app()->call([new SendOutboundMessage($fb->id), 'handle']);

        $this->assertSame(Message::STATUS_SENT, $fb->refresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/page-1/messages')
            && data_get($r->data(), 'message.attachment.type') === 'file'
            && data_get($r->data(), 'message.attachment.payload.url') === 'https://cdn.test/catalogo.pdf'
            && data_get($r->data(), 'recipient.id') === '251');
    }

    public function test_job_sends_quick_replies_to_instagram_and_messenger(): void
    {
        Http::fake(['*' => Http::response(['message_id' => 'mid.2'])]);
        $qr = $this->quickReplies();
        $ig = $this->outbound($this->channel, 'text', ['body' => '¿Qué talla?', 'quick_replies' => $qr]);
        $fb = $this->outbound($this->makeChannel('messenger', 'page-1'), 'text', ['body' => '¿Qué talla?', 'quick_replies' => $qr]);

        app()->call([new SendOutboundMessage($ig->id), 'handle']);
        app()->call([new SendOutboundMessage($fb->id), 'handle']);

        $expected = [
            ['content_type' => 'text', 'title' => 'Opción 1', 'payload' => 'OPT_1'],
            ['content_type' => 'text', 'title' => 'Opción 2', 'payload' => 'OPT_2'],
        ];
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/178/messages')
            && data_get($r->data(), 'message.text') === '¿Qué talla?'
            && data_get($r->data(), 'message.quick_replies') === $expected);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/page-1/messages')
            && data_get($r->data(), 'message.quick_replies') === $expected);
    }

    public function test_job_text_without_quick_replies_sends_only_text(): void
    {
        Http::fake(['*' => Http::response(['message_id' => 'mid.3'])]);
        $msg = $this->outbound($this->channel, 'text', ['body' => 'Hola']);

        app()->call([new SendOutboundMessage($msg->id), 'handle']);

        Http::assertSent(fn (Request $r) => data_get($r->data(), 'message') === ['text' => 'Hola']);
    }

    public function test_job_instagram_rejects_audio_without_url_and_meta_errors(): void
    {
        // Instagram rechaza el archivo (formato, tamaño): falla sin reintentar
        Http::fake(['*' => Http::response(['error' => ['code' => 100, 'message' => 'Invalid audio']], 400)]);
        $msg = $this->outbound($this->channel, 'audio', ['media_url' => 'https://cdn.test/nota.xyz']);

        app()->call([new SendOutboundMessage($msg->id), 'handle']);

        $msg->refresh();
        $this->assertSame(Message::STATUS_FAILED, $msg->status);
        $this->assertSame('100', $msg->error_code);
        $this->assertContains('message.failed', WebhookDelivery::withoutGlobalScopes()->pluck('event_type')->all());
    }

    // ─── Recibir ─────────────────────────────────────────────────

    private function dm(array $message, string $object = 'instagram', string $entryId = '178', string $sender = '151'): array
    {
        return ['object' => $object, 'entry' => [[
            'id' => $entryId,
            'time' => 1797187710,
            'messaging' => [[
                'sender' => ['id' => $sender],
                'recipient' => ['id' => $entryId],
                'timestamp' => 1797187710000,
                'message' => ['mid' => 'mid.' . md5(json_encode($message))] + $message,
            ]],
        ]]];
    }

    public function test_parsers_read_audio_and_quick_reply_payload(): void
    {
        $ig = app(InstagramInboundParser::class)->parse($this->dm(['text' => 'Opción 1', 'quick_reply' => ['payload' => 'OPT_1']]));
        $this->assertSame('Opción 1', $ig->messages[0]->body);
        $this->assertSame('OPT_1', $ig->messages[0]->quick_reply_payload);

        $audio = app(InstagramInboundParser::class)->parse($this->dm(['attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://lookaside.test/a.mp4']]]]));
        $this->assertSame('audio', $audio->messages[0]->type->value);
        $this->assertSame('https://lookaside.test/a.mp4', $audio->messages[0]->media->url);
        $this->assertNull($audio->messages[0]->quick_reply_payload);

        $fb = app(MessengerInboundParser::class)->parse($this->dm(['text' => 'Opción 2', 'quick_reply' => ['payload' => 'OPT_2']], 'page', 'page-1', '251'));
        $this->assertSame('OPT_2', $fb->messages[0]->quick_reply_payload);
    }

    public function test_incoming_quick_reply_and_audio_are_saved_and_notified(): void
    {
        foreach ([
            $this->dm(['text' => 'Opción 1', 'quick_reply' => ['payload' => 'OPT_1']]),
            $this->dm(['attachments' => [['type' => 'audio', 'payload' => ['url' => 'https://lookaside.test/a.mp4']]]]),
        ] as $payload) {
            $log = WebhookInboundLog::create(['source' => 'meta', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id, 'payload' => $payload, 'created_at' => now()]);
            app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'instagram'), 'handle']);
        }

        $text = Message::withoutGlobalScopes()->where('type', 'text')->firstOrFail();
        $this->assertSame('OPT_1', $text->quick_reply_payload);
        $audio = Message::withoutGlobalScopes()->where('type', 'audio')->firstOrFail();
        $this->assertSame('https://lookaside.test/a.mp4', $audio->media_url);

        $events = WebhookDelivery::withoutGlobalScopes()->where('event_type', 'message.received')->get();
        $this->assertCount(2, $events);
        $this->assertSame('OPT_1', data_get($events->firstWhere(fn ($d) => data_get($d->payload, 'data.message.type') === 'text')->payload, 'data.message.quick_reply_payload'));
    }
}
