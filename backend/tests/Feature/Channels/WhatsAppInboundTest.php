<?php

namespace Tests\Feature\Channels;

use App\Jobs\ProcessIncomingMetaWebhook;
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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Recibir mensajes de WhatsApp: webhook de Meta, guardado y aviso al integrador. */
class WhatsAppInboundTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'app-secret-test';
    private const PHONE_ID = 'PHONE_NUMBER_ID_TEST';

    private Workspace $workspace;
    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['sinapsa.meta.app_secret' => self::SECRET, 'sinapsa.meta.webhook_verify_token' => 'verify-me']);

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
            'external_id' => self::PHONE_ID,
            'meta_business_id' => 'WABA_TEST',
            'display_name' => 'WhatsApp',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
    }

    // ── Payloads ─────────────────────────────────────────────────

    /** Webhook de Meta con uno o varios mensajes. */
    private function payload(array $messages, array $contacts = [['profile' => ['name' => 'Marta García'], 'wa_id' => '34666123456']], string $phoneId = self::PHONE_ID): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'WABA_TEST',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '34900111222', 'phone_number_id' => $phoneId],
                        'contacts' => $contacts,
                        'messages' => $messages,
                    ],
                ]],
            ]],
        ];
    }

    private function msg(string $type, array $content, string $id = 'wamid.1', string $from = '34666123456'): array
    {
        return ['from' => $from, 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => $type] + $content;
    }

    private function process(array $payload): void
    {
        $log = WebhookInboundLog::create(['source' => 'whatsapp', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id, 'payload' => $payload, 'created_at' => now()]);
        app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'whatsapp'), 'handle']);
    }

    private function postMeta(array $payload, ?string $signature = null)
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/webhooks/meta/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256=' . hash_hmac('sha256', $raw, self::SECRET),
        ], $raw);
    }

    private function events(string $type = 'message.received')
    {
        return WebhookDelivery::withoutGlobalScopes()->where('event_type', $type)->orderBy('id')->get();
    }

    // ── Entrada HTTP ─────────────────────────────────────────────

    public function test_verify_returns_challenge_only_with_the_right_token(): void
    {
        $this->get('/webhooks/meta/whatsapp?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=123')
            ->assertOk()->assertSeeText('123');
        $this->get('/webhooks/meta/whatsapp?hub_mode=subscribe&hub_verify_token=otro&hub_challenge=123')
            ->assertForbidden();
    }

    public function test_signed_webhook_is_logged_and_queued(): void
    {
        $this->postMeta($this->payload([$this->msg('text', ['text' => ['body' => 'Hola']])]))->assertOk();

        $log = WebhookInboundLog::sole();
        $this->assertSame($this->channel->id, $log->channel_id);
        $this->assertSame($this->workspace->id, $log->workspace_id);
        Queue::assertPushed(ProcessIncomingMetaWebhook::class, fn ($job) => $job->channelId === $this->channel->id && $job->channelType === 'whatsapp');
    }

    public function test_bad_or_missing_signature_is_rejected(): void
    {
        $payload = $this->payload([$this->msg('text', ['text' => ['body' => 'Hola']])]);

        $this->postMeta($payload, 'sha256=deadbeef')->assertStatus(401);
        $this->call('POST', '/webhooks/meta/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload))->assertStatus(401);

        $this->assertSame(0, WebhookInboundLog::count());
        Queue::assertNothingPushed();
    }

    public function test_meta_resending_the_same_webhook_is_ignored(): void
    {
        $payload = $this->payload([$this->msg('text', ['text' => ['body' => 'Hola']])]);

        $this->postMeta($payload)->assertOk();
        $this->postMeta($payload)->assertOk()->assertSeeText('Duplicate ignored');

        $this->assertSame(1, WebhookInboundLog::count());
        Queue::assertPushed(ProcessIncomingMetaWebhook::class, 1);
    }

    public function test_same_webhook_arriving_twice_at_once_is_ignored_not_500(): void
    {
        // Meta mandó PARTNER_APP_INSTALLED dos veces a la vez (2026-12-20): el segundo pasó el
        // exists() y chocó con el índice único. Se simula guardando la copia justo antes del insert.
        $payload = $this->payload([$this->msg('text', ['text' => ['body' => 'Hola']])]);
        $key = hash('sha256', json_encode($payload));
        WebhookInboundLog::creating(function (WebhookInboundLog $log) use ($key) {
            if ($log->dedupe_key === $key && ! WebhookInboundLog::where('dedupe_key', $key)->exists()) {
                WebhookInboundLog::query()->insert(['source' => 'whatsapp', 'dedupe_key' => $key, 'payload' => '{}', 'created_at' => now()]);
            }
        });

        // La copia simulada vive dentro del savepoint y se deshace con él; en producción la guardó
        // la otra petición. Lo que importa: 200 (Meta no reintenta) y nada en cola.
        $this->postMeta($payload)->assertOk()->assertSeeText('Duplicate ignored');
        Queue::assertNothingPushed();
    }

    public function test_unknown_phone_number_is_logged_but_not_processed(): void
    {
        $this->postMeta($this->payload([$this->msg('text', ['text' => ['body' => 'Hola']])], phoneId: 'OTRO_NUMERO'))->assertOk();

        $this->assertNull(WebhookInboundLog::sole()->channel_id);
        Queue::assertNothingPushed();
    }

    // ── Guardado y aviso ─────────────────────────────────────────

    public function test_text_creates_contact_conversation_message_and_event(): void
    {
        $this->process($this->payload([$this->msg('text', ['text' => ['body' => 'Hola, info por favor']], 'wamid.A')]));

        $contact = Contact::withoutGlobalScopes()->sole();
        $this->assertSame('Marta García', $contact->name);
        $this->assertSame('+34666123456', $contact->phone);
        $this->assertSame('34666123456', $contact->identifiers['whatsapp']);

        $conversation = Conversation::withoutGlobalScopes()->sole();
        $this->assertSame('34666123456', $conversation->external_thread_id);
        $this->assertSame(1, $conversation->unread_count);
        $this->assertNotNull($conversation->metadata['last_inbound_at']);

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('text', $message->type);
        $this->assertSame('wamid.A', $message->external_id);
        $this->assertSame('Hola, info por favor', $message->body);

        $event = $this->events()->sole();
        $this->assertSame('text', data_get($event->payload, 'data.message.type'));
        $this->assertSame('Hola, info por favor', data_get($event->payload, 'data.message.body'));
        $this->assertSame('whatsapp', data_get($event->payload, 'data.channel.type'));
        $this->assertSame($contact->id, data_get($event->payload, 'data.contact.id'));
    }

    public function test_same_wamid_twice_saves_and_notifies_once(): void
    {
        $this->process($this->payload([$this->msg('text', ['text' => ['body' => 'Hola']], 'wamid.A')]));
        $this->process($this->payload([$this->msg('text', ['text' => ['body' => 'Hola']], 'wamid.A')]));

        $this->assertSame(1, Message::withoutGlobalScopes()->count());
        $this->assertCount(1, $this->events());
    }

    public function test_media_types_keep_caption_and_mime(): void
    {
        Storage::fake('public');
        Http::fake(['*' => Http::response(['error' => ['message' => 'no']], 404)]); // sin archivo: el mensaje entra igual
        $this->process($this->payload([
            $this->msg('image', ['image' => ['id' => 'M1', 'mime_type' => 'image/jpeg', 'caption' => 'El salón']], 'wamid.1'),
            $this->msg('audio', ['audio' => ['id' => 'M2', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]], 'wamid.2'),
            $this->msg('video', ['video' => ['id' => 'M3', 'mime_type' => 'video/mp4']], 'wamid.3'),
            $this->msg('document', ['document' => ['id' => 'M4', 'mime_type' => 'application/pdf', 'filename' => 'contrato.pdf', 'caption' => 'Firmado']], 'wamid.4'),
            $this->msg('sticker', ['sticker' => ['id' => 'M5', 'mime_type' => 'image/webp']], 'wamid.5'),
        ]));

        $byId = Message::withoutGlobalScopes()->orderBy('id')->get()->keyBy('external_id');
        $this->assertSame(['image', 'audio', 'video', 'document', 'sticker'], $byId->pluck('type')->values()->all());
        $this->assertSame('El salón', $byId['wamid.1']->body);
        $this->assertSame('image/jpeg', $byId['wamid.1']->media_mime);
        $this->assertSame('audio/ogg; codecs=opus', $byId['wamid.2']->media_mime);
        $this->assertSame('Firmado', $byId['wamid.4']->body);
        $this->assertCount(5, $this->events());
        // Una sola conversación y un solo contacto para los 5
        $this->assertSame(1, Conversation::withoutGlobalScopes()->count());
        $this->assertSame(5, Conversation::withoutGlobalScopes()->sole()->unread_count);
    }

    public function test_inbound_media_is_downloaded_and_url_goes_in_the_webhook(): void
    {
        Storage::fake('public');
        Http::fake([
            '*/M1' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=M1', 'mime_type' => 'image/jpeg']),
            'lookaside.fbsbx.com/*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $this->process($this->payload([$this->msg('image', ['image' => ['id' => 'M1', 'mime_type' => 'image/jpeg', 'caption' => 'El salón']], 'wamid.1')]));

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame('image/jpeg', $message->media_mime);
        $this->assertMatchesRegularExpression('#/storage/media/' . $this->workspace->id . '/[A-Za-z0-9]{40}\.jpg$#', $message->media_url);
        $path = 'media/' . $this->workspace->id . '/' . basename($message->media_url);
        Storage::disk('public')->assertExists($path);
        $this->assertSame('JPEGDATA', Storage::disk('public')->get($path));
        $this->assertSame($message->media_url, data_get($this->events()->sole()->payload, 'data.message.media_url'));
        // La descarga lleva el token del canal
        Http::assertSent(fn ($r) => str_contains($r->url(), 'lookaside') && $r->hasHeader('Authorization', 'Bearer tok'));
    }

    public function test_media_download_failure_still_saves_the_message(): void
    {
        Storage::fake('public');
        Http::fake([
            '*/M1' => Http::response(['url' => 'https://lookaside.fbsbx.com/x'], 200),
            'lookaside.fbsbx.com/*' => Http::response('', 403),
        ]);

        $this->process($this->payload([$this->msg('audio', ['audio' => ['id' => 'M1', 'mime_type' => 'audio/ogg; codecs=opus']], 'wamid.1')]));

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertNull($message->media_url);
        $this->assertSame('audio/ogg; codecs=opus', $message->media_mime);
        $this->assertCount(1, $this->events());
        $this->assertEmpty(Storage::disk('public')->allFiles());
    }

    public function test_repeated_webhook_does_not_download_again(): void
    {
        Storage::fake('public');
        Http::fake([
            '*/M1' => Http::response(['url' => 'https://lookaside.fbsbx.com/x', 'mime_type' => 'video/mp4']),
            'lookaside.fbsbx.com/*' => Http::response('MP4', 200),
        ]);
        $payload = $this->payload([$this->msg('video', ['video' => ['id' => 'M1', 'mime_type' => 'video/mp4']], 'wamid.1')]);

        $this->process($payload);
        $this->process($payload);

        Http::assertSentCount(2); // id → URL y el archivo, una sola vez
        $this->assertCount(1, Storage::disk('public')->allFiles());
        $this->assertStringEndsWith('.mp4', Message::withoutGlobalScopes()->sole()->media_url);
    }

    public function test_location_is_saved_and_notified(): void
    {
        $this->process($this->payload([$this->msg('location', ['location' => ['latitude' => 39.47, 'longitude' => -0.37, 'name' => 'Oficina', 'address' => 'Calle Colón 1']])]));

        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame('location', $message->type);
        $this->assertSame(['lat' => 39.47, 'lng' => -0.37, 'name' => 'Oficina', 'address' => 'Calle Colón 1'], $message->location);
        $this->assertSame('Oficina', data_get($this->events()->sole()->payload, 'data.message.location.name'));
    }

    public function test_button_and_list_replies_arrive_as_text_with_payload(): void
    {
        $this->process($this->payload([
            $this->msg('interactive', ['interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'SI', 'title' => 'Sí, quiero']]], 'wamid.1'),
            $this->msg('interactive', ['interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'TALLA_M', 'title' => 'M', 'description' => 'Mediana']]], 'wamid.2'),
            $this->msg('button', ['button' => ['text' => 'Confirmar cita', 'payload' => 'CITA_OK']], 'wamid.3'),
        ]));

        $byId = Message::withoutGlobalScopes()->orderBy('id')->get()->keyBy('external_id');
        foreach (['wamid.1' => ['Sí, quiero', 'SI'], 'wamid.2' => ['M', 'TALLA_M'], 'wamid.3' => ['Confirmar cita', 'CITA_OK']] as $id => [$body, $payload]) {
            $this->assertSame('text', $byId[$id]->type);
            $this->assertSame($body, $byId[$id]->body);
            $this->assertSame($payload, $byId[$id]->quick_reply_payload);
        }
        $this->assertSame(['SI', 'TALLA_M', 'CITA_OK'], $this->events()->map(fn ($d) => data_get($d->payload, 'data.message.quick_reply_payload'))->all());
    }

    public function test_unsupported_type_is_saved_as_unknown(): void
    {
        $this->process($this->payload([
            $this->msg('contacts', ['contacts' => [['name' => ['formatted_name' => 'Pedro']]]], 'wamid.1'),
            $this->msg('unsupported', ['errors' => [['code' => 131051, 'title' => 'Message type unknown']]], 'wamid.2'),
        ]));

        $this->assertSame(['unknown', 'unknown'], Message::withoutGlobalScopes()->orderBy('id')->pluck('type')->all());
        $this->assertCount(2, $this->events());
    }

    public function test_reaction_updates_the_message_instead_of_creating_one(): void
    {
        $this->process($this->payload([$this->msg('text', ['text' => ['body' => 'Hola']], 'wamid.A')]));

        $this->process($this->payload([$this->msg('reaction', ['reaction' => ['message_id' => 'wamid.A', 'emoji' => '❤️']], 'wamid.R1')]));
        $message = Message::withoutGlobalScopes()->sole();
        $this->assertSame('❤️', $message->reactions[0]['emoji']);
        $this->assertSame('contact', $message->reactions[0]['by']);

        // Emoji vacío: la quitó
        $this->process($this->payload([$this->msg('reaction', ['reaction' => ['message_id' => 'wamid.A', 'emoji' => '']], 'wamid.R2')]));
        $this->assertNull($message->fresh()->reactions);

        $this->assertSame(1, Message::withoutGlobalScopes()->count());
        $this->assertSame(['react', 'unreact'], $this->events('message.reaction')->map(fn ($d) => data_get($d->payload, 'data.reaction.action'))->all());
        $this->assertSame('❤️', data_get($this->events('message.reaction')->last()->payload, 'data.reaction.emoji'));
    }

    public function test_reaction_to_unknown_message_is_ignored(): void
    {
        $this->process($this->payload([$this->msg('reaction', ['reaction' => ['message_id' => 'wamid.NO', 'emoji' => '👍']])]));

        $this->assertSame(0, Message::withoutGlobalScopes()->count());
        $this->assertCount(0, $this->events('message.reaction'));
    }

    public function test_several_contacts_in_one_webhook(): void
    {
        $this->process($this->payload(
            [
                $this->msg('text', ['text' => ['body' => 'Soy Marta']], 'wamid.1', '34666123456'),
                $this->msg('text', ['text' => ['body' => 'Soy Luis']], 'wamid.2', '34777000111'),
            ],
            [
                ['profile' => ['name' => 'Marta García'], 'wa_id' => '34666123456'],
                ['profile' => ['name' => 'Luis'], 'wa_id' => '34777000111'],
            ],
        ));

        $this->assertSame(['Marta García', 'Luis'], Contact::withoutGlobalScopes()->orderBy('id')->pluck('name')->all());
        $this->assertSame(2, Conversation::withoutGlobalScopes()->count());
    }

    public function test_existing_contact_with_same_phone_is_reused(): void
    {
        $existing = Contact::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Marta',
            'phone' => '+34666123456',
            'identifiers' => ['instagram' => '151'],
        ]);

        $this->process($this->payload([$this->msg('text', ['text' => ['body' => 'Hola']])]));

        $this->assertSame(1, Contact::withoutGlobalScopes()->count());
        $existing->refresh();
        $this->assertEquals(['instagram' => '151', 'whatsapp' => '34666123456'], $existing->identifiers);
        $this->assertSame('Marta García', $existing->name);
        $this->assertSame($existing->id, Message::withoutGlobalScopes()->sole()->contact_id);
    }

    public function test_status_only_webhook_creates_no_message(): void
    {
        $payload = $this->payload([]);
        unset($payload['entry'][0]['changes'][0]['value']['messages'], $payload['entry'][0]['changes'][0]['value']['contacts']);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [['id' => 'wamid.X', 'status' => 'delivered', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '34666123456']];

        $this->process($payload);

        $this->assertSame(0, Message::withoutGlobalScopes()->count());
        $this->assertSame(0, Contact::withoutGlobalScopes()->count());
        $this->assertNotNull(WebhookInboundLog::sole()->processed_at);
    }

    public function test_deleted_channel_marks_the_log_and_does_not_throw(): void
    {
        $log = WebhookInboundLog::create(['source' => 'whatsapp', 'dedupe_key' => 'k1', 'channel_id' => null, 'payload' => $this->payload([]), 'created_at' => now()]);

        app()->call([new ProcessIncomingMetaWebhook($log->id, 999999, 'whatsapp'), 'handle']);

        $this->assertSame('Channel not found', $log->fresh()->processing_error);
    }

    public function test_processing_error_is_logged_and_rethrown_for_retry(): void
    {
        // Payload roto: el parser falla
        $log = WebhookInboundLog::create(['source' => 'whatsapp', 'dedupe_key' => 'k1', 'channel_id' => $this->channel->id, 'payload' => ['entry' => 'no-es-lista'], 'created_at' => now()]);

        try {
            app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'whatsapp'), 'handle']);
            $this->fail('Debió lanzar la excepción para que la cola reintente.');
        } catch (\Throwable) {
        }

        $this->assertNotNull($log->fresh()->processing_error);
        $this->assertNull($log->fresh()->processed_at);
        $this->assertSame(5, (new ProcessIncomingMetaWebhook(1, 1, 'whatsapp'))->tries);
    }
}
