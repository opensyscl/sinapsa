<?php

namespace App\Channels\Messenger\Services;

use App\Channels\Enums\ChannelType;
use App\Channels\Support\MetaGraphClient;
use App\Channels\Support\ResolvesFacebookUserToken;
use App\Models\Channel;
use RuntimeException;

/**
 * Conecta páginas de Facebook para Messenger con "Inicio de sesión con Facebook para empresas"
 * (popup FB.login con la config de Messenger, en el que el cliente elige sus páginas).
 *
 *  1. Token de usuario del popup (validado con debug_token) → token largo. Los page tokens
 *     que salen de un token largo no caducan.
 *  2. Debe haber aceptado pages_messaging; si no, no hay nada que conectar.
 *  3. GET /me/accounts → páginas compartidas con su page token.
 *  4. POST /{page_id}/subscribed_apps para que Meta mande los mensajes a nuestro webhook.
 *  5. Un Channel por página: external_id = page_id (es el entry[].id de los webhooks
 *     `object: page`), token = page access token.
 */
class MessengerLoginService
{
    use ResolvesFacebookUserToken;

    /** Mismos campos que Instagram por Facebook: suscribir otra vez la página no le quita nada. */
    protected const WEBHOOK_FIELDS = 'messages,messaging_postbacks,message_reactions,messaging_seen';

    public function __construct(
        protected MetaGraphClient $graph,
    ) {}

    /**
     * @return list<Channel>  uno por cada página compartida.
     */
    public function connect(int $workspaceId, ?string $code = null, ?string $accessToken = null): array
    {
        $userToken = $this->longLivedUserToken($code, $accessToken);
        $granted = $this->grantedPermissions($userToken);
        if ($granted !== [] && ! in_array('pages_messaging', $granted, true)) {
            throw new RuntimeException('No diste permiso para leer y responder los mensajes de tu página. Vuelve a intentarlo y acepta todos los permisos.');
        }

        $resp = $this->graph->withAccessToken($userToken)->get('/me/accounts', [
            'fields' => 'id,name,access_token',
            'limit' => 100,
        ]);
        $this->throwIfFailed($resp, 'messenger.list_pages');

        $pages = array_values(array_filter(
            (array) data_get($resp->json(), 'data', []),
            fn (array $p) => ! empty($p['id']) && ! empty($p['access_token']),
        ));
        if ($pages === []) {
            throw new RuntimeException('No elegiste ninguna página de Facebook. Vuelve a intentarlo y marca la página que quieres conectar.');
        }

        $channels = [];
        foreach ($pages as $page) {
            $pageId = (string) $page['id'];
            $pageToken = (string) $page['access_token'];

            $sub = $this->graph->withAccessToken($pageToken)
                ->post("/{$pageId}/subscribed_apps?subscribed_fields=" . self::WEBHOOK_FIELDS);
            $this->throwIfFailed($sub, 'messenger.subscribe_webhooks');

            $channel = Channel::withoutGlobalScopes()->updateOrCreate(
                [
                    'workspace_id' => $workspaceId,
                    'type' => ChannelType::Messenger->value,
                    'external_id' => $pageId,
                ],
                [
                    'display_name' => 'Messenger ' . ($page['name'] ?? $pageId),
                    'meta_business_id' => $pageId,
                    'status' => Channel::STATUS_CONNECTED,
                    'token_expires_at' => null,
                    'webhook_subscribed_at' => now(),
                    'last_health_check_at' => now(),
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'config' => [
                        'connected_via' => 'facebook_login_for_business',
                        'connected_at' => now()->toIso8601String(),
                        'page_id' => $pageId,
                        'page_name' => $page['name'] ?? null,
                        'permissions' => $granted,
                    ],
                ],
            );
            $channel->setAccessToken($pageToken);
            $channel->save();

            $channels[] = $channel;
        }

        return $channels;
    }
}
