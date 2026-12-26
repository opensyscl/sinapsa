<?php

namespace Tests\Feature\Channels;

use App\Jobs\ProcessIncomingMetaWebhook;
use App\Jobs\SendOutboundMessage;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookInboundLog;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Instagram y Messenger no mandan el nombre ni la foto en el webhook: se piden a Meta y van en message.received. */
class ContactProfileTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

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
    }

    private function channel(string $type, string $externalId): Channel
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

    private function receive(Channel $channel, string $sender, string $text): void
    {
        $payload = ['object' => $channel->type === 'messenger' ? 'page' : 'instagram', 'entry' => [[
            'id' => $channel->external_id,
            'time' => 1797187710,
            'messaging' => [[
                'sender' => ['id' => $sender],
                'recipient' => ['id' => $channel->external_id],
                'timestamp' => 1797187710000,
                'message' => ['mid' => 'mid.'.md5($sender.$text), 'text' => $text],
            ]],
        ]]];
        $log = WebhookInboundLog::create(['source' => 'meta', 'dedupe_key' => uniqid('k', true), 'channel_id' => $channel->id, 'payload' => $payload, 'created_at' => now()]);
        app()->call([new ProcessIncomingMetaWebhook($log->id, $channel->id, $channel->type), 'handle']);
    }

    public function test_instagram_dm_brings_the_senders_name_and_photo(): void
    {
        $foto = 'https://scontent.cdninstagram.test/v/'.str_repeat('a', 300).'.jpg';
        Http::fake(['*/151*' => Http::response(['name' => 'Ana Pérez', 'username' => 'ana', 'profile_pic' => $foto])]);
        $channel = $this->channel('instagram', '178');

        $this->receive($channel, '151', 'Hola');
        $this->receive($channel, '151', 'Otra vez');

        $contact = Contact::withoutGlobalScopes()->sole();
        $this->assertSame('Ana Pérez', $contact->name);
        $this->assertSame($foto, $contact->avatar_url);
        // Con nombre y foto ya no se vuelve a preguntar.
        Http::assertSentCount(1);

        $delivery = WebhookDelivery::withoutGlobalScopes()->where('event_type', 'message.received')->firstOrFail();
        $this->assertSame('Ana Pérez', data_get($delivery->payload, 'data.contact.name'));
        $this->assertSame($foto, data_get($delivery->payload, 'data.contact.avatar_url'));
    }

    public function test_without_a_name_instagram_falls_back_to_the_username(): void
    {
        Http::fake(['*/151*' => Http::response(['username' => 'ana.tienda'])]);

        $this->receive($this->channel('instagram', '178'), '151', 'Hola');

        $this->assertSame('ana.tienda', Contact::withoutGlobalScopes()->sole()->name);
    }

    public function test_messenger_joins_first_and_last_name(): void
    {
        Http::fake(['*/251*' => Http::response(['first_name' => 'Ana', 'last_name' => 'Pérez', 'profile_pic' => 'https://platform-lookaside.test/p.jpg'])]);

        $this->receive($this->channel('messenger', 'page-1'), '251', 'Hola');

        $contact = Contact::withoutGlobalScopes()->sole();
        $this->assertSame('Ana Pérez', $contact->name);
        $this->assertSame('https://platform-lookaside.test/p.jpg', $contact->avatar_url);
    }

    public function test_two_instagram_senders_are_two_contacts_and_two_conversations(): void
    {
        Http::fake([
            '*/151*' => Http::response(['name' => 'Ana']),
            '*/152*' => Http::response(['name' => 'Beto']),
        ]);
        $channel = $this->channel('instagram', '178');

        $this->receive($channel, '151', 'Hola');
        $this->receive($channel, '152', 'Buenas');

        $this->assertSame(['Ana', 'Beto'], Contact::withoutGlobalScopes()->orderBy('id')->pluck('name')->all());
        $this->assertSame(2, Conversation::withoutGlobalScopes()->distinct('contact_id')->count('contact_id'));
    }

    public function test_a_chat_pointing_to_another_person_is_fixed_when_its_owner_writes_and_the_reply_goes_to_them(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::createFromTimestamp(1797187720)); // dentro de las 24 h del mensaje
        Http::fake(['*' => Http::response(['name' => 'X', 'message_id' => 'mid.out'])]);
        $channel = $this->channel('instagram', '178');
        $this->receive($channel, '151', 'Hola');
        $this->receive($channel, '152', 'Buenas');
        $ana = Contact::withoutGlobalScopes()->where('identifiers->instagram', '151')->sole();
        $beto = Contact::withoutGlobalScopes()->where('identifiers->instagram', '152')->sole();
        $chat = Conversation::withoutGlobalScopes()->where('external_thread_id', '152')->sole();
        $chat->forceFill(['contact_id' => $ana->id])->save();

        $this->receive($channel, '152', '¿Tienen talla M?');

        $this->assertSame($beto->id, $chat->refresh()->contact_id);
        $this->assertSame($ana->id, Conversation::withoutGlobalScopes()->where('external_thread_id', '151')->sole()->contact_id);

        $this->actingAs(User::factory()->create(['workspace_id' => $this->workspace->id]), 'sanctum');
        $this->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'body' => 'Sí'])->assertSuccessful();
        $reply = Message::withoutGlobalScopes()->where('direction', 'outbound')->sole();
        app()->call([new SendOutboundMessage($reply->id), 'handle']);

        Http::assertSent(fn ($r) => data_get($r->data(), 'recipient.id') === '152');
        Http::assertNotSent(fn ($r) => data_get($r->data(), 'recipient.id') === '151');
        $this->assertSame('sent', $reply->refresh()->status);
    }

    public function test_if_meta_does_not_give_the_profile_it_does_not_ask_on_every_message(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'No permission']], 400)]);
        $channel = $this->channel('instagram', '178');

        $this->receive($channel, '151', 'Hola');
        $this->receive($channel, '151', 'Otra vez');

        $this->assertNull(Contact::withoutGlobalScopes()->sole()->name);
        Http::assertSentCount(1);
    }
}
