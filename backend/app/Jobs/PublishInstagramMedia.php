<?php

namespace App\Jobs;

use App\Channels\ChannelAdapterRegistry;
use App\Channels\DTO\SendResult;
use App\Channels\Instagram\InstagramAdapter;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Models\Channel;
use App\Models\Publication;
use App\Webhooks\OutboundEventDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publica en Instagram una Publication, en pasos que se pueden retomar:
 *
 *  1. Crea los contenedores (uno por foto o video del carrusel y el del carrusel, o uno solo).
 *     Cada id se guarda apenas se crea: si el job se corta, no se vuelve a crear.
 *  2. Espera a que Instagram procese el video (status_code FINISHED), revisando cada 15 s,
 *     hasta 20 minutos.
 *  3. media_publish. Un contenedor solo se puede publicar una vez: reintentar no duplica.
 *
 * Éxito → media.published. Fallo → media.publish_failed con error.code y error.message.
 * Errores pasajeros (límite de uso, 5xx, sin conexión) se reintentan 4 veces (10 s, 30 s, 2 min, 10 min).
 */
class PublishInstagramMedia implements ShouldQueue
{
    use Queueable;

    public const POLL_SECONDS = 15;
    public const PROCESSING_TIMEOUT_MINUTES = 20;
    public const BACKOFF = [10, 30, 120, 600];

    /** Sin tope de intentos: los corta retryUntil(). Los release() de la espera no cuentan como fallo. */
    public int $tries = 0;
    public int $maxExceptions = 3;

