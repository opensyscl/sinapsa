<?php

namespace Tests\Feature\Channels;

use App\Channels\WhatsAppCloud\Services\MetaEmbeddedSignupService;
use App\Jobs\SendOutboundMessage;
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

/** Responder por WhatsApp Business: tipos, ventana de 24 horas y lo que llega a Meta. */
class WhatsAppSendTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;
    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $this->channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => 'whatsapp',
            'external_id' => 'PNID',
            'display_name' => 'WhatsApp',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
        $this->contact = Contact::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Ana',
            'phone' => '+56911111111',
            'identifiers' => ['whatsapp' => '56911111111'],
        ]);
    }

    private function openWindow(int $hoursAgo = 1): void
    {
        Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $this->contact->id,
            'external_thread_id' => '56911111111',
            'status' => 'open',
            'metadata' => ['last_inbound_at' => now()->subHours($hoursAgo)->toIso8601String()],
        ]);
    }

    private function send(array $body)
    {
        $plain = ApiToken::issue($this->workspace->id, 'test', ['messages:write'])['plain'];

        return $this->postJson('/api/v1/messages', ['channel_id' => $this->channel->id, 'to' => ['contact_id' => $this->contact->id]] + $body, ['Authorization' => "Bearer {$plain}"]);
    }

    /** Manda por la API y corre el job: devuelve lo que recibió Meta. */
    private function sentToMeta(array $body): array
    {
        Queue::fake();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.OUT']]])]);
        $id = $this->send($body)->assertStatus(202)->json('id');
        app()->call([new SendOutboundMessage($id), 'handle']);
        $this->assertSame('sent', Message::withoutGlobalScopes()->find($id)->status);

        $sent = null;
        Http::assertSent(function (Request $r) use (&$sent) {
            $sent = $r->data();

            return str_ends_with($r->url(), '/PNID/messages');
        });

        return $sent;
    }

    public function test_text_inside_window(): void
    {
        $this->openWindow();

        $sent = $this->sentToMeta(['type' => 'text', 'text' => ['body' => 'Hola Ana']]);

        $this->assertSame('56911111111', $sent['to']);
        $this->assertSame(['preview_url' => false, 'body' => 'Hola Ana'], $sent['text']);
    }

    public function test_buttons_go_as_interactive(): void
    {
        $this->openWindow();
        $interactive = [
            'type' => 'button',
            'body' => ['text' => '¿Confirmas la cita?'],
            'action' => ['buttons' => [['type' => 'reply', 'reply' => ['id' => 'SI', 'title' => 'Sí']]]],
        ];

        $sent = $this->sentToMeta(['type' => 'interactive', 'interactive' => $interactive]);

        $this->assertSame('interactive', $sent['type']);
        $this->assertEquals($interactive, $sent['interactive']); // jsonb reordena las claves
    }

    public function test_interactive_without_body_is_rejected(): void
    {
        Queue::fake();
        $this->openWindow();

        $this->send(['type' => 'interactive'])->assertStatus(422)->assertJsonPath('error.param', 'interactive');
        $this->send(['type' => 'interactive', 'interactive' => ['body' => ['text' => 'x']]])->assertStatus(422)->assertJsonPath('error.param', 'interactive.type');
        Queue::assertNothingPushed();
    }

    public function test_location_document_name_and_video_caption(): void
    {
        $this->openWindow();

        $loc = $this->sentToMeta(['type' => 'location', 'location' => ['lat' => -33.45, 'lng' => -70.66, 'name' => 'Oficina']]);
        $this->assertSame(['latitude' => -33.45, 'longitude' => -70.66, 'name' => 'Oficina', 'address' => null], $loc['location']);

        $doc = $this->sentToMeta(['type' => 'document', 'document' => ['link' => 'https://x.test/c.pdf', 'filename' => 'contrato.pdf', 'caption' => 'Firmado']]);
        $this->assertSame(['link' => 'https://x.test/c.pdf', 'filename' => 'contrato.pdf', 'caption' => 'Firmado'], $doc['document']);

        $video = $this->sentToMeta(['type' => 'video', 'video' => ['link' => 'https://x.test/v.mp4', 'caption' => 'Así queda']]);
        $this->assertSame(['link' => 'https://x.test/v.mp4', 'caption' => 'Así queda'], $video['video']);
    }

    public function test_files_need_a_public_link(): void
    {
        Queue::fake();
        $this->openWindow();

        $this->send(['type' => 'image', 'image' => ['caption' => 'sin link']])->assertStatus(422)->assertJsonPath('error.code', 'missing_media_link');
        Queue::assertNothingPushed();
    }

    public function test_outside_24h_only_templates(): void
    {
        $this->openWindow(25);

        Queue::fake();
        $this->send(['type' => 'text', 'text' => ['body' => 'Hola']])->assertStatus(422)->assertJsonPath('error.code', 'outside_24h_window');
        Queue::assertNothingPushed();

        $sent = $this->sentToMeta(['type' => 'template', 'template' => ['name' => 'recordatorio', 'language' => 'es_CL']]);
        $this->assertSame(['name' => 'recordatorio', 'language' => ['code' => 'es_CL']], $sent['template']);
    }

    public function test_first_message_to_a_new_phone_needs_a_template(): void
    {
        Queue::fake();
        $plain = ApiToken::issue($this->workspace->id, 'test', ['messages:write'])['plain'];

        $this->postJson('/api/v1/messages', ['channel_id' => $this->channel->id, 'to' => ['phone' => '+56922222222'], 'type' => 'text', 'text' => ['body' => 'Hola']], ['Authorization' => "Bearer {$plain}"])
            ->assertStatus(422)->assertJsonPath('error.code', 'outside_24h_window');
    }

    public function test_number_outside_whatsapp_fails_without_retry(): void
    {
        $this->openWindow();
        Queue::fake();
        Http::fake(['*' => Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400)]);
        $id = $this->send(['type' => 'text', 'text' => ['body' => 'Hola']])->json('id');

        app()->call([new SendOutboundMessage($id), 'handle']);

        $m = Message::withoutGlobalScopes()->find($id);
        $this->assertSame('failed', $m->status);
        $this->assertSame('131026', $m->error_code);
        Http::assertSentCount(1);
    }

    // ── Conectar: nombre visible del número ───────────────────────

    private function fakeSignup(array $phone, int $status = 200): void
    {
        config(['sinapsa.meta.app_id' => 'APP', 'sinapsa.meta.app_secret' => 'SECRET']);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'SYS']),
            '*/PN2/register' => Http::response(['success' => true]),
            '*/WABA2/subscribed_apps' => Http::response(['success' => true]),
            '*/PN2?*' => Http::response($phone, $status),
        ]);
    }

    public function test_connect_names_the_channel_with_verified_name_and_number(): void
    {
        $this->fakeSignup(['verified_name' => 'Web X', 'display_phone_number' => '+56 9 7924 0770']);

        $channel = app(MetaEmbeddedSignupService::class)->connect($this->workspace->id, 'CODE', 'PN2', 'WABA2');

        $this->assertSame('Web X · +56 9 7924 0770', $channel->display_name);
    }

    public function test_connect_keeps_a_fallback_name_if_meta_does_not_answer(): void
    {
        $this->fakeSignup(['error' => ['message' => 'no']], 500);

        $channel = app(MetaEmbeddedSignupService::class)->connect($this->workspace->id, 'CODE', 'PN2', 'WABA2');

        $this->assertSame('WhatsApp PN2', $channel->display_name);
        $this->assertSame('connected', $channel->status);
    }
}
