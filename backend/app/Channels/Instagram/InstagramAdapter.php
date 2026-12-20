<?php

namespace App\Channels\Instagram;

use App\Channels\Contracts\ChannelAdapter;
use App\Channels\DTO\InboundParseResult;
use App\Channels\DTO\NormalizedMessage;
use App\Channels\DTO\SendResult;
use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Channels\Support\MetaGraphClient;
use App\Channels\Support\MetaSignatureVerifier;
use App\Models\Channel;
use App\Models\Message;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

class InstagramAdapter implements ChannelAdapter
{
    public function __construct(
        protected InstagramInboundParser $parser,
        protected InstagramOutboundBuilder $builder,
        protected MetaGraphClient $graph,
        protected MetaSignatureVerifier $signatureVerifier,
    ) {}

    public static function type(): ChannelType
    {
        return ChannelType::Instagram;
    }

    public function verifySignature(string $rawBody, ?string $signatureHeader): bool
    {
        if ($this->signatureVerifier->verify(
            signatureHeader: $signatureHeader,
            rawBody: $rawBody,
            appSecret: (string) config('sinapsa.meta.app_secret', ''),
        )) {
            return true;
        }

        // Cuentas conectadas con inicio de sesión de Instagram: Meta firma con la clave
        // de la app de Instagram, no con la de la app Meta.
        $igSecret = (string) config('sinapsa.instagram_login.app_secret', '');

        return $igSecret !== '' && $this->signatureVerifier->verify(
            signatureHeader: $signatureHeader,
            rawBody: $rawBody,
            appSecret: $igSecret,
        );
    }

    public function extractChannelExternalId(array $payload): ?string
    {
        // Instagram envía entry[].id = ig_user_id
        $first = $payload['entry'][0]['id'] ?? null;

        return $first ? (string) $first : null;
    }

    public function parseInbound(array $payload): InboundParseResult
    {
        return $this->parser->parse($payload);
    }

