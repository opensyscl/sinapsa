<?php

namespace Tests\Feature\Channels;

use App\Jobs\PerformCommentAction;
use App\Jobs\PublishInstagramMedia;
use App\Models\Channel;
use App\Models\Comment;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Sección Instagram del panel: comentarios, publicar y subir archivos con la sesión del usuario (Sanctum). */
class InstagramPanelTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;
    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->workspace = Workspace::create(['slug' => 'cliente-a', 'name' => 'Cliente A', 'status' => 'active']);
        $this->channel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $this->workspace->id,
            'type' => 'instagram',
            'external_id' => '178',
            'display_name' => 'Instagram @tienda',
            'status' => Channel::STATUS_CONNECTED,
            'access_token_encrypted' => Crypt::encryptString('tok'),
            'config' => ['username' => 'tienda', 'comments_enabled' => true, 'publish_enabled' => true],
        ]);
    }

    private function actingIn(Workspace $ws): void
    {
        $this->actingAs(User::factory()->create(['workspace_id' => $ws->id]), 'sanctum');
    }

    private function comment(Workspace $ws, Channel $channel, string $externalId): Comment
    {
        return Comment::withoutGlobalScopes()->create([
            'workspace_id' => $ws->id,
            'channel_id' => $channel->id,
            'direction' => Comment::DIRECTION_INBOUND,
            'external_id' => $externalId,
            'media_id' => 'm-9',
            'media_type' => 'FEED',
            'author_external_id' => '151',
            'author_username' => 'ana',
            'text' => '¿Precio?',
            'status' => Comment::STATUS_RECEIVED,
            'commented_at' => now(),
        ]);
    }

    public function test_panel_lists_only_its_workspace_comments(): void
    {
        $mine = $this->comment($this->workspace, $this->channel, '1801');
        $other = Workspace::create(['slug' => 'otro', 'name' => 'Otro', 'status' => 'active']);
        $otherChannel = Channel::withoutGlobalScopes()->create([
            'workspace_id' => $other->id, 'type' => 'instagram', 'external_id' => '999',
            'display_name' => 'Otro', 'status' => Channel::STATUS_CONNECTED,
        ]);
        $theirs = $this->comment($other, $otherChannel, '1802');

        $this->actingIn($this->workspace);
        $ids = collect($this->getJson("/api/v1/comments?channel_id={$this->channel->id}")->assertOk()->json('data'))->pluck('id');

        $this->assertSame([$mine->id], $ids->all());
        $this->getJson("/api/v1/comments/{$theirs->id}")->assertForbidden();
    }

    public function test_panel_replies_hides_and_deletes(): void
    {
        $c = $this->comment($this->workspace, $this->channel, '1801');
        $this->actingIn($this->workspace);

        $this->postJson("/api/v1/comments/{$c->id}/reply", ['text' => 'Te escribimos por DM'])->assertStatus(202);
        $this->postJson("/api/v1/comments/{$c->id}/hide", ['hidden' => true])->assertStatus(202);
        $this->deleteJson("/api/v1/comments/{$c->id}")->assertStatus(202);

        Queue::assertPushed(PerformCommentAction::class, 3);
    }

    public function test_panel_publishes_an_image(): void
    {
        $this->actingIn($this->workspace);

        $this->postJson("/api/v1/channels/{$this->channel->id}/publications", [
            'type' => 'image',
            'caption' => 'Hola',
            'media' => [['type' => 'image', 'url' => 'https://api.sinapsahq.com/storage/uploads/1/a.jpg']],
        ])->assertStatus(202)->assertJsonPath('status', 'queued');

        Queue::assertPushed(PublishInstagramMedia::class);
        $this->getJson("/api/v1/publications?channel_id={$this->channel->id}")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_upload_returns_a_public_url_for_jpeg_and_video(): void
    {
        Storage::fake('public');
        $this->actingIn($this->workspace);

        $photo = $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->image('foto.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('type', 'image');
        $path = 'uploads/' . $this->workspace->id . '/' . basename($photo->json('url'));
        Storage::disk('public')->assertExists($path);

        $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->create('reel.mp4', 1000, 'video/mp4')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('type', 'video');
    }

    public function test_upload_rejects_other_formats_big_files_and_guests(): void
    {
        Storage::fake('public');
        $headers = ['Accept' => 'application/json'];

        $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->image('foto.jpg')], $headers)->assertUnauthorized();

        $this->actingIn($this->workspace);
        $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->image('foto.png')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->create('reel.mp4', 51201, 'video/mp4')], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post('/api/v1/uploads', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('file');
    }
}
