<?php

namespace App\Channels\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Token de usuario de "Inicio de sesión con Facebook para empresas" (popup FB.login con config_id):
 * validarlo, alargarlo y ver qué permisos aceptó. Lo usan Instagram (por Facebook) y Messenger.
 * Requiere $this->graph (MetaGraphClient).
 */
trait ResolvesFacebookUserToken
{
    /** Token largo del usuario a partir del token del navegador (validado) o de un code. */
    protected function longLivedUserToken(?string $code, ?string $accessToken): string
    {
        $appId = (string) config('sinapsa.meta.app_id');
        $appSecret = (string) config('sinapsa.meta.app_secret');
        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException('META_APP_ID / META_APP_SECRET no configurados.');
        }

        $short = $accessToken !== null
            ? $this->assertTokenIsOurs($accessToken, $appId, $appSecret)
            : $this->exchangeCode((string) $code, $appId, $appSecret);

        return $this->exchangeForLongLived($short, $appId, $appSecret);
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

    /**
     * Ids de los activos que el usuario eligió para un permiso (granular_scopes de debug_token).
     * Con "Inicio de sesión para empresas" el usuario marca páginas sueltas y Meta no siempre
     * las devuelve en /me/accounts: aquí salen igual. Vacío si eligió "todas" o Meta no responde.
     *
     * @return list<string>
     */
    protected function grantedTargetIds(string $userToken, string $scope): array
    {
        $appId = (string) config('sinapsa.meta.app_id');
        $appSecret = (string) config('sinapsa.meta.app_secret');
        $resp = Http::timeout(10)->get((string) config('sinapsa.meta.graph_url') . '/debug_token', [
            'input_token' => $userToken,
            'access_token' => "{$appId}|{$appSecret}",
        ]);
        if (! $resp->successful()) {
            return [];
        }

        return collect((array) data_get($resp->json(), 'data.granular_scopes', []))
            ->where('scope', $scope)
            ->flatMap(fn (array $g) => (array) ($g['target_ids'] ?? []))
            ->map(fn ($id) => (string) $id)
            ->unique()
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
