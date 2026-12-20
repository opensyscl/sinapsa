<?php

namespace Tests\Feature\Channels;

use App\Connect\ConnectSessionTokenService;
use App\Jobs\SendOutboundMessage;
use App\Jobs\SyncWaTemplatesJob;
use App\Models\ApiToken;
use App\Models\Channel;
use App\Models\ConnectSession;
use App\Models\Contact;
use App\Models\WaTemplate;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Plantillas de WhatsApp Business por la API pública. */
class WhatsAppTemplatesApiTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $this->channel = $this->makeChannel('whatsapp', 'PNID');
    }

    private function makeChannel(string $type, string $externalId, ?int $workspaceId = null, string $status = Channel::STATUS_CONNECTED): Channel
    {
        return Channel::withoutGlobalScopes()->create([
            'workspace_id' => $workspaceId ?? $this->workspace->id,
            'type' => $type,
            'external_id' => $externalId,
            'meta_business_id' => 'WABA1',
            'display_name' => ucfirst($type),
            'status' => $status,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
    }

    private function template(string $name, string $status = WaTemplate::STATUS_APPROVED, string $language = 'es', ?Channel $channel = null): WaTemplate
    {
        $channel ??= $this->channel;
        $t = new WaTemplate([
            'channel_id' => $channel->id,
            'name' => $name,
            'language' => $language,
            'category' => 'UTILITY',
            'status' => $status,
            'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}']],
            'meta_template_id' => "meta-{$name}",
        ]);
        $t->workspace_id = $channel->workspace_id;
        $t->save();

        return $t;
    }

    private function api(string $method, string $uri, array $body = [], array $scopes = ['templates:read', 'templates:write'], ?int $workspaceId = null)
    {
        $this->app['auth']->forgetGuards();
        $plain = ApiToken::issue($workspaceId ?? $this->workspace->id, 'test', $scopes)['plain'];

        return $this->json($method, "/api/v1{$uri}", $body, ['Authorization' => "Bearer {$plain}"]);
    }

    private function validBody(array $over = []): array
    {
        return $over + [
            'name' => 'recordatorio_cita',
            'language' => 'es_CL',
            'category' => 'UTILITY',
            'components' => [
                ['type' => 'BODY', 'text' => 'Hola {{1}}, tu cita es el {{2}}.', 'example' => ['body_text' => [['Ana', 'martes 10:00']]]],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Confirmar']]],
            ],
        ];
    }

    // ── Listar y ver ──────────────────────────────────────────────

    public function test_lists_templates_of_the_channel_with_filters(): void
    {
        $this->template('bienvenida');
        $this->template('promo', WaTemplate::STATUS_PENDING);
        $this->template('bienvenida', language: 'en_US');
        $this->template('ajena', channel: $this->makeChannel('whatsapp', 'PN2'));

        $this->api('GET', "/channels/{$this->channel->id}/templates")->assertOk()->assertJsonCount(3, 'data');
        $this->api('GET', "/channels/{$this->channel->id}/templates?status=approved")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.name', 'bienvenida');
        $this->api('GET', "/channels/{$this->channel->id}/templates?language=en_US")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.language', 'en_US');
        $this->api('GET', "/channels/{$this->channel->id}/templates?name=promo")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'PENDING');
    }

    public function test_show_returns_one_template(): void
    {
        $t = $this->template('bienvenida');

        $this->api('GET', "/templates/{$t->id}")->assertOk()
            ->assertJsonPath('template.name', 'bienvenida')
            ->assertJsonPath('template.components.0.type', 'BODY');
    }

    public function test_other_workspace_channel_and_template_are_hidden(): void
    {
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);
        $t = $this->template('bienvenida');

        $this->api('GET', "/channels/{$this->channel->id}/templates", workspaceId: $other->id)->assertNotFound();
        $this->api('GET', "/templates/{$t->id}", workspaceId: $other->id)->assertNotFound();
        $this->api('DELETE', "/templates/{$t->id}", workspaceId: $other->id)->assertNotFound();
        $this->assertNotNull($t->fresh());
    }

    public function test_instagram_channel_has_no_templates(): void
    {
        $ig = $this->makeChannel('instagram', '178');

        $this->api('GET', "/channels/{$ig->id}/templates")->assertStatus(422)->assertJsonPath('error.code', 'channel_type_not_supported');
    }

    public function test_scopes(): void
    {
        $t = $this->template('bienvenida');

        $this->api('GET', "/channels/{$this->channel->id}/templates", scopes: ['messages:write'])->assertStatus(403);
        $this->api('POST', "/channels/{$this->channel->id}/templates", $this->validBody(), ['templates:read'])->assertStatus(403);
        $this->api('DELETE', "/templates/{$t->id}", scopes: ['templates:read'])->assertStatus(403);
        $this->api('POST', "/channels/{$this->channel->id}/templates/sync", scopes: ['templates:read'])->assertStatus(403);
    }

    // ── Crear ─────────────────────────────────────────────────────

    public function test_create_sends_components_as_is_and_stays_pending(): void
    {
        Http::fake(['*/WABA1/message_templates' => Http::response(['id' => '9001', 'status' => 'PENDING', 'category' => 'UTILITY'])]);

        $this->api('POST', "/channels/{$this->channel->id}/templates", $this->validBody())
            ->assertStatus(201)
            ->assertJsonPath('template.status', 'PENDING')
            ->assertJsonPath('template.meta_template_id', '9001');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/WABA1/message_templates')
            && $r['name'] === 'recordatorio_cita'
            && $r['language'] === 'es_CL'
            && $r['components'][0]['example'] === ['body_text' => [['Ana', 'martes 10:00']]]
            && $r['components'][1]['buttons'][0]['text'] === 'Confirmar');
        $this->assertSame(1, WaTemplate::withoutGlobalScopes()->count());
    }

    public function test_create_validation(): void
    {
        Http::fake();
        $url = "/channels/{$this->channel->id}/templates";

        $this->api('POST', $url, $this->validBody(['name' => 'Recordatorio Cita']))->assertStatus(422)->assertJsonPath('error.param', 'name');
        $this->api('POST', $url, $this->validBody(['category' => 'OTRA']))->assertStatus(422)->assertJsonPath('error.param', 'category');
        $this->api('POST', $url, $this->validBody(['components' => [['type' => 'FOOTER', 'text' => 'x']]]))->assertStatus(422)->assertJsonPath('error.code', 'missing_body_component');
        $this->api('POST', $url, $this->validBody(['components' => [['type' => 'OTRO']]]))->assertStatus(422)->assertJsonPath('error.param', 'components.0.type');
        Http::assertNothingSent();
    }

    public function test_create_duplicate_and_meta_rejection(): void
    {
        $this->template('recordatorio_cita', language: 'es_CL');
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid parameter', 'code' => 100]], 400)]);
        $url = "/channels/{$this->channel->id}/templates";

        $this->api('POST', $url, $this->validBody())->assertStatus(422)->assertJsonPath('error.code', 'template_already_exists');
        Http::assertNothingSent();

        $this->api('POST', $url, $this->validBody(['name' => 'otra']))->assertStatus(422)->assertJsonPath('error.code', 'meta_rejected_template');
        $this->assertSame(1, WaTemplate::withoutGlobalScopes()->count());
    }

    public function test_create_on_disconnected_channel(): void
    {
        $off = $this->makeChannel('whatsapp', 'PN3', status: Channel::STATUS_DISCONNECTED);

        $this->api('POST', "/channels/{$off->id}/templates", $this->validBody())->assertStatus(422)->assertJsonPath('error.code', 'channel_not_connected');
    }

    // ── Sincronizar y borrar ──────────────────────────────────────

    public function test_sync_is_queued(): void
    {
        Queue::fake();

        $this->api('POST', "/channels/{$this->channel->id}/templates/sync")->assertStatus(202)->assertJsonPath('status', 'queued');

        Queue::assertPushed(SyncWaTemplatesJob::class, fn ($j) => $j->channelId === $this->channel->id);
    }

    public function test_delete_removes_in_meta_and_locally(): void
    {
        $t = $this->template('bienvenida');
        Http::fake(['*' => Http::response(['success' => true])]);

        $this->api('DELETE', "/templates/{$t->id}")->assertOk()->assertJsonPath('deleted', true);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'name=bienvenida') && str_contains($r->url(), 'hsm_id=meta-bienvenida'));
        $this->assertNull($t->fresh());
    }

    public function test_delete_when_meta_fails_keeps_it(): void
    {
        $t = $this->template('bienvenida');
        Http::fake(['*' => Http::response(['error' => ['message' => 'boom']], 500)]);

        $this->api('DELETE', "/templates/{$t->id}")->assertStatus(502)->assertJsonPath('error.code', 'meta_rejected_delete');
        $this->assertNotNull($t->fresh());
    }

    // ── Al conectar y al enviar ───────────────────────────────────

    public function test_connecting_whatsapp_business_syncs_its_templates(): void
    {
        Queue::fake();
        config(['sinapsa.meta.app_id' => 'APP', 'sinapsa.meta.app_secret' => 'SECRET']);
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'SYS']),
            '*/PN9/register' => Http::response(['success' => true]),
            '*/WABA9/subscribed_apps' => Http::response(['success' => true]),
            '*/PN9?*' => Http::response(['verified_name' => 'Web X', 'display_phone_number' => '+56 9 7924 0770']),
        ]);
        $session = ConnectSession::create([
            'workspace_id' => $this->workspace->id,
            'jti' => ConnectSessionTokenService::newJti(),
            'allowed_channel_types' => ['whatsapp'],
            'status' => ConnectSession::STATUS_PENDING,
            'expires_at' => now()->addMinutes(60),
        ]);
        $jwt = app(ConnectSessionTokenService::class)->issue($session);

        $id = $this->postJson("/api/v1/connect-sessions/{$jwt}/complete", [
            'channel_type' => 'whatsapp', 'code' => 'CODE', 'phone_number_id' => 'PN9', 'waba_id' => 'WABA9',
        ])->assertOk()->json('channel.id');

        Queue::assertPushed(SyncWaTemplatesJob::class, fn ($j) => $j->channelId === $id);
    }

    public function test_sending_a_known_template_that_is_not_approved_is_rejected(): void
    {
        Queue::fake();
        $this->template('promo', WaTemplate::STATUS_REJECTED);
        $this->template('bienvenida');
        $contact = Contact::withoutGlobalScopes()->create(['workspace_id' => $this->workspace->id, 'phone' => '+56911111111', 'identifiers' => ['whatsapp' => '56911111111']]);
        $send = fn (string $name) => $this->api('POST', '/messages', [
            'channel_id' => $this->channel->id,
            'to' => ['contact_id' => $contact->id],
            'type' => 'template',
            'template' => ['name' => $name, 'language' => 'es'],
        ], ['messages:write']);

        $send('promo')->assertStatus(422)->assertJsonPath('error.code', 'template_not_approved');
        $send('bienvenida')->assertStatus(202);
        $send('creada_fuera')->assertStatus(202); // no la conocemos: decide Meta

        Queue::assertPushed(SendOutboundMessage::class, 2);
    }
}
