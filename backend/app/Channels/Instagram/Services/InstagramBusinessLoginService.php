<?php

namespace App\Channels\Instagram\Services;

use App\Channels\Enums\ChannelType;
use App\Channels\Support\MetaGraphClient;
use App\Models\Channel;
use App\Models\ConnectSession;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Conecta un perfil de Instagram con "Inicio de sesión de empresa de Instagram":
 * el cliente entra con su usuario de Instagram, sin página de Facebook.
 *
 *  1. authorizationUrl() → www.instagram.com/oauth/authorize (popup propio, como Google).
 *  2. El callback cambia el code por un token corto (api.instagram.com) y luego por uno
 *     de larga duración (60 días, se renueva con `instagram:refresh-tokens`).
 *  3. GET /me → user_id = id del perfil profesional (es el entry[].id de los webhooks).
 *  4. POST /me/subscribed_apps para que Meta mande DMs y comentarios a nuestro webhook.
 *  5. Un Channel con config.connected_via = instagram_login: el adapter le habla a
 *     graph.instagram.com en vez de graph.facebook.com.
 */
class InstagramBusinessLoginService
{
    public const CONNECTED_VIA = 'instagram_login';

    /** Campos de webhook a nivel de cuenta que usa la bandeja. `comments` se suma si están prendidos. */
    protected const WEBHOOK_FIELDS = 'messages,messaging_postbacks,messaging_seen,message_reactions';

    public static function commentsEnabled(): bool
    {
        return (bool) config('sinapsa.instagram_login.comments_enabled');
    }

    public static function insightsEnabled(): bool
    {
        return (bool) config('sinapsa.instagram_login.insights_enabled');
    }

    public static function publishEnabled(): bool
    {
        return (bool) config('sinapsa.instagram_login.publish_enabled');
    }

    /** Permisos que se piden al conectar. */
    public static function scopes(): array
    {
        $scopes = (array) config('sinapsa.instagram_login.scopes');
        if (self::commentsEnabled()) {
            $scopes[] = (string) config('sinapsa.instagram_login.comments_scope');
        }
        if (self::insightsEnabled()) {
            $scopes[] = (string) config('sinapsa.instagram_login.insights_scope');
        }
        if (self::publishEnabled()) {
            $scopes[] = (string) config('sinapsa.instagram_login.publish_scope');
        }

        return $scopes;
    }

    /** ¿Esta cuenta puede usar comentarios? Lo decide lo que el usuario aceptó al conectar. */
    public static function channelHasComments(Channel $channel): bool
    {
        return (bool) data_get($channel->config, 'comments_enabled', false);
    }

    /** ¿Esta cuenta puede leer métricas? Lo decide lo que el usuario aceptó al conectar. */
    public static function channelHasInsights(Channel $channel): bool
    {
        return (bool) data_get($channel->config, 'insights_enabled', false);
    }

    /** ¿Esta cuenta puede publicar? Lo decide lo que el usuario aceptó al conectar. */
    public static function channelHasPublish(Channel $channel): bool
    {
        return (bool) data_get($channel->config, 'publish_enabled', false);
    }

