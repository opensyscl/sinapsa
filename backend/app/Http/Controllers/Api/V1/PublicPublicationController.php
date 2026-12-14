<?php

namespace App\Http\Controllers\Api\V1;

use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Jobs\PublishInstagramMedia;
use App\Models\Channel;
use App\Models\Publication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Publicar en Instagram por API pública.
 *
 *   POST /api/v1/channels/{id}/publications  { type, media: [{type, url}], caption?, share_to_feed?, client_reference? }  202
 *   GET  /api/v1/publications                lista (channel_id, status, type; cursor)
 *   GET  /api/v1/publications/{id}
 *
 * El resultado llega por webhook: media.published o media.publish_failed.
 */
class PublicPublicationController extends Controller
{
    /** Límites de Instagram */
    public const CAPTION_MAX = 2200;
    public const CAROUSEL_MIN = 2;
    public const CAROUSEL_MAX = 10;

    public function index(Request $request): JsonResponse
    {
        $q = Publication::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $request->user()->workspace_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($channelId = $request->integer('channel_id')) {
            $q->where('channel_id', $channelId);
        }
        if ($status = $request->string('status')->toString()) {
            $q->where('status', $status);
        }
        if ($type = $request->string('type')->toString()) {
            $q->where('type', $type);
        }

        $limit = max(1, min((int) $request->integer('limit', 50), 200));
        $page = $q->cursorPaginate($limit);

        return response()->json([
            'data' => collect($page->items())->map->toPublicArray()->values(),
            'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
        ]);
    }

    public function show(Request $request, string $publication): JsonResponse
    {
        $pub = ctype_digit($publication) ? Publication::withoutGlobalScopes()->find((int) $publication) : null;
        if (! $pub || $pub->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Publication not found in this workspace.');
        }

        return response()->json($pub->toPublicArray());
    }

    public function store(Request $request, Channel $channel): JsonResponse
    {
        $this->assertCanPublish($request, $channel);

        $type = (string) $request->input('type');
        if (! in_array($type, Publication::TYPES, true)) {
            throw ApiException::invalidRequest('invalid_type', 'type must be one of: ' . implode(', ', Publication::TYPES) . '.', 'type');
        }

        $items = $this->items($request, $type);

        $caption = $request->input('caption');
        if ($caption !== null && ! is_string($caption)) {
            throw ApiException::invalidRequest('invalid_caption', 'caption must be a string.', 'caption');
        }
        $caption = $caption !== null ? trim($caption) : null;
        if ($type === Publication::TYPE_STORY && $caption) {
            throw ApiException::invalidRequest('caption_not_allowed', 'Instagram stories do not have a caption.', 'caption');
        }
        if ($caption !== null && mb_strlen($caption) > self::CAPTION_MAX) {
            throw ApiException::invalidRequest('caption_too_long', 'caption can have at most ' . self::CAPTION_MAX . ' characters.', 'caption');
        }

        $reference = $request->input('client_reference');
        if ($reference !== null && (! is_string($reference) || mb_strlen($reference) > 255)) {
            throw ApiException::invalidRequest('invalid_client_reference', 'client_reference must be a string of up to 255 characters.', 'client_reference');
        }

        $pub = Publication::create([
            'workspace_id' => $channel->workspace_id,
            'channel_id' => $channel->id,
            'type' => $type,
            'caption' => $caption ?: null,
            'items' => $items,
            'share_to_feed' => $request->boolean('share_to_feed', true),
            'client_reference' => $reference,
            'status' => Publication::STATUS_QUEUED,
        ]);

        PublishInstagramMedia::dispatch($pub->id)->onQueue('outbound');

        return response()->json($pub->toPublicArray(), 202);
    }

    // ─────────────────────────────────────────────────────────────

    protected function assertCanPublish(Request $request, Channel $channel): void
    {
        if ($channel->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Channel not found in this workspace.');
        }
        if ($channel->type !== ChannelType::Instagram->value) {
            throw ApiException::invalidRequest('channel_type_not_supported', 'Only Instagram channels can publish.');
        }
        if (! $channel->isConnected()) {
            throw ApiException::invalidRequest('channel_not_connected', 'The channel is not connected. Ask the user to reconnect it.');
        }
        if (! InstagramBusinessLoginService::channelHasPublish($channel)) {
            throw ApiException::permission('publish_not_enabled', 'This Instagram account did not grant publishing permissions. Ask the user to reconnect it.');
        }
    }

    /**
     * media: [{type: image|video, url}] con URL https pública (Instagram la descarga).
     *   image    → 1 imagen
     *   reel     → 1 video
     *   story    → 1 imagen o video
     *   carousel → 2 a 10, imágenes o videos
     *
     * @return list<array{type: string, url: string, container_id: null}>
     */
    protected function items(Request $request, string $type): array
    {
        $media = $request->input('media');
        if (! is_array($media) || $media === [] || ! array_is_list($media)) {
            throw ApiException::invalidRequest('missing_media', 'media must be a list with at least one item.', 'media');
        }

        $items = [];
        foreach ($media as $i => $m) {
            $kind = is_array($m) ? ($m['type'] ?? null) : null;
            $url = is_array($m) ? ($m['url'] ?? null) : null;
            if (! in_array($kind, ['image', 'video'], true)) {
                throw ApiException::invalidRequest('invalid_media_type', "media.{$i}.type must be image or video.", "media.{$i}.type");
            }
            if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! str_starts_with(strtolower($url), 'https://')) {
                throw ApiException::invalidRequest('invalid_media_url', "media.{$i}.url must be a public https URL.", "media.{$i}.url");
            }
            $items[] = ['type' => $kind, 'url' => $url, 'container_id' => null];
        }

        $count = count($items);
        $kinds = array_unique(array_column($items, 'type'));

        match ($type) {
            Publication::TYPE_IMAGE => ($count !== 1 || $kinds !== ['image'])
                && throw ApiException::invalidRequest('invalid_media', 'An image post takes exactly one image.', 'media'),
            Publication::TYPE_REEL => ($count !== 1 || $kinds !== ['video'])
                && throw ApiException::invalidRequest('invalid_media', 'A reel takes exactly one video.', 'media'),
            Publication::TYPE_STORY => $count !== 1
                && throw ApiException::invalidRequest('invalid_media', 'A story takes exactly one image or video.', 'media'),
            Publication::TYPE_CAROUSEL => ($count < self::CAROUSEL_MIN || $count > self::CAROUSEL_MAX)
                && throw ApiException::invalidRequest('invalid_media', 'A carousel takes from ' . self::CAROUSEL_MIN . ' to ' . self::CAROUSEL_MAX . ' images or videos.', 'media'),
        };

        return $items;
    }
}
