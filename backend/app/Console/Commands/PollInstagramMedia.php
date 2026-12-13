<?php

namespace App\Console\Commands;

use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\InstagramAdapter;
use App\Models\Channel;
use App\Models\MediaStat;
use App\Models\ReactionEvent;
use App\Webhooks\OutboundEventDispatcher;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Instagram no avisa cuando alguien da me gusta a una publicación. Cada 10 min miramos
 * los me gusta y comentarios de las últimas publicaciones de cada cuenta y, si cambiaron,
 * guardamos un ReactionEvent (kind=media) y emitimos `media.reactions_updated`.
 *
 * Casos:
 *   - Publicación vista por primera vez: se guarda la base, sin aviso.
 *   - Sin cambios: solo se actualiza checked_at.
 *   - like_count null (el dueño ocultó los me gusta): esa diferencia no se calcula ni avisa.
 *   - Publicación borrada o que salió de las últimas N: deja de revisarse, sin aviso.
 *   - Instagram falla o el token venció: log y se sigue con la siguiente cuenta. El estado del
 *     canal no se toca aquí (eso lo hace instagram:refresh-tokens o el envío de mensajes).
 */
class PollInstagramMedia extends Command
{
    protected $signature = 'instagram:poll-media {--limit=25 : Publicaciones recientes por cuenta} {--channel= : Solo este canal}';

    protected $description = 'Revisa me gusta y comentarios de las publicaciones de Instagram y avisa los cambios';

    public function handle(InstagramAdapter $instagram, OutboundEventDispatcher $events): int
    {
        $limit = max(1, min((int) $this->option('limit'), 50));

        $channels = Channel::withoutGlobalScopes()
            ->where('type', ChannelType::Instagram->value)
            ->where('status', Channel::STATUS_CONNECTED)
            ->when($this->option('channel'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($channels as $channel) {
            try {
                $changes = $this->pollChannel($channel, $instagram, $events, $limit);
                $this->info("{$channel->display_name}: {$changes} cambios");
            } catch (Throwable $e) {
                Log::warning('instagram.poll_media.exception', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
                $this->warn("{$channel->display_name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    protected function pollChannel(Channel $channel, InstagramAdapter $instagram, OutboundEventDispatcher $events, int $limit): int
    {
        $result = $instagram->listMedia($channel, $limit);
        if (! $result['ok']) {
            Log::warning('instagram.poll_media.failed', [
                'channel_id' => $channel->id,
                'error_code' => $result['error_code'],
                'error_message' => $result['error_message'],
            ]);
            $this->warn("{$channel->display_name}: {$result['error_code']}");

            return 0;
        }

        $now = now();
        $changes = 0;
        $existing = MediaStat::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->whereIn('media_id', array_column($result['data'], 'id'))
            ->get()
            ->keyBy('media_id');

        foreach ($result['data'] as $m) {
            $stat = $existing->get($m['id']) ?? new MediaStat([
                'workspace_id' => $channel->workspace_id,
                'channel_id' => $channel->id,
                'media_id' => $m['id'],
            ]);
            $isNew = ! $stat->exists;
            $previous = ['like_count' => $stat->like_count, 'comments_count' => $stat->comments_count];

            $stat->fill([
                'product_type' => $m['product_type'],
                'caption' => $m['caption'] !== null ? mb_substr($m['caption'], 0, 2000) : null,
                'permalink' => $m['permalink'],
                'thumbnail_url' => $m['thumbnail_url'] ?? $m['media_url'],
                'like_count' => $m['like_count'],
                'comments_count' => $m['comments_count'],
                'published_at' => $m['published_at'] ? Carbon::parse($m['published_at']) : null,
                'checked_at' => $now,
            ])->save();

            if ($isNew) {
                continue;
            }

            $likeDelta = $this->delta($stat->like_count, $previous['like_count']);
            $commentsDelta = $this->delta($stat->comments_count, $previous['comments_count']);
            if (! $likeDelta && ! $commentsDelta) {
                continue;
            }

            ReactionEvent::withoutGlobalScopes()->create([
                'workspace_id' => $channel->workspace_id,
                'channel_id' => $channel->id,
                'kind' => ReactionEvent::KIND_MEDIA,
                'media_id' => $stat->media_id,
                'like_count' => $stat->like_count,
                'like_delta' => $likeDelta,
                'comments_count' => $stat->comments_count,
                'comments_delta' => $commentsDelta,
                'occurred_at' => $now,
            ]);
            $events->mediaReactions($stat, $previous);
            $changes++;
        }

        return $changes;
    }

    /** null si falta alguno de los dos números (no se puede comparar). */
    protected function delta(?int $now, ?int $before): ?int
    {
        return $now !== null && $before !== null ? $now - $before : null;
    }
}
