<?php

namespace Tests\Feature\Channels;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardChannelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_user_lists_channels_with_sanctum_token(): void
    {
        $workspace = Workspace::create(['slug' => 'ws', 'name' => 'WS', 'status' => 'active']);
        $user = User::create(['workspace_id' => $workspace->id, 'name' => 'Jos', 'email' => 'jos@test.com', 'password' => 'secret123', 'role' => 'owner']);
        $token = $user->createToken('dashboard')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/channels')->assertOk();
    }
}