    public function isConfigured(): bool
    {
        return (string) config('sinapsa.instagram_login.app_id') !== ''
            && (string) config('sinapsa.instagram_login.app_secret') !== '';
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.instagram.com/oauth/authorize?' . http_build_query([
            'client_id' => config('sinapsa.instagram_login.app_id'),
            'redirect_uri' => config('sinapsa.instagram_login.redirect_uri'),
            'response_type' => 'code',
            'scope' => implode(',', self::scopes()),
            'state' => $state,
            'enable_fb_login' => 0,
            'force_reauth' => 'true',
        ]);
    }

    public function connect(ConnectSession $session, string $code): Channel
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('INSTAGRAM_APP_ID / INSTAGRAM_APP_SECRET no configurados.');
        }

        // Instagram a veces agrega "#_" al final del code en la redirección
        $code = preg_replace('/#_$/', '', $code);

        $short = Http::asForm()->timeout(10)->post('https://api.instagram.com/oauth/access_token', [
            'client_id' => config('sinapsa.instagram_login.app_id'),
            'client_secret' => config('sinapsa.instagram_login.app_secret'),
            'grant_type' => 'authorization_code',
            'redirect_uri' => config('sinapsa.instagram_login.redirect_uri'),
            'code' => $code,
        ]);
        $this->throwIfFailed($short, 'instagram_login.exchange_code');
        // Respuesta plana { access_token, user_id } o envuelta en data[0] según versión
        $shortToken = (string) (data_get($short->json(), 'access_token') ?? data_get($short->json(), 'data.0.access_token'));
        // Lo que el usuario aceptó de verdad (puede destildar permisos). Llega como lista o texto con comas.
        $granted = data_get($short->json(), 'permissions') ?? data_get($short->json(), 'data.0.permissions');
        $granted = is_string($granted) ? array_values(array_filter(array_map('trim', explode(',', $granted)))) : (is_array($granted) ? $granted : null);
        $commentsScope = (string) config('sinapsa.instagram_login.comments_scope');
        // Si Instagram no dice qué se aceptó, asumimos lo pedido
        $hasComments = self::commentsEnabled() && ($granted === null || in_array($commentsScope, $granted, true));
        $hasInsights = self::insightsEnabled()
            && ($granted === null || in_array((string) config('sinapsa.instagram_login.insights_scope'), $granted, true));
        $hasPublish = self::publishEnabled()
            && ($granted === null || in_array((string) config('sinapsa.instagram_login.publish_scope'), $granted, true));

        $long = Http::timeout(10)->get('https://graph.instagram.com/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => config('sinapsa.instagram_login.app_secret'),
            'access_token' => $shortToken,
        ]);
        $this->throwIfFailed($long, 'instagram_login.exchange_long_lived');
        $token = (string) data_get($long->json(), 'access_token');
        $expiresIn = (int) data_get($long->json(), 'expires_in', 60 * 24 * 3600);

        $graph = $this->graph()->withAccessToken($token);

        $me = $graph->get('/me', ['fields' => 'user_id,username,name,account_type']);
        $this->throwIfFailed($me, 'instagram_login.me');
        $igId = (string) data_get($me->json(), 'user_id');
        $username = data_get($me->json(), 'username');
        if ($igId === '') {
            throw new RuntimeException('Instagram no devolvió el id del perfil profesional.');
        }

        $fields = self::webhookFields($hasComments);
        $sub = $graph->post('/me/subscribed_apps?subscribed_fields=' . $fields);
        $this->throwIfFailed($sub, 'instagram_login.subscribe_webhooks');

        $channel = Channel::withoutGlobalScopes()->updateOrCreate(
            [
                'workspace_id' => $session->workspace_id,
                'type' => ChannelType::Instagram->value,
                'external_id' => $igId,
            ],
            // Desde el panel la sesión no trae usuario final: reconectar no le quita el suyo a la cuenta
            array_merge($session->end_user_id !== null || $session->client_metadata !== null ? [
                'end_user_id' => $session->end_user_id,
                'client_metadata' => $session->client_metadata,
            ] : [], [
                'display_name' => $username ? "Instagram @{$username}" : "Instagram {$igId}",
                'meta_business_id' => null,
                'status' => Channel::STATUS_CONNECTED,
                'token_expires_at' => now()->addSeconds($expiresIn),
                'webhook_subscribed_at' => now(),
                'last_health_check_at' => now(),
                'last_error_code' => null,
                'last_error_message' => null,
                'config' => [
                    'connected_via' => self::CONNECTED_VIA,
                    'connected_at' => now()->toIso8601String(),
                    'username' => $username,
                    'name' => data_get($me->json(), 'name'),
                    'account_type' => data_get($me->json(), 'account_type'),
                    'permissions' => $granted ?? self::scopes(),
                    'comments_enabled' => $hasComments,
                    'insights_enabled' => $hasInsights,
                    'publish_enabled' => $hasPublish,
                ],
            ]),
        );
        $channel->setAccessToken($token);
        $channel->save();

        return $channel;
    }

    /**
     * Renueva un token de larga duración (debe tener al menos 24 h y no estar vencido).
     */
    public function refresh(Channel $channel): void
    {
        $resp = Http::timeout(10)->get('https://graph.instagram.com/refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
            'access_token' => $channel->getAccessToken(),
        ]);
        $this->throwIfFailed($resp, 'instagram_login.refresh');

        $channel->setAccessToken((string) data_get($resp->json(), 'access_token'));
        $channel->token_expires_at = now()->addSeconds((int) data_get($resp->json(), 'expires_in', 60 * 24 * 3600));
        $channel->save();
    }

    public static function usesInstagramLogin(Channel $channel): bool
    {
        return data_get($channel->config, 'connected_via') === self::CONNECTED_VIA;
    }

    public function graph(): MetaGraphClient
    {
        return new MetaGraphClient((string) config('sinapsa.instagram_login.graph_url'));
    }

    protected function throwIfFailed(Response $resp, string $context): void
    {
        if ($resp->successful()) {
            return;
        }
        $err = (array) ($resp->json('error') ?? []);
        $message = $err['message'] ?? $resp->json('error_message') ?? 'Unknown';
        Log::warning("meta.{$context}.failed", ['status' => $resp->status(), 'error' => $err ?: $resp->json()]);

        throw new RuntimeException("Instagram {$context} failed [" . ($err['code'] ?? $resp->status()) . "]: {$message}");
    }

    /** Campos de webhook a suscribir. Comentarios y menciones usan el mismo permiso (instagram_business_manage_comments). */
    public static function webhookFields(bool $hasComments): string
    {
        return self::WEBHOOK_FIELDS . ($hasComments ? ',comments,mentions' : '');
    }

    /** Vuelve a suscribir los webhooks de un canal ya conectado (p. ej. al sumar un campo nuevo). */
    public function resubscribe(Channel $channel): void
    {
        $resp = $this->graph()->withAccessToken((string) $channel->getAccessToken())
            ->post('/me/subscribed_apps?subscribed_fields=' . self::webhookFields(self::channelHasComments($channel)));
        $this->throwIfFailed($resp, 'instagram_login.subscribe_webhooks');
        $channel->forceFill(['webhook_subscribed_at' => now()])->save();
    }
}
