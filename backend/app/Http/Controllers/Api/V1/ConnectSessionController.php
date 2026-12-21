<?php

namespace App\Http\Controllers\Api\V1;

use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Channels\Instagram\Services\InstagramLoginService;
use App\Channels\Messenger\Services\MessengerLoginService;
use App\Channels\WhatsAppCloud\Services\MetaEmbeddedSignupService;
use App\Connect\ConnectSessionTokenService;
use App\Exceptions\ApiException;
use App\Integrations\Google\GoogleOAuthService;
use App\Integrations\IntegrationType;
use App\Http\Controllers\Controller;
use App\Jobs\SyncWaTemplatesJob;
use App\Http\Resources\ChannelResource;
use App\Http\Resources\ConnectSessionResource;
use App\Models\ApiToken;
use App\Models\ConnectSession;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Connect-as-a-Service API.
 *
 * Sinapsa actúa como Tech Provider ante Meta. Sus clientes SaaS embeben un
 * botón "Conectar WhatsApp" en sus apps; ese botón abre la Hosted Connect
 * Page de Sinapsa, que dispara el Embedded Signup de Meta usando MI App ID.
 * El número conectado queda en el workspace del cliente SaaS.
 *
 * Endpoints:
 *  - POST /api/v1/connect-sessions
 *      Auth: sk_live_ con scope channels:write.
 *      Body: { allowed_channel_types?, display_label?, return_url?, client_metadata?, end_user_id? }
 *      `end_user_id` = id del usuario final en el sistema del cliente SaaS; queda en el Channel/Integration.
 *      → { session_token, hosted_url, expires_at, session: {...} }
 *
 *  - GET /api/v1/connect-sessions/{token}/info
 *      Público (auth via JWT en path).
 *      Lo consume la Hosted Connect Page para mostrar la UI inicial.
 *      → { session: {...}, meta: {...}, google: { enabled }, instagram_login: { enabled } }
 *
 *  - POST /api/v1/connect-sessions/{token}/complete
 *      Público (auth via JWT en path).
 *      Body (WA): { code, phone_number_id, waba_id, channel_type: "whatsapp" }
 *      Body (IG): { access_token | code, channel_type: "instagram" }
 *      Ejecuta el Embedded Signup, persiste el Channel y marca la sesión completed.
 *      → { channel: {...}, session: {...} }
 */
