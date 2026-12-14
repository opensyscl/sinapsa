<?php

namespace App\Channels\Instagram\Services;

use App\Channels\Enums\ChannelType;
use App\Channels\Support\MetaGraphClient;
use App\Models\Channel;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Conecta perfiles de Instagram vía "Inicio de sesión con Facebook para empresas"
 * con una configuración de token de acceso de usuario (popup tipo "Sinapsa solicita…"
 * en el que el cliente elige sus páginas).
 *
 *  1. Token de usuario corto del popup FB.login con config_id (validado con debug_token
 *     contra nuestra app) o, si viene un code, su exchange → token de larga duración. Los page tokens que salen de un token largo no caducan.
 *  2. GET /me/accounts → páginas que el cliente compartió, con su page token y su
 *     instagram_business_account.
 *  3. POST /{page_id}/subscribed_apps para que Meta mande los DMs a nuestro webhook.
 *  4. Un Channel por perfil de Instagram: external_id = ig_user_id (es el entry[].id
 *     de los webhooks), meta_business_id = page_id, token = page access token.
 */
class InstagramLoginService
{
    /** Campos de webhook de la página que necesita la bandeja para Instagram. */
    protected const WEBHOOK_FIELDS = 'messages,messaging_postbacks,message_reactions,messaging_seen';

    public function __construct(
        protected MetaGraphClient $graph,
    ) {}

    /**
     * @return list<Channel>  uno por cada página con perfil de Instagram profesional.
     */
    public function connect(int $workspaceId, ?string $code = null, ?string $accessToken = null): array
    {
        $appId = (string) config('sinapsa.meta.app_id');
        $appSecret = (string) config('sinapsa.meta.app_secret');
        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException('META_APP_ID / META_APP_SECRET no configurados.');
        }

        $shortToken = $accessToken !== null
            ? $this->assertTokenIsOurs($accessToken, $appId, $appSecret)
            : $this->exchangeCode((string) $code, $appId, $appSecret);
        $userToken = $this->exchangeForLongLived($shortToken, $appId, $appSecret);
        $granted = $this->grantedPermissions($userToken);
        // Comentarios: solo si están prendidos y el usuario aceptó instagram_manage_comments
        $hasComments = InstagramBusinessLoginService::commentsEnabled()
            && in_array('instagram_manage_comments', $granted, true);
        $hasInsights = InstagramBusinessLoginService::insightsEnabled()
            && in_array('instagram_manage_insights', $granted, true);
        $hasPublish = InstagramBusinessLoginService::publishEnabled()
            && in_array('instagram_content_publish', $granted, true);

        $resp = $this->graph->withAccessToken($userToken)->get('/me/accounts', [
            'fields' => 'id,name,access_token,instagram_business_account{id,username,name}',
            'limit' => 100,
        ]);
        $this->throwIfFailed($resp, 'instagram.list_pages');

        $pages = array_filter(
            (array) data_get($resp->json(), 'data', []),
            fn (array $p) => data_get($p, 'instagram_business_account.id') && ! empty($p['access_token']),
        );
        if ($pages === []) {
            throw new RuntimeException(
                'No encontramos ningún perfil de Instagram profesional conectado a una página de Facebook en los permisos que diste.'
            );
        }

        $channels = [];
        foreach ($pages as $page) {
            $pageToken = (string) $page['access_token'];
            $igId = (string) data_get($page, 'instagram_business_account.id');
            $username = data_get($page, 'instagram_business_account.username');

            $sub = $this->graph->withAccessToken($pageToken)
                ->post("/{$page['id']}/subscribed_apps?subscribed_fields=" . self::WEBHOOK_FIELDS);
            $this->throwIfFailed($sub, 'instagram.subscribe_webhooks');

            $channel = Channel::withoutGlobalScopes()->updateOrCreate(
                [
                    'workspace_id' => $workspaceId,
                    'type' => ChannelType::Instagram->value,
                    'external_id' => $igId,
                ],
                [
                    'display_name' => $username ? "Instagram @{$username}" : "Instagram {$igId}",
                    'meta_business_id' => (string) $page['id'],
                    'status' => Channel::STATUS_CONNECTED,
                    // Page token derivado de un token de usuario del sistema: no caduca.
                    'token_expires_at' => null,
                    'webhook_subscribed_at' => now(),
                    'last_health_check_at' => now(),
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'config' => [
                        'connected_via' => 'facebook_login_for_business',
                        'connected_at' => now()->toIso8601String(),
                        'page_id' => (string) $page['id'],
                        'page_name' => $page['name'] ?? null,
                        'username' => $username,
                        'permissions' => $granted,
                        'comments_enabled' => $hasComments,
                        'insights_enabled' => $hasInsights,
                        'publish_enabled' => $hasPublish,
                    ],
                ],
            );
            $channel->setAccessToken($pageToken);
            $channel->save();

            $channels[] = $channel;
        }

        return $channels;
    }

    /** Permisos que el usuario aceptó de verdad (GET /me/permissions). Vacío si Meta no responde. */
    protected function grantedPermissions(string $userToken): array
    {
        $resp = $this->graph->withAccessToken($userToken)->get('/me/permissions');
        if (! $resp->successful()) {
            return [];
        }

        return collect((array) data_get($resp->json(), 'data', []))
            ->where('status', 'granted')
            ->pluck('permission')
            ->values()
            ->all();
    }

    protected function exchangeCode(string $code, string $appId, string $appSecret): string
    {
        $base = (string) config('sinapsa.meta.graph_url');
        $resp = Http::timeout(10)->get("{$base}/oauth/access_token", [
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'code' => $code,
            'redirect_uri' => '', // FB.login del JS SDK no usa redirect_uri propio
        ]);
        $this->throwIfFailed($resp, 'oauth.exchange_code');

        return (string) data_get($resp->json(), 'access_token');
    }

    /**
     * El token llega desde el navegador: confirmamos con debug_token que lo emitió
     * nuestra app y que sigue vigente antes de usarlo.
     */
    protected function assertTokenIsOurs(string $token, string $appId, string $appSecret): string
    {
        $base = (string) config('sinapsa.meta.graph_url');
        $resp = Http::timeout(10)->get("{$base}/debug_token", [
            'input_token' => $token,
            'access_token' => "{$appId}|{$appSecret}",
        ]);
        $this->throwIfFailed($resp, 'oauth.debug_token');

        $data = (array) data_get($resp->json(), 'data', []);
        if (! ($data['is_valid'] ?? false) || (string) ($data['app_id'] ?? '') !== $appId) {
            throw new RuntimeException('El token de Meta no es válido para esta app.');
        }

        return $token;
    }

    protected function exchangeForLongLived(string $userToken, string $appId, string $appSecret): string
    {
        $base = (string) config('sinapsa.meta.graph_url');
        $resp = Http::timeout(10)->get("{$base}/oauth/access_token", [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'fb_exchange_token' => $userToken,
        ]);
        $this->throwIfFailed($resp, 'oauth.exchange_long_lived');

        return (string) data_get($resp->json(), 'access_token');
    }

    protected function throwIfFailed(Response $resp, string $context): void
    {
        if ($resp->successful()) {
            return;
        }
        $err = $resp->json('error', []);
        Log::warning("meta.{$context}.failed", [
            'status' => $resp->status(),
            'error' => $err,
        ]);
        throw new RuntimeException(
            "Meta {$context} failed [" . ($err['code'] ?? $resp->status()) . ']: ' .
                ($err['message'] ?? 'Unknown')
        );
    }
}
