<?php

namespace App\Http\Controllers\Connect;

use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Connect\ConnectSessionTokenService;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ConnectSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Conexión de Instagram con "Inicio de sesión de empresa de Instagram" desde la Hosted
 * Connect Page. Mismo patrón que Google: popup propio → callback → /connect/done.
 *
 *  - GET /api/v1/connect-sessions/{token}/instagram/authorize
 *      Público (JWT en path). → { url }
 *
 *  - GET /api/oauth/instagram/callback?code=...&state=<jwt>
 *      Instagram redirige aquí. Crea el Channel, completa la sesión y vuelve a /connect/done.
 */
class InstagramConnectController extends Controller
{
    public function __construct(
        protected ConnectSessionTokenService $tokens,
        protected InstagramBusinessLoginService $instagram,
    ) {}

    public function authorizationUrl(string $token): JsonResponse
    {
        $session = $this->tokens->resolve($token);

        if (! in_array(ChannelType::Instagram->value, $session->allowed_channel_types, true)) {
            throw ApiException::permission(
                'channel_type_not_allowed',
                'This connect session is not allowed to connect [instagram].',
            );
        }

        if (! $this->instagram->isConfigured()) {
            throw ApiException::invalidRequest(
                'instagram_login_not_configured',
                'Instagram login is not configured on this Sinapsa instance (INSTAGRAM_APP_ID / INSTAGRAM_APP_SECRET).',
            );
        }

        return response()->json(['url' => $this->instagram->authorizationUrl($token)]);
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $session = $this->tokens->resolve((string) $request->query('state', ''));
        } catch (ApiException $e) {
            return $this->done(['status' => 'error', 'message' => $e->getMessage()]);
        }

        // El usuario canceló en Instagram: la sesión sigue usable
        if ($request->filled('error')) {
            return $this->done([
                'status' => $request->query('error_reason') === 'user_denied' ? 'cancelled' : 'error',
                'message' => (string) ($request->query('error_description') ?: $request->query('error')),
            ], $session);
        }

        try {
            $channel = $this->instagram->connect($session, (string) $request->query('code'));
        } catch (Throwable $e) {
            Log::warning('instagram_connect_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            $session->forceFill([
                'status' => ConnectSession::STATUS_FAILED,
                'error_message' => substr($e->getMessage(), 0, 500),
            ])->save();

            return $this->done(['status' => 'error', 'message' => 'Could not connect the Instagram account.'], $session);
        }

        $session->forceFill([
            'status' => ConnectSession::STATUS_COMPLETED,
            'completed_at' => now(),
            'completed_channel_id' => $channel->id,
        ])->save();

        return $this->done([
            'status' => 'connected',
            'type' => ChannelType::Instagram->value,
            'channel_id' => $channel->id,
            'label' => $channel->display_name,
        ], $session);
    }

    private function done(array $params, ?ConnectSession $session = null): RedirectResponse
    {
        $params['return_url'] = $session?->return_url;

        return redirect()->away(
            rtrim((string) config('sinapsa.connect.hosted_url_base'), '/') . '/connect/done?' . http_build_query(array_filter($params)),
        );
    }
}