class ConnectSessionController extends Controller
{
    public function __construct(
        protected ConnectSessionTokenService $tokens,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'allowed_channel_types' => ['nullable', 'array'],
            'allowed_channel_types.*' => [Rule::in([
                ChannelType::WhatsApp->value,
                ChannelType::Instagram->value,
                ChannelType::Messenger->value,
                IntegrationType::GoogleCalendar->value,
            ])],
            'display_label' => ['nullable', 'string', 'max:120'],
            'return_url' => ['nullable', 'url', 'max:512'],
            'client_metadata' => ['nullable', 'array'],
            'end_user_id' => ['nullable', 'string', 'max:191'],
        ]);

        $caller = $request->user();
        $apiTokenId = $caller instanceof ApiToken ? $caller->id : null;

        $session = ConnectSession::create([
            'workspace_id' => $caller->workspace_id,
            'api_token_id' => $apiTokenId,
            'jti' => ConnectSessionTokenService::newJti(),
            'allowed_channel_types' => $data['allowed_channel_types'] ?? [ChannelType::WhatsApp->value],
            'display_label' => $data['display_label'] ?? null,
            'return_url' => $data['return_url'] ?? null,
            'client_metadata' => $data['client_metadata'] ?? null,
            // Compat: antes se mandaba como client_metadata.user_id
            'end_user_id' => $data['end_user_id'] ?? data_get($data, 'client_metadata.user_id'),
            'status' => ConnectSession::STATUS_PENDING,
            'expires_at' => ConnectSessionTokenService::defaultExpiry(),
            'client_ip' => $request->ip(),
            'client_user_agent' => substr((string) $request->userAgent(), 0, 512),
        ]);

        $jwt = $this->tokens->issue($session);

        return response()->json([
            'session_token' => $jwt,
            'hosted_url' => rtrim((string) config('app.frontend_url'), '/') . '/connect?token=' . $jwt,
            'expires_at' => $session->expires_at->toIso8601String(),
            'session' => new ConnectSessionResource($session),
        ], 201);
    }

    /**
     * Endpoint público para la Hosted Connect Page.
     */
    public function info(string $token, GoogleOAuthService $google, InstagramBusinessLoginService $instagram): JsonResponse
    {
        $session = $this->resolveSession($token);

        return response()->json([
            'session' => new ConnectSessionResource($session),
            // Nombre de la app del cliente, para la ventana de conexión
            'app' => [
                'name' => Workspace::whereKey($session->workspace_id)->value('name'),
            ],
            'meta' => [
                'app_id' => config('sinapsa.meta.app_id'),
                'graph_version' => config('sinapsa.meta.graph_version'),
                'wa_embedded_signup_config_id' => config('sinapsa.meta.wa_embedded_signup_config_id'),
                'ig_embedded_signup_config_id' => config('sinapsa.meta.ig_embedded_signup_config_id'),
                'messenger_config_id' => config('sinapsa.meta.messenger_config_id'),
            ],
            'google' => [
                'enabled' => $google->isConfigured(),
            ],
            'instagram_login' => [
                'enabled' => $instagram->isConfigured(),
            ],
        ]);
    }

    /**
     * Completa la sesión usando los IDs que Meta devolvió en el popup.
     * Ejecuta el flujo Embedded Signup ya implementado y persiste el Channel.
     */
    public function complete(
        Request $request,
        string $token,
        MetaEmbeddedSignupService $service,
        InstagramLoginService $instagram,
        MessengerLoginService $messenger,
    ): JsonResponse
    {
        $session = $this->resolveSession($token);

        $data = $request->validate([
            'channel_type' => ['required', Rule::in([
                ChannelType::WhatsApp->value,
                ChannelType::Instagram->value,
                ChannelType::Messenger->value,
            ])],
            'code' => ['required_if:channel_type,whatsapp', 'required_without:access_token', 'string'],
            'access_token' => ['nullable', 'string'],
            'phone_number_id' => ['required_if:channel_type,whatsapp', 'string'],
            'waba_id' => ['required_if:channel_type,whatsapp', 'string'],
            'display_name' => ['nullable', 'string', 'max:120'],
        ]);

        if (! in_array($data['channel_type'], $session->allowed_channel_types, true)) {
            throw ApiException::permission(
                'channel_type_not_allowed',
                "This connect session is not allowed to connect [{$data['channel_type']}].",
            );
        }

        try {
            $channels = match ($data['channel_type']) {
                ChannelType::Instagram->value => $instagram->connect($session->workspace_id, $data['code'] ?? null, $data['access_token'] ?? null),
                // Una por cada página que eligió; la sesión apunta a la primera
                ChannelType::Messenger->value => $messenger->connect($session->workspace_id, $data['code'] ?? null, $data['access_token'] ?? null),
                default => [$service->connect(
                    workspaceId: $session->workspace_id,
                    code: $data['code'],
                    phoneNumberId: $data['phone_number_id'],
                    wabaId: $data['waba_id'],
                    displayName: $data['display_name'] ?? null,
                )],
            };

            // Desde el panel la sesión no trae usuario final: reconectar no le quita el suyo a la cuenta
            if ($session->end_user_id !== null || $session->client_metadata !== null) {
                foreach ($channels as $connected) {
                    $connected->forceFill([
                        'end_user_id' => $session->end_user_id,
                        'client_metadata' => $session->client_metadata,
                    ])->save();
                }
            }
            // Si el cliente compartió varios perfiles de Instagram o varias páginas, la sesión apunta al primero.
            $channel = $channels[0];

            // WhatsApp Business: trae las plantillas que ya tenía la cuenta (async, no bloquea)
            if ($channel->type === ChannelType::WhatsApp->value) {
                SyncWaTemplatesJob::dispatch($channel->id)->onQueue(config('sinapsa.queues.inbound'));
            }

            $session->forceFill([
                'status' => ConnectSession::STATUS_COMPLETED,
                'completed_at' => now(),
                'completed_channel_id' => $channel->id,
            ])->save();

            return response()->json([
                'channel' => new ChannelResource($channel),
                'session' => new ConnectSessionResource($session->refresh()),
            ]);
        } catch (Throwable $e) {
            $session->forceFill([
                'status' => ConnectSession::STATUS_FAILED,
                'error_message' => substr($e->getMessage(), 0, 500),
            ])->save();

            if ($e instanceof ApiException) {
                throw $e;
            }
            throw ApiException::invalidRequest('connect_failed', $e->getMessage());
        }
    }

    protected function resolveSession(string $token): ConnectSession
    {
        return $this->tokens->resolve($token);
    }
}