    public function send(Channel $channel, NormalizedMessage $message): SendResult
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return new SendResult(
                success: false,
                error_code: 'channel_no_token',
                error_message: 'Channel sin access_token configurado.',
            );
        }

        $body = $this->builder->build($message);
        $response = $this->graphFor($channel)->withAccessToken($token)
            ->post("/{$channel->external_id}/messages", $body);

        Log::info('meta.graph.send.instagram', [
            'channel_id' => $channel->id,
            'status' => $response->status(),
            'request_payload' => $body,
            'response_body' => $response->json(),
        ]);

        if ($response->successful()) {
            $mid = data_get($response->json(), 'message_id');

            return new SendResult(
                success: true,
                external_id: $mid,
                raw_response: $response->json(),
            );
        }

        return $this->failure($response);
    }

    // ─── Comentarios ────────────────────────────────────────────────────

    /** Respuesta pública. Devuelve el id del comentario nuevo en external_id. */
    public function replyToComment(Channel $channel, string $commentId, string $text): SendResult
    {
        return $this->commentCall($channel, 'reply', fn ($http) => $http->asForm()
            ->post("/{$commentId}/replies", ['message' => $text]), 'id');
    }

    /** Mensaje directo a quien comentó. Instagram deja uno por comentario, dentro de 7 días. */
    public function privateReplyToComment(Channel $channel, string $commentId, string $text): SendResult
    {
        return $this->commentCall($channel, 'private_reply', fn ($http) => $http
            ->post("/{$channel->external_id}/messages", [
                'recipient' => ['comment_id' => $commentId],
                'message' => ['text' => $text],
            ]), 'message_id');
    }

    public function setCommentHidden(Channel $channel, string $commentId, bool $hidden): SendResult
    {
        return $this->commentCall($channel, $hidden ? 'hide' : 'unhide', fn ($http) => $http->asForm()
            ->post("/{$commentId}", ['hide' => $hidden ? 'true' : 'false']));
    }

    public function deleteComment(Channel $channel, string $commentId): SendResult
    {
        return $this->commentCall($channel, 'delete', fn ($http) => $http->delete("/{$commentId}"));
    }

    protected function commentCall(Channel $channel, string $action, callable $call, ?string $idKey = null): SendResult
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return new SendResult(success: false, error_code: 'channel_no_token', error_message: 'Channel sin access_token configurado.');
        }

        $response = $call($this->graphFor($channel)->withAccessToken($token));

        Log::info('meta.graph.comment.instagram', [
            'channel_id' => $channel->id,
            'action' => $action,
            'status' => $response->status(),
            'response_body' => $response->json(),
        ]);

        if ($response->successful()) {
            return new SendResult(
                success: true,
                external_id: $idKey ? data_get($response->json(), $idKey) : null,
                raw_response: $response->json(),
            );
        }

        return $this->failure($response);
    }

    /**
     * Texto, autor y enlace de una mención. Meta solo manda los ids y no siempre deja leer
     * publicaciones ajenas: lo que no se pueda leer queda en null. Nunca lanza.
     *
     * @return array{author_username: ?string, text: ?string, permalink: ?string, media_url: ?string}
     */
    public function mentionDetails(Channel $channel, string $mediaId, ?string $commentId): array
    {
        $out = ['author_username' => null, 'text' => null, 'permalink' => null, 'media_url' => null];
        $token = $channel->getAccessToken();
        if (! $token) {
            return $out;
        }
        $http = $this->graphFor($channel)->withAccessToken($token);

        try {
            if ($commentId) {
                $c = $http->get("/{$commentId}", ['fields' => 'text,username']);
                if ($c->successful()) {
                    $out['text'] = data_get($c->json(), 'text');
                    $out['author_username'] = data_get($c->json(), 'username');
                }
            }
            $m = $http->get("/{$mediaId}", ['fields' => 'caption,username,permalink,media_url,thumbnail_url']);
            if ($m->successful()) {
                $out['permalink'] = data_get($m->json(), 'permalink');
                $out['media_url'] = data_get($m->json(), 'thumbnail_url') ?? data_get($m->json(), 'media_url');
                if (! $commentId) {
                    $out['text'] = data_get($m->json(), 'caption');
                    $out['author_username'] = data_get($m->json(), 'username');
                }
            }
            if (! $m->successful() || ($commentId && $out['text'] === null)) {
                Log::info('meta.instagram.mention_details_partial', ['channel_id' => $channel->id, 'media_id' => $mediaId, 'comment_id' => $commentId, 'media_status' => $m->status()]);
            }
        } catch (\Throwable $e) {
            Log::warning('meta.instagram.mention_details_failed', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
        }

        return $out;
    }

    public const MEDIA_FIELDS = 'id,caption,media_type,media_product_type,media_url,thumbnail_url,permalink,timestamp,comments_count,like_count';

    /**
     * Publicaciones y reels de la cuenta, de la más nueva a la más vieja.
     *
     * @return array{ok: bool, data: array<int, array>, next_cursor: ?string, error_code: ?string, error_message: ?string}
     */
    public function listMedia(Channel $channel, int $limit = 24, ?string $after = null): array
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return ['ok' => false, 'data' => [], 'next_cursor' => null, 'error_code' => 'channel_no_token', 'error_message' => 'Channel sin access_token configurado.'];
        }

        $response = $this->graphFor($channel)->withAccessToken($token)
            ->get("/{$channel->external_id}/media", array_filter([
                'fields' => self::MEDIA_FIELDS,
                'limit' => $limit,
                'after' => $after,
            ]));

        if (! $response->successful()) {
            $f = $this->failure($response);

            return ['ok' => false, 'data' => [], 'next_cursor' => null, 'error_code' => $f->error_code, 'error_message' => $f->error_message];
        }

        $json = $response->json();
        $data = collect((array) data_get($json, 'data', []))->map(fn (array $m) => [
            'id' => (string) $m['id'],
            'object' => 'media',
            // IMAGE, VIDEO o CAROUSEL_ALBUM
            'type' => $m['media_type'] ?? null,
            // FEED, REELS, STORY o AD: el mismo valor que llega en comment.media.type
            'product_type' => $m['media_product_type'] ?? null,
            'caption' => $m['caption'] ?? null,
            'media_url' => $m['media_url'] ?? null,
            'thumbnail_url' => $m['thumbnail_url'] ?? null,
            'permalink' => $m['permalink'] ?? null,
            'comments_count' => $m['comments_count'] ?? null,
            'like_count' => $m['like_count'] ?? null,
            'published_at' => $m['timestamp'] ?? null,
        ])->values()->all();

        return [
            'ok' => true,
            'data' => $data,
            // Solo hay más si Meta manda "next"
            'next_cursor' => data_get($json, 'paging.next') ? data_get($json, 'paging.cursors.after') : null,
            'error_code' => null,
            'error_message' => null,
        ];
    }

    /** Métricas de la cuenta que se piden como total del período (metric_type=total_value). */
    public const ACCOUNT_METRICS = [
        'reach', 'views', 'accounts_engaged', 'total_interactions',
        'likes', 'comments', 'shares', 'saves', 'replies',
        'follows_and_unfollows', 'profile_links_taps', 'website_clicks', 'profile_views',
    ];

    /** Métricas por publicación según su tipo (Instagram rechaza las que no aplican). */
    public const MEDIA_METRICS = [
        'FEED' => ['reach', 'views', 'likes', 'comments', 'shares', 'saved', 'total_interactions', 'profile_visits', 'follows'],
        'REELS' => ['reach', 'views', 'likes', 'comments', 'shares', 'saved', 'total_interactions', 'ig_reels_avg_watch_time', 'ig_reels_video_view_total_time'],
        'STORY' => ['reach', 'views', 'replies', 'shares', 'total_interactions', 'follows', 'profile_visits', 'navigation'],
    ];

    /**
     * Métricas de la cuenta entre dos fechas (Instagram permite hasta 30 días).
     *
     * @return array{ok: bool, profile?: array, metrics?: array<string, int|null>, followers?: ?array, unavailable?: array, error_code?: ?string, error_message?: ?string}
     */
    public function accountInsights(Channel $channel, \DateTimeInterface $since, \DateTimeInterface $until): array
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return ['ok' => false, 'error_code' => 'channel_no_token', 'error_message' => 'Channel sin access_token configurado.'];
        }
        $graph = $this->graphFor($channel);
        $id = $channel->external_id;

        $profile = $graph->withAccessToken($token)->get("/{$id}", ['fields' => 'followers_count,follows_count,media_count']);
        if (! $profile->successful()) {
            $f = $this->failure($profile);

            return ['ok' => false, 'error_code' => $f->error_code, 'error_message' => $f->error_message];
        }

        $range = ['period' => 'day', 'since' => $since->getTimestamp(), 'until' => $until->getTimestamp()];
        $totals = $this->insightsCall($channel, $token, "/{$id}/insights", self::ACCOUNT_METRICS, $range + ['metric_type' => 'total_value']);
        if (! $totals['ok']) {
            return $totals;
        }

        // Seguidores por día: Instagram solo lo da con 100+ seguidores y para los últimos 30 días
        $followers = null;
        $unavailable = $totals['unavailable'];
        $series = $graph->withAccessToken($token)->get("/{$id}/insights", $range + ['metric' => 'follower_count']);
        if ($series->successful()) {
            $followers = collect((array) data_get($series->json(), 'data.0.values', []))
                ->map(fn ($v) => ['date' => substr((string) ($v['end_time'] ?? ''), 0, 10), 'value' => $v['value'] ?? null])
                ->values()->all();
        } else {
            $unavailable[] = 'follower_count';
        }

        return [
            'ok' => true,
            'profile' => [
                'followers_count' => data_get($profile->json(), 'followers_count'),
                'follows_count' => data_get($profile->json(), 'follows_count'),
                'media_count' => data_get($profile->json(), 'media_count'),
            ],
            'metrics' => $totals['values'],
            'followers' => $followers,
            'unavailable' => array_values(array_unique($unavailable)),
        ];
    }

    /**
     * Métricas de una publicación de la cuenta.
     *
     * @return array{ok: bool, media?: array, metrics?: array<string, mixed>, unavailable?: array, error_code?: ?string, error_message?: ?string}
     */
    public function mediaInsights(Channel $channel, string $mediaId): array
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return ['ok' => false, 'error_code' => 'channel_no_token', 'error_message' => 'Channel sin access_token configurado.'];
        }

        $media = $this->graphFor($channel)->withAccessToken($token)
            ->get("/{$mediaId}", ['fields' => 'id,media_type,media_product_type,owner']);
        $ownerId = data_get($media->json(), 'owner.id');
        if (! $media->successful() || ($ownerId && (string) $ownerId !== (string) $channel->external_id)) {
            return ['ok' => false, 'error_code' => 'media_not_found', 'error_message' => 'Esa publicación no es de esta cuenta o ya no existe.'];
        }

        $type = (string) data_get($media->json(), 'media_product_type', 'FEED');
        $result = $this->insightsCall($channel, $token, "/{$mediaId}/insights", self::MEDIA_METRICS[$type] ?? self::MEDIA_METRICS['FEED']);
        if (! $result['ok']) {
            return $result;
        }

        return [
            'ok' => true,
            'media' => ['id' => $mediaId, 'type' => data_get($media->json(), 'media_type'), 'product_type' => $type],
            'metrics' => $result['values'],
            'unavailable' => $result['unavailable'],
        ];
    }

    /**
     * Pide varias métricas juntas. Si Instagram rechaza alguna por no aplicar (código 100),
     * las vuelve a pedir de a una y devuelve las que no pudo en `unavailable`.
     */
    protected function insightsCall(Channel $channel, string $token, string $path, array $metrics, array $params = []): array
    {
        $graph = $this->graphFor($channel);
        $read = function ($response): array {
            $out = [];
            foreach ((array) data_get($response->json(), 'data', []) as $row) {
                $out[$row['name']] = data_get($row, 'total_value.value', data_get($row, 'values.0.value'));
            }

            return $out;
        };

        $response = $graph->withAccessToken($token)->get($path, $params + ['metric' => implode(',', $metrics)]);
        if ($response->successful()) {
            $values = $read($response);

            return ['ok' => true, 'values' => $values, 'unavailable' => array_values(array_diff($metrics, array_keys($values)))];
        }
        if ((string) data_get($response->json(), 'error.code') !== '100') {
            $f = $this->failure($response);

            return ['ok' => false, 'error_code' => $f->error_code, 'error_message' => $f->error_message];
        }

        $values = [];
        $unavailable = [];
        foreach ($metrics as $metric) {
            $one = $graph->withAccessToken($token)->get($path, $params + ['metric' => $metric]);
            if ($one->successful()) {
                $values += $read($one);
            } elseif ((string) data_get($one->json(), 'error.code') === '100') {
                $unavailable[] = $metric;
            } else {
                $f = $this->failure($one);

                return ['ok' => false, 'error_code' => $f->error_code, 'error_message' => $f->error_message];
            }
        }

        return ['ok' => true, 'values' => $values, 'unavailable' => $unavailable];
    }

    // ─── Publicar ───────────────────────────────────────────────────────

    /**
     * Crea un contenedor de publicación. `$params` ya trae image_url o video_url, media_type,
     * caption, children, is_carousel_item o share_to_feed según el tipo. Devuelve su id.
     */
    public function createMediaContainer(Channel $channel, array $params): SendResult
    {
        return $this->publishCall($channel, 'create_container', fn ($http) => $http->asForm()
            ->post("/{$channel->external_id}/media", $params), 'id');
    }

    /**
     * Estado de un contenedor: FINISHED (listo), IN_PROGRESS (procesando el video),
     * ERROR o EXPIRED (no se puede publicar). `ok=false` si Instagram no respondió.
     *
     * @return array{ok: bool, status: ?string, detail: ?string, error_code: ?string, error_message: ?string}
     */
    public function mediaContainerStatus(Channel $channel, string $containerId): array
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return ['ok' => false, 'status' => null, 'detail' => null, 'error_code' => 'channel_no_token', 'error_message' => 'Channel sin access_token configurado.'];
        }

        $response = $this->graphFor($channel)->withAccessToken($token)
            ->get("/{$containerId}", ['fields' => 'status_code,status']);
        if (! $response->successful()) {
            $f = $this->failure($response);

            return ['ok' => false, 'status' => null, 'detail' => null, 'error_code' => $f->error_code, 'error_message' => $f->error_message];
        }

        return [
            'ok' => true,
            'status' => data_get($response->json(), 'status_code'),
            'detail' => data_get($response->json(), 'status'),
            'error_code' => null,
            'error_message' => null,
        ];
    }

    /** Publica un contenedor listo. Devuelve el id de la publicación en external_id. */
    public function publishMediaContainer(Channel $channel, string $containerId): SendResult
    {
        return $this->publishCall($channel, 'publish', fn ($http) => $http->asForm()
            ->post("/{$channel->external_id}/media_publish", ['creation_id' => $containerId]), 'id');
    }

    /** Enlace de una publicación recién hecha. Null si Instagram no lo devuelve; nunca lanza. */
    public function mediaPermalink(Channel $channel, string $mediaId): ?string
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return null;
        }
        try {
            $r = $this->graphFor($channel)->withAccessToken($token)->get("/{$mediaId}", ['fields' => 'permalink']);

            return $r->successful() ? data_get($r->json(), 'permalink') : null;
        } catch (\Throwable $e) {
            Log::warning('meta.instagram.permalink_failed', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    protected function publishCall(Channel $channel, string $action, callable $call, string $idKey): SendResult
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return new SendResult(success: false, error_code: 'channel_no_token', error_message: 'Channel sin access_token configurado.');
        }

        $response = $call($this->graphFor($channel)->withAccessToken($token));

        Log::info('meta.graph.publish.instagram', [
            'channel_id' => $channel->id,
            'action' => $action,
            'status' => $response->status(),
            'response_body' => $response->json(),
        ]);

        if ($response->successful() && data_get($response->json(), $idKey)) {
            return new SendResult(success: true, external_id: (string) data_get($response->json(), $idKey), raw_response: $response->json());
        }

        return $this->failure($response);
    }

    /**
     * Nombre y foto de quien escribe por DM (Instagram no los manda en el webhook).
     *
     * @return array{name: ?string, avatar_url: ?string}
     */
    public function contactProfile(Channel $channel, string $senderId): array
    {
        $out = ['name' => null, 'avatar_url' => null];
        $token = $channel->getAccessToken();
        if (! $token || $senderId === '') {
            return $out;
        }

        try {
            $r = $this->graphFor($channel)->withAccessToken($token)->get("/{$senderId}", ['fields' => 'name,username,profile_pic']);
            if ($r->successful()) {
                $out['name'] = data_get($r->json(), 'name') ?: data_get($r->json(), 'username');
                $out['avatar_url'] = data_get($r->json(), 'profile_pic');
            } else {
                Log::info('meta.instagram.contact_profile_failed', ['channel_id' => $channel->id, 'status' => $r->status(), 'error' => data_get($r->json(), 'error.message')]);
            }
        } catch (\Throwable $e) {
            Log::warning('meta.instagram.contact_profile_failed', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
        }

        return $out;
    }

    /** Inicio de sesión de Instagram → graph.instagram.com; con Facebook → graph.facebook.com */
    protected function graphFor(Channel $channel): MetaGraphClient
    {
        return InstagramBusinessLoginService::usesInstagramLogin($channel)
            ? app(InstagramBusinessLoginService::class)->graph()
            : $this->graph;
    }

    protected function failure(Response $response): SendResult
    {
        $err = $response->json();
        $errCode = (string) data_get($err, 'error.code', $response->status());
        $errSubcode = data_get($err, 'error.error_subcode');
        if ($errSubcode) {
            $errCode .= '/'.$errSubcode;
        }

        return new SendResult(
            success: false,
            error_code: $errCode,
            error_message: (string) data_get($err, 'error.message', 'Unknown Instagram error'),
            raw_response: $err,
        );
    }

    public function sendTyping(Channel $channel, Message $inbound): SendResult
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return new SendResult(success: false, error_code: 'channel_no_token', error_message: 'El canal no tiene access_token configurado.');
        }

        $response = $this->graphFor($channel)->withAccessToken($token)->post("/{$channel->external_id}/messages", [
            'recipient' => ['id' => $inbound->conversation->external_thread_id],
            'sender_action' => 'typing_on',
        ]);

        return $response->successful()
            ? new SendResult(success: true, raw_response: $response->json())
            : new SendResult(
                success: false,
                error_code: (string) data_get($response->json(), 'error.code', $response->status()),
                error_message: (string) data_get($response->json(), 'error.message', 'Error de Meta'),
                raw_response: $response->json(),
            );
    }
}
