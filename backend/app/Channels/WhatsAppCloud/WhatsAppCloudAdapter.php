<?php

namespace App\Channels\WhatsAppCloud;

use App\Channels\Contracts\ChannelAdapter;
use App\Channels\DTO\InboundParseResult;
use App\Channels\DTO\NormalizedMessage;
use App\Channels\DTO\SendResult;
use App\Channels\Enums\ChannelType;
use App\Channels\Support\MetaGraphClient;
use App\Channels\Support\MetaSignatureVerifier;
use App\Models\Channel;
use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WhatsAppCloudAdapter implements ChannelAdapter
{
    public function __construct(
        protected WhatsAppCloudInboundParser $parser,
        protected WhatsAppCloudOutboundBuilder $builder,
        protected MetaGraphClient $graph,
        protected MetaSignatureVerifier $signatureVerifier,
    ) {}

    public static function type(): ChannelType
    {
        return ChannelType::WhatsApp;
    }

    public function verifySignature(string $rawBody, ?string $signatureHeader): bool
    {
        return $this->signatureVerifier->verify(
            signatureHeader: $signatureHeader,
            rawBody: $rawBody,
            appSecret: (string) config('sinapsa.meta.app_secret', ''),
        );
    }

    public function extractChannelExternalId(array $payload): ?string
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $field = $change['field'] ?? null;

                // Para `messages`, el id del canal es phone_number_id.
                if ($field === 'messages') {
                    $id = data_get($change, 'value.metadata.phone_number_id');
                    if ($id) {
                        return (string) $id;
                    }
                }

                // Para template updates Meta NO envía phone_number_id. Usamos
                // waba_id (entry.id) y resolvemos el canal por meta_business_id.
                if ($field === 'message_template_status_update' && isset($entry['id'])) {
                    return 'waba:' . $entry['id'];
                }
            }
        }

        return null;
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
                error_message: 'El canal no tiene access_token configurado.',
            );
        }

        $body = $this->builder->build($message);
        $response = $this->graph->sendWhatsAppMessage($token, $channel->external_id, $body);

        if ($response->successful()) {
            // Meta devuelve { messages: [{ id: "wamid.xxx" }], contacts: [...] }
            $wamid = data_get($response->json(), 'messages.0.id');

            return new SendResult(
                success: true,
                external_id: $wamid,
                raw_response: $response->json(),
            );
        }

        $err = $response->json();
        $errCode = (string) data_get($err, 'error.code', $response->status());
        $errMessage = (string) data_get($err, 'error.message', 'Unknown Meta error');
        $errSubcode = data_get($err, 'error.error_subcode');
        if ($errSubcode) {
            $errCode .= '/' . $errSubcode;
        }

        return new SendResult(
            success: false,
            error_code: $errCode,
            error_message: $errMessage,
            raw_response: $err,
        );
    }

    /**
     * Multimedia entrante: WhatsApp solo manda el id. Se pide la URL (vence en 5 min y pide token),
     * se baja el archivo y se guarda en el disco público con un nombre al azar.
     * Devuelve [url, mime] o null si Meta falla (el mensaje se guarda igual, sin archivo).
     */
    public function downloadMedia(Channel $channel, string $mediaId): ?array
    {
        $token = $channel->getAccessToken();
        if (! $token || $mediaId === '') {
            return null;
        }

        $meta = $this->graph->withAccessToken($token)->get("/{$mediaId}");
        $url = data_get($meta->json(), 'url');
        if (! $meta->successful() || ! $url) {
            Log::warning('meta.media.lookup_failed', ['media_id' => $mediaId, 'status' => $meta->status(), 'body' => $meta->json()]);

            return null;
        }

        $file = Http::withToken($token)->timeout(60)->get($url);
        if (! $file->successful()) {
            Log::warning('meta.media.download_failed', ['media_id' => $mediaId, 'status' => $file->status()]);

            return null;
        }

        $mime = data_get($meta->json(), 'mime_type') ?: $file->header('Content-Type');
        $ext = self::EXTENSIONS[strtok((string) $mime, ';')] ?? 'bin';
        $path = "media/{$channel->workspace_id}/" . Str::random(40) . ".{$ext}";
        Storage::disk('public')->put($path, $file->body());

        return ['url' => Storage::disk('public')->url($path), 'mime' => $mime ? strtok((string) $mime, ';') : null];
    }

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
        'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
        'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    public function sendTyping(Channel $channel, Message $inbound): SendResult
    {
        $token = $channel->getAccessToken();
        if (! $token) {
            return new SendResult(success: false, error_code: 'channel_no_token', error_message: 'El canal no tiene access_token configurado.');
        }

        $response = $this->graph->sendWhatsAppMessage($token, $channel->external_id, [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $inbound->external_id,
            'typing_indicator' => ['type' => 'text'],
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
