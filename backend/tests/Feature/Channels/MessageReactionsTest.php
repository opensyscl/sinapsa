<?php

namespace Tests\Feature\Channels;

use App\Channels\Instagram\InstagramInboundParser;
use App\Channels\Messenger\MessengerInboundParser;
use App\Jobs\ProcessIncomingMetaWebhook;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ReactionEvent;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookInboundLog;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MessageReactionsTest extends TestCase
{
    use RefreshDatabase;

    private Channel $channel;
    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        WebhookEndpoint::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'url' => 'https://cliente.test/hook',
            'events' => ['message.reaction'],
            'secret_encrypted' => Crypt::encryptString('whsec'),
            'status' => WebhookEndpoint::STATUS_ACTIVE,
        ]);
        $this->channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id,
            'type' => 'instagram',
            'external_id' => '178',
            'display_name' => 'Instagram @tienda',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
        ]);
        $contact = Contact::withoutGlobalScopes()->create(['workspace_id' => $workspace->id, 'name' => 'Ana', 'identifiers' => ['instagram' => '151']]);
        $conversation = Conversation::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id, 'channel_id' => $this->channel->id, 'contact_id' => $contact->id,
            'external_thread_id' => '151', 'status' => 'open',
        ]);
        $this->message = Message::withoutGlobalScopes()->create([
            'workspace_id' => $workspace->id, 'conversation_id' => $conversation->id, 'channel_id' => $this->channel->id,
            'contact_id' => $contact->id, 'direction' => 'outbound', 'status' => Message::STATUS_SENT, 'type' => 'text',
            'body' => 'Sí, enviamos a todo Chile', 'external_id' => 'mid.1',
        ]);
    }

    private function payload(array $reaction, string $sender = '151', string $object = 'instagram'): array
    {
        return ['object' => $object, 'entry' => [[
            'id' => '178',
            'time' => 1797187710,
            'messaging' => [[
                'sender' => ['id' => $sender], 'recipient' => ['id' => '178'], 'timestamp' => 1797187710678,
                'reaction' => $reaction,
            ]],
        ]]];
    }

    private function ingest(array $payload): void
    {
        $log = WebhookInboundLog::create(['source' => 'meta', 'dedupe_key' => uniqid('k', true), 'channel_id' => $this->channel->id, 'payload' => $payload, 'created_at' => now()]);
        app()->call([new ProcessIncomingMetaWebhook($log->id, $this->channel->id, 'instagram'), 'handle']);
    }

    private function events(): array
    {
        return WebhookDelivery::withoutGlobalScopes()->orderBy('id')->get()
            ->map(fn ($d) => data_get($d->payload, 'data.reaction'))->all();
    }

    public function test_parsers_read_reactions(): void
    {
        $react = ['mid' => 'mid.1', 'action' => 'react', 'reaction' => 'love', 'emoji' => '❤️'];

        foreach ([new InstagramInboundParser, new MessengerInboundParser] as $parser) {
            $r = $parser->parse($this->payload($react))->reactions[0];
            $this->assertSame(['mid.1', '151', 'contact', 'react', 'love', '❤️'], [$r->message_external_id, $r->sender_external_id, $r->by, $r->action, $r->reaction, $r->emoji]);
        }

        $own = (new InstagramInboundParser)->parse($this->payload($react, sender: '178'))->reactions[0];
        $this->assertSame('account', $own->by);

        $un = (new InstagramInboundParser)->parse($this->payload(['mid' => 'mid.1', 'action' => 'unreact']))->reactions[0];
        $this->assertSame(['unreact', null, null], [$un->action, $un->reaction, $un->emoji]);

        $this->assertTrue((new InstagramInboundParser)->parse($this->payload(['action' => 'react']))->isEmpty());
    }

    public function test_react_change_and_unreact(): void
    {
        $this->ingest($this->payload(['mid' => 'mid.1', 'action' => 'react', 'reaction' => 'love', 'emoji' => '❤️']));
        $this->assertSame('❤️', $this->message->refresh()->reactions[0]['emoji']);

        // Meta repite el aviso: no cambia nada ni se avisa otra vez
        $this->ingest($this->payload(['mid' => 'mid.1', 'action' => 'react', 'reaction' => 'love', 'emoji' => '❤️']));

        // Cambia de reacción: reemplaza
        $this->ingest($this->payload(['mid' => 'mid.1', 'action' => 'react', 'reaction' => 'laugh', 'emoji' => '😂']));
        $this->assertCount(1, $this->message->refresh()->reactions);
        $this->assertSame('😂', $this->message->reactions[0]['emoji']);

        // La cuenta también reacciona: conviven
        $this->ingest($this->payload(['mid' => 'mid.1', 'action' => 'react', 'reaction' => 'like', 'emoji' => '👍'], sender: '178'));
        $this->assertCount(2, $this->message->refresh()->reactions);

        // El contacto la quita; quitarla otra vez no hace nada
        $this->ingest($this->payload(['mid' => 'mid.1', 'action' => 'unreact']));
        $this->ingest($this->payload(['mid' => 'mid.1', 'action' => 'unreact']));
        $this->assertSame(['account'], array_column($this->message->refresh()->reactions, 'by'));

        // jsonb ordena las claves: se compara sin orden
        $this->assertEquals([
            ['action' => 'react', 'by' => 'contact', 'emoji' => '❤️', 'reaction' => 'love'],
            ['action' => 'react', 'by' => 'contact', 'emoji' => '😂', 'reaction' => 'laugh'],
            ['action' => 'react', 'by' => 'account', 'emoji' => '👍', 'reaction' => 'like'],
            ['action' => 'unreact', 'by' => 'contact', 'emoji' => '😂', 'reaction' => 'laugh'],
        ], $this->events());

        $delivery = WebhookDelivery::withoutGlobalScopes()->orderBy('id')->first();
        $this->assertSame('message.reaction', $delivery->event_type);
        $this->assertSame($this->message->id, data_get($delivery->payload, 'data.message.id'));
        // Historial para el panel: una fila por aviso emitido
        $history = ReactionEvent::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame(['react', 'react', 'react', 'unreact'], $history->pluck('action')->all());
        $this->assertSame(ReactionEvent::KIND_MESSAGE, $history[0]->kind);
        $this->assertSame($this->message->id, $history[0]->message_id);
        $this->assertSame($this->message->contact_id, $history[0]->contact_id);
    }

    public function test_reaction_to_unknown_message_is_ignored(): void
    {
        $this->ingest($this->payload(['mid' => 'mid.viejo', 'action' => 'react', 'reaction' => 'love', 'emoji' => '❤️']));

        $this->assertNull($this->message->refresh()->reactions);
        $this->assertSame([], $this->events());
        $this->assertSame(0, ReactionEvent::withoutGlobalScopes()->count());
    }
}
