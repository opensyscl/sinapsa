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

    /** Inicio de sesión de Instagram → graph.instagram.com; con Facebook → graph.facebook.com */
    protected function graphFor(Channel $channel): MetaGraphClient
    {
        return InstagramBusinessLoginService::usesInstagramLogin($channel)
            ? app(InstagramBusinessLoginService::class)->graph()
            : $this->graph;
    }

    protected function failure(\Illuminate\Http\Client\Response $response): SendResult
    {
        $err = $response->json();
        $errCode = (string) data_get($err, 'error.code', $response->status());
        $errSubcode = data_get($err, 'error.error_subcode');
        if ($errSubcode) {
            $errCode .= '/' . $errSubcode;
        }

        return new SendResult(
            success: false,
            error_code: $errCode,
            error_message: (string) data_get($err, 'error.message', 'Unknown Instagram error'),
            raw_response: $err,
        );
    }
}
