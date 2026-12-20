<?php

namespace Tests\Feature\Developers;

use App\Models\ApiRequestLog;
use App\Models\ApiToken;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTokenPanelTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(string $slug): Workspace
    {
        return Workspace::create(['slug' => $slug, 'name' => ucfirst($slug), 'status' => 'active']);
    }

    private function actingIn(Workspace $ws): User
    {
        $user = User::factory()->create(['workspace_id' => $ws->id]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    public function test_new_key_has_public_id_and_last_four_but_never_the_plain_key(): void
    {
        $ws = $this->workspace('cliente-a');
        $this->actingIn($ws);

        $res = $this->postJson('/api/v1/api-tokens', ['name' => 'Mi app', 'scopes' => ['messages:read']])->assertCreated();
        $plain = $res->json('plain_token');

        $res->assertJsonPath('token.last_four', substr($plain, -4));
        $this->assertMatchesRegularExpression('/^key_[A-Za-z0-9]{16}$/', $res->json('token.public_id'));

        $list = $this->getJson('/api/v1/api-tokens')->assertOk();
        $list->assertJsonPath('data.0.public_id', $res->json('token.public_id'))
            ->assertJsonPath('data.0.calls_30d', 0)
            ->assertJsonPath('data.0.is_expired', false);
        $this->assertStringNotContainsString($plain, $list->getContent());
    }

    public function test_list_counts_calls_of_the_last_30_days_per_key(): void
    {
        $ws = $this->workspace('cliente-a');
        $token = ApiToken::issue($ws->id, 'bot', ['*'])['token'];
        $other = ApiToken::issue($ws->id, 'n8n', ['*'])['token'];
        foreach ([now()->subDays(2), now()->subDays(10), now()->subDays(40)] as $when) {
            ApiRequestLog::withoutGlobalScopes()->create([
                'workspace_id' => $ws->id, 'api_token_id' => $token->id, 'method' => 'GET',
                'path' => '/api/v1/channels', 'status' => 200, 'duration_ms' => 5, 'created_at' => $when,
            ]);
        }
        $this->actingIn($ws);

        $rows = collect($this->getJson('/api/v1/api-tokens')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(2, $rows[$token->id]['calls_30d']);
        $this->assertSame(0, $rows[$other->id]['calls_30d']);
    }

    public function test_rename_and_change_scopes_keeps_the_same_key(): void
    {
        $ws = $this->workspace('cliente-a');
        ['token' => $token, 'plain' => $plain] = ApiToken::issue($ws->id, 'bot', ['messages:read']);
        $this->actingIn($ws);

        $this->patchJson("/api/v1/api-tokens/{$token->id}", ['name' => 'Bot ventas', 'scopes' => ['messages:read', 'messages:write']])
            ->assertOk()
            ->assertJsonPath('token.name', 'Bot ventas')
            ->assertJsonPath('token.scopes', ['messages:read', 'messages:write']);

        $this->assertSame($token->id, ApiToken::findByToken($plain)?->id);
    }

    public function test_edit_rejects_unknown_scope_empty_scopes_revoked_and_other_workspace(): void
    {
        $a = $this->workspace('cliente-a');
        $b = $this->workspace('cliente-b');
        $token = ApiToken::issue($a->id, 'bot', ['messages:read'])['token'];
        $foreign = ApiToken::issue($b->id, 'ajena', ['*'])['token'];
        $this->actingIn($a);

        $this->patchJson("/api/v1/api-tokens/{$token->id}", ['scopes' => ['root:all']])->assertStatus(422);
        $this->patchJson("/api/v1/api-tokens/{$token->id}", ['scopes' => []])->assertStatus(422);
        $this->patchJson("/api/v1/api-tokens/{$token->id}", ['name' => ''])->assertStatus(422);
        $this->patchJson("/api/v1/api-tokens/{$foreign->id}", ['name' => 'robada'])->assertNotFound();
        $this->assertSame('ajena', $foreign->fresh()->name);

        $token->revoke();
        $this->patchJson("/api/v1/api-tokens/{$token->id}", ['name' => 'otra'])->assertStatus(422);
        $this->assertSame('bot', $token->fresh()->name);
    }

    public function test_an_api_key_cannot_edit_keys(): void
    {
        $ws = $this->workspace('cliente-a');
        ['token' => $token, 'plain' => $plain] = ApiToken::issue($ws->id, 'bot', ['*']);

        $this->withToken($plain)->patchJson("/api/v1/api-tokens/{$token->id}", ['scopes' => ['*']])->assertUnauthorized();
    }
}
