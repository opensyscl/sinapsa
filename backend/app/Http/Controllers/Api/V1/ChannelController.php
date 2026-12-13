<?php

namespace App\Http\Controllers\Api\V1;

use App\Channels\ChannelAdapterRegistry;
use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Channels\WhatsAppCloud\Services\MetaEmbeddedSignupService;
use App\Channels\WhatsAppCloud\Services\WhatsAppTemplateSyncService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ChannelResource;
use App\Http\Resources\WaTemplateResource;
use App\Jobs\SyncWaTemplatesJob;
use App\Models\Channel;
use App\Models\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class ChannelController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Con API key el WorkspaceScope no aplica (otro guard): filtramos explícito
        $channels = Channel::withoutGlobalScopes()
            ->where('workspace_id', $request->user()->workspace_id)
            ->withCount('templates')
            ->when($request->query('end_user_id'), fn ($q, $id) => $q->where('end_user_id', $id))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => ChannelResource::collection($channels),
        ]);
    }

    /**
     * GET /channels/{id}/media — publicaciones y reels de una cuenta de Instagram.
     * Se piden a Instagram al momento (lectura, sin efectos) y se guardan 60 s.
     */
    public function media(Request $request, Channel $channel, ChannelAdapterRegistry $adapters): JsonResponse
    {
        if ($channel->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Channel not found in this workspace.');
        }
        if ($channel->type !== ChannelType::Instagram->value) {
            throw ApiException::invalidRequest('channel_type_not_supported', 'Only Instagram channels have posts.');
        }
        if (! $channel->isConnected()) {
            throw ApiException::invalidRequest('channel_not_connected', 'The channel is not connected. Ask the user to reconnect it.');
        }

        $limit = max(1, min((int) $request->integer('limit', 24), 50));
        $after = $request->string('cursor')->toString() ?: null;

        $result = Cache::remember(
            "channel:{$channel->id}:media:{$limit}:" . md5((string) $after),
            60,
            fn () => $adapters->for($channel->type)->listMedia($channel, $limit, $after),
        );
        if (! $result['ok']) {
            Cache::forget("channel:{$channel->id}:media:{$limit}:" . md5((string) $after));

            throw new ApiException(ApiException::TYPE_API, 'instagram_error', 'Instagram did not return the posts: ' . ($result['error_message'] ?? $result['error_code']), status: 502);
        }

        return response()->json([
            'data' => $result['data'],
            'meta' => ['next_cursor' => $result['next_cursor']],
        ]);
    }

    /**
     * GET /channels/{id}/insights?since=YYYY-MM-DD&until=YYYY-MM-DD — métricas de la cuenta.
     * Por defecto los últimos 7 días; Instagram permite hasta 30 días por consulta. Se guardan 5 min.
     */
    public function insights(Request $request, Channel $channel, ChannelAdapterRegistry $adapters): JsonResponse
    {
        $this->assertInsights($request, $channel);

        $tz = 'UTC';
        try {
            $until = $request->filled('until') ? Carbon::createFromFormat('!Y-m-d', $request->string('until'), $tz) : Carbon::today($tz);
            $since = $request->filled('since') ? Carbon::createFromFormat('!Y-m-d', $request->string('since'), $tz) : $until->copy()->subDays(6);
        } catch (\Throwable) {
            throw ApiException::invalidRequest('invalid_range', 'since and until must be dates like 2026-12-01.', 'since');
        }
        if (! $since || ! $until || $since->gt($until)) {
            throw ApiException::invalidRequest('invalid_range', 'since must be before until.', 'since');
        }
        if ($until->gt(Carbon::today($tz))) {
            throw ApiException::invalidRequest('invalid_range', 'until cannot be in the future.', 'until');
        }
        if ($since->diffInDays($until) > 29) {
            throw ApiException::invalidRequest('invalid_range', 'Instagram allows at most 30 days per request.', 'since');
        }
        if ($since->lt(Carbon::today($tz)->subYears(2))) {
            throw ApiException::invalidRequest('invalid_range', 'Instagram keeps metrics for the last 2 years only.', 'since');
        }

        $key = "channel:{$channel->id}:insights:{$since->toDateString()}:{$until->toDateString()}";
        $result = Cache::get($key) ?? $adapters->for($channel->type)->accountInsights($channel, $since, $until->copy()->endOfDay());
        $this->throwInsightsError($result);
        Cache::put($key, $result, 300);

        return response()->json([
            'object' => 'insights',
            'channel_id' => $channel->id,
            'since' => $since->toDateString(),
            'until' => $until->toDateString(),
            'profile' => $result['profile'],
            'metrics' => $result['metrics'],
            'followers' => $result['followers'],
            'unavailable' => $result['unavailable'],
        ]);
    }

    /** GET /channels/{id}/media/{media_id}/insights — métricas de una publicación. Se guardan 5 min. */
    public function mediaInsights(Request $request, Channel $channel, string $media, ChannelAdapterRegistry $adapters): JsonResponse
    {
        $this->assertInsights($request, $channel);
        if (! preg_match('/^\d{1,40}$/', $media)) {
            throw new ApiException(ApiException::TYPE_INVALID_REQUEST, 'media_not_found', 'That post does not belong to this account or no longer exists.', status: 404);
        }

        $key = "channel:{$channel->id}:media-insights:{$media}";
        $result = Cache::get($key) ?? $adapters->for($channel->type)->mediaInsights($channel, $media);
        $this->throwInsightsError($result);
        Cache::put($key, $result, 300);

        return response()->json([
            'object' => 'media_insights',
            'channel_id' => $channel->id,
            'media' => $result['media'],
            'metrics' => $result['metrics'],
            'unavailable' => $result['unavailable'],
        ]);
    }

    protected function assertInsights(Request $request, Channel $channel): void
    {
        if ($channel->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Channel not found in this workspace.');
        }
        if ($channel->type !== ChannelType::Instagram->value) {
            throw ApiException::invalidRequest('channel_type_not_supported', 'Only Instagram channels have insights.');
        }
        if (! $channel->isConnected()) {
            throw ApiException::invalidRequest('channel_not_connected', 'The channel is not connected. Ask the user to reconnect it.');
        }
        if (! InstagramBusinessLoginService::channelHasInsights($channel)) {
            throw ApiException::permission('insights_not_enabled', 'This Instagram account did not grant insights permissions. Ask the user to reconnect it.');
        }
    }

    protected function throwInsightsError(array $result): void
    {
        if ($result['ok']) {
            return;
        }
        $code = (string) ($result['error_code'] ?? '');
        $base = explode('/', $code)[0];

        if ($code === 'media_not_found') {
            throw new ApiException(ApiException::TYPE_INVALID_REQUEST, 'media_not_found', 'That post does not belong to this account or no longer exists.', status: 404);
        }
        // Sin permiso en Instagram (lo quitó o nunca lo dio)
        if (in_array($base, ['10', '200'], true)) {
            throw ApiException::permission('insights_not_enabled', 'Instagram refused the insights permission. Ask the user to reconnect it.');
        }

        throw new ApiException(ApiException::TYPE_API, 'instagram_error', 'Instagram did not return the insights: ' . ($result['error_message'] ?? $code), status: 502);
    }

    public function show(Request $request, Channel $channel): JsonResponse
    {
        if ($channel->workspace_id !== $request->user()->workspace_id) {
            throw ApiException::permission('not_found', 'Channel not found in this workspace.');
        }

        $channel->loadCount(['templates', 'conversations']);

        return response()->json([
            'channel' => new ChannelResource($channel),
            'stats' => [
                'conversations' => $channel->conversations_count,
                'messages_inbound' => $channel->messages()->where('direction', Message::DIRECTION_INBOUND)->count(),
                'messages_outbound' => $channel->messages()->where('direction', Message::DIRECTION_OUTBOUND)->count(),
                'last_message_at' => $channel->conversations()->max('last_message_at'),
            ],
        ]);
    }

    /**
     * Embedded Signup real (frontend pasa `code` del popup Meta).
     * Requiere META_APP_ID y META_APP_SECRET configurados.
     */
    public function connectWhatsApp(Request $request, MetaEmbeddedSignupService $service): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
            'phone_number_id' => ['required', 'string'],
            'waba_id' => ['required', 'string'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        $channel = $service->connect(
            workspaceId: $request->user()->workspace_id,
            code: $data['code'],
            phoneNumberId: $data['phone_number_id'],
            wabaId: $data['waba_id'],
            displayName: $data['display_name'] ?? null,
        );

        // Sync inicial async — no bloquear la response
        SyncWaTemplatesJob::dispatch($channel->id)->onQueue(config('sinapsa.queues.inbound'));

        return response()->json([
            'channel' => new ChannelResource($channel),
        ], 201);
    }

    /**
     * Connect manual (DEV only) para integradores que ya tienen access_token,
     * o para probar antes de pasar Meta App Review.
     */
    public function connectWhatsAppManual(Request $request, MetaEmbeddedSignupService $service): JsonResponse
    {
        abort_unless(app()->environment(['local', 'staging']), 404);

        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:20'],
            'phone_number_id' => ['required', 'string'],
            'waba_id' => ['required', 'string'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'skip_meta_calls' => ['nullable', 'boolean'],
        ]);

        $channel = $service->connectManual(
            workspaceId: $request->user()->workspace_id,
            accessToken: $data['access_token'],
            phoneNumberId: $data['phone_number_id'],
            wabaId: $data['waba_id'],
            displayName: $data['display_name'] ?? null,
            skipMetaCalls: (bool) ($data['skip_meta_calls'] ?? false),
        );

        if (! ($data['skip_meta_calls'] ?? false)) {
            SyncWaTemplatesJob::dispatch($channel->id)->onQueue(config('sinapsa.queues.inbound'));
        }

        return response()->json([
            'channel' => new ChannelResource($channel),
        ], 201);
    }

    /**
     * Connect manual de Instagram DM (DEV only).
     * Recibe access_token + ig_user_id + page_id (algunos clientes lo trabajan
     * por separado, otros lo unifican). Para MVP guardamos ig_user_id como
     * external_id y page_id en config.
     */
    public function connectInstagramManual(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['local', 'staging']), 404);

        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:20'],
            'ig_user_id' => ['required', 'string'],
            'page_id' => ['nullable', 'string'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        $channel = Channel::withoutGlobalScopes()->updateOrCreate(
            [
                'workspace_id' => $request->user()->workspace_id,
                'type' => ChannelType::Instagram->value,
                'external_id' => $data['ig_user_id'],
            ],
            [
                'display_name' => $data['display_name'] ?? "Instagram {$data['ig_user_id']}",
                'meta_business_id' => $data['page_id'] ?? null,
                'status' => Channel::STATUS_CONNECTED,
                'token_expires_at' => now()->addDays(60),
                'webhook_subscribed_at' => now(),
                'last_health_check_at' => now(),
                'last_error_code' => null,
                'last_error_message' => null,
                'config' => [
                    'connected_via' => 'manual',
                    'connected_at' => now()->toIso8601String(),
                    'page_id' => $data['page_id'] ?? null,
                ],
            ],
        );
        $channel->setAccessToken($data['access_token']);
        $channel->save();

        return response()->json([
            'channel' => new ChannelResource($channel),
        ], 201);
    }

    /**
     * Connect manual de Facebook Messenger (DEV only).
     * Recibe page access_token + page_id. El external_id es el page_id.
     */
    public function connectMessengerManual(Request $request): JsonResponse
    {
        abort_unless(app()->environment(['local', 'staging']), 404);

        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:20'],
            'page_id' => ['required', 'string'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        $channel = Channel::withoutGlobalScopes()->updateOrCreate(
            [
                'workspace_id' => $request->user()->workspace_id,
                'type' => ChannelType::Messenger->value,
                'external_id' => $data['page_id'],
            ],
            [
                'display_name' => $data['display_name'] ?? "Messenger Page {$data['page_id']}",
                'meta_business_id' => $data['page_id'],
                'status' => Channel::STATUS_CONNECTED,
                'token_expires_at' => now()->addDays(60),
                'webhook_subscribed_at' => now(),
                'last_health_check_at' => now(),
                'last_error_code' => null,
                'last_error_message' => null,
                'config' => [
                    'connected_via' => 'manual',
                    'connected_at' => now()->toIso8601String(),
                ],
            ],
        );
        $channel->setAccessToken($data['access_token']);
        $channel->save();

        return response()->json([
            'channel' => new ChannelResource($channel),
        ], 201);
    }

    public function disconnect(Channel $channel): JsonResponse
    {
        $channel->forceFill([
            'status' => Channel::STATUS_DISCONNECTED,
            'access_token_encrypted' => null,
            'refresh_token_encrypted' => null,
            'token_expires_at' => null,
        ])->save();

        return response()->json(['ok' => true]);
    }

    public function templates(Channel $channel): JsonResponse
    {
        $templates = $channel->templates()->orderBy('name')->get();

        return response()->json([
            'data' => WaTemplateResource::collection($templates),
        ]);
    }

    public function syncTemplates(Channel $channel, WhatsAppTemplateSyncService $sync): JsonResponse
    {
        if (! $channel->isConnected()) {
            return response()->json([
                'error' => ['code' => 'channel_not_connected', 'message' => 'Channel no está conectado.'],
            ], 422);
        }

        $count = $sync->sync($channel);

        return response()->json([
            'synced' => $count,
        ]);
    }

    public function healthCheck(Channel $channel, MetaEmbeddedSignupService $service): JsonResponse
    {
        $ok = $service->healthCheck($channel);

        return response()->json([
            'ok' => $ok,
            'channel' => new ChannelResource($channel->fresh()),
        ]);
    }
}