    public function __construct(public int $publicationId) {}

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(45);
    }

    public function handle(ChannelAdapterRegistry $adapters): void
    {
        $pub = Publication::withoutGlobalScopes()->with('channel')->find($this->publicationId);
        if (! $pub || $pub->isFinished()) {
            return;
        }

        $channel = $pub->channel;
        if (! $channel || ! $channel->isConnected()) {
            $this->fail($pub, 'channel_not_connected', 'El canal no está conectado.');

            return;
        }
        if (! InstagramBusinessLoginService::channelHasPublish($channel)) {
            $this->fail($pub, 'publish_not_enabled', 'La cuenta no dio permiso para publicar.');

            return;
        }

        if ($pub->status === Publication::STATUS_QUEUED) {
            $pub->forceFill(['status' => Publication::STATUS_PROCESSING, 'processing_started_at' => now()])->save();
        }

        /** @var InstagramAdapter $adapter */
        $adapter = $adapters->for($channel->type);

        try {
            $this->run($pub, $channel, $adapter);
        } catch (ConnectionException $e) {
            $this->transient($pub, 'connection_error', $e->getMessage());
        }
    }

    protected function run(Publication $pub, Channel $channel, InstagramAdapter $adapter): void
    {
        // 1. Contenedores
        if ($pub->type === Publication::TYPE_CAROUSEL) {
            $items = $pub->items;
            foreach ($items as $i => $item) {
                if (! empty($item['container_id'])) {
                    continue;
                }
                $r = $adapter->createMediaContainer($channel, $this->carouselItemParams($item));
                if (! $r->success) {
                    $this->error($pub, $r);

                    return;
                }
                $items[$i]['container_id'] = $r->external_id;
                $pub->forceFill(['items' => $items])->save();
            }
            foreach ($items as $item) {
                if (! $this->ready($pub, $channel, $adapter, (string) $item['container_id'])) {
                    return;
                }
            }
        }

        if (! $pub->container_id) {
            $r = $adapter->createMediaContainer($channel, $this->containerParams($pub));
            if (! $r->success) {
                $this->error($pub, $r);

                return;
            }
            $pub->forceFill(['container_id' => $r->external_id])->save();
        }

        // 2. Esperar a que esté listo
        if (! $this->ready($pub, $channel, $adapter, (string) $pub->container_id)) {
            return;
        }

        // 3. Publicar
        $r = $adapter->publishMediaContainer($channel, (string) $pub->container_id);
        if (! $r->success) {
            // "Media ID is not available": todavía procesando aunque el estado dijera FINISHED
            if (str_starts_with((string) $r->error_code, '9007')) {
                $this->wait($pub);

                return;
            }
            $this->error($pub, $r);

            return;
        }

        $pub->forceFill([
            'status' => Publication::STATUS_PUBLISHED,
            'media_id' => $r->external_id,
            'permalink' => $adapter->mediaPermalink($channel, (string) $r->external_id),
            'published_at' => now(),
            'error_code' => null,
            'error_message' => null,
        ])->save();

        app(OutboundEventDispatcher::class)->publicationEvent('media.published', $pub);
    }

    /** ¿El contenedor está listo? Si no, deja el job esperando o marca el fallo. */
    protected function ready(Publication $pub, Channel $channel, InstagramAdapter $adapter, string $containerId): bool
    {
        $s = $adapter->mediaContainerStatus($channel, $containerId);
        if (! $s['ok']) {
            $this->error($pub, new SendResult(success: false, error_code: $s['error_code'], error_message: $s['error_message']));

            return false;
        }

        return match ($s['status']) {
            'FINISHED', 'PUBLISHED' => true,
            'ERROR' => $this->fail($pub, 'media_processing_failed', 'Instagram no pudo procesar el archivo: ' . ($s['detail'] ?? 'sin detalle')),
            'EXPIRED' => $this->fail($pub, 'container_expired', 'Pasaron más de 24 horas sin publicar; crea la publicación de nuevo.'),
            default => $this->wait($pub),
        };
    }

    /** IN_PROGRESS: volver a mirar en 15 s, hasta el tope de 20 minutos. */
    protected function wait(Publication $pub): bool
    {
        if ($pub->processing_started_at && $pub->processing_started_at->lt(now()->subMinutes(self::PROCESSING_TIMEOUT_MINUTES))) {
            return $this->fail($pub, 'media_processing_timeout', 'Instagram tardó más de ' . self::PROCESSING_TIMEOUT_MINUTES . ' minutos en procesar el video.');
        }
        $this->release(self::POLL_SECONDS);

        return false;
    }

    protected function error(Publication $pub, SendResult $r): void
    {
        Log::warning('publication.failed_step', [
            'publication_id' => $pub->id,
            'error_code' => $r->error_code,
            'error_message' => $r->error_message,
        ]);

        $code = (string) $r->error_code;
        if ($this->isPermanentError($code)) {
            $this->fail($pub, $this->publicCode($code), $r->error_message);

            return;
        }
        $this->transient($pub, $code, $r->error_message);
    }

    protected function transient(Publication $pub, string $code, ?string $message): void
    {
        $n = (int) $pub->error_retries;
        if ($n >= count(self::BACKOFF)) {
            $this->fail($pub, $code !== '' ? $code : 'send_failed', $message);

            return;
        }
        $pub->forceFill(['error_retries' => $n + 1, 'error_code' => $code, 'error_message' => $message])->save();
        $this->release(self::BACKOFF[$n]);
    }

    /** Se agotó el tiempo o hubo una excepción inesperada. */
    public function failed(?Throwable $e): void
    {
        $pub = Publication::withoutGlobalScopes()->find($this->publicationId);
        if ($pub && ! $pub->isFinished()) {
            $this->fail($pub, 'send_failed', $e?->getMessage() ?? 'Instagram no respondió.');
        }
    }

    protected function fail(Publication $pub, string $code, ?string $message): bool
    {
        $pub->forceFill([
            'status' => Publication::STATUS_FAILED,
            'error_code' => $code,
            'error_message' => $message,
        ])->save();

        app(OutboundEventDispatcher::class)->publicationEvent('media.publish_failed', $pub);

        return false;
    }

    protected function containerParams(Publication $pub): array
    {
        $item = $pub->items[0] ?? [];
        $isVideo = ($item['type'] ?? null) === 'video';

        return array_filter(match ($pub->type) {
            Publication::TYPE_IMAGE => ['image_url' => $item['url'], 'caption' => $pub->caption],
            Publication::TYPE_REEL => [
                'media_type' => 'REELS',
                'video_url' => $item['url'],
                'caption' => $pub->caption,
                'share_to_feed' => $pub->share_to_feed ? 'true' : 'false',
            ],
            Publication::TYPE_STORY => ['media_type' => 'STORIES', $isVideo ? 'video_url' : 'image_url' => $item['url']],
            Publication::TYPE_CAROUSEL => [
                'media_type' => 'CAROUSEL',
                'children' => collect($pub->items)->pluck('container_id')->implode(','),
                'caption' => $pub->caption,
            ],
        }, fn ($v) => $v !== null && $v !== '');
    }

    protected function carouselItemParams(array $item): array
    {
        return $item['type'] === 'video'
            ? ['media_type' => 'VIDEO', 'video_url' => $item['url'], 'is_carousel_item' => 'true']
            : ['image_url' => $item['url'], 'is_carousel_item' => 'true'];
    }

    /**
     * Reintentar no sirve: parámetro o archivo inválido (100), sin permiso (10, 200), token
     * inválido (190), tope de 100 publicaciones por día (9) o un 4xx sin código de Meta.
     * Los límites de uso (4, 17, 32, 613), los errores de servidor (1, 2, -2) y los 5xx sí.
     */
    protected function isPermanentError(string $code): bool
    {
        $base = explode('/', $code)[0];

        return in_array($base, ['channel_no_token', '100', '9', '10', '190', '200'], true)
            || (preg_match('/^4\d\d$/', $base) === 1 && $base !== '429');
    }

    /** Códigos con nombre para los casos que el integrador tiene que resolver. */
    protected function publicCode(string $code): string
    {
        $base = explode('/', $code)[0];

        return match (true) {
            $base === '9' => 'publish_limit_reached',
            in_array($base, ['10', '200'], true) => 'publish_not_enabled',
            $base === '100' && str_contains($code, '/2207') => 'media_invalid',
            default => $code,
        };
    }
}
