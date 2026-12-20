<?php

namespace App\Jobs;

use App\Channels\ChannelAdapterRegistry;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Muestra "escribiendo…" al contacto de un mensaje entrante (POST /v1/messages/{id}/typing).
 * Un solo intento: el aviso dura unos 20 s, reintentarlo minutos después no sirve.
 * Si falla solo queda en el log; no hay estado que guardar.
 */
class SendTypingIndicator implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $messageId) {}

    public function handle(ChannelAdapterRegistry $adapters): void
    {
        $message = Message::withoutGlobalScopes()->with(['channel', 'conversation'])->find($this->messageId);
        $channel = $message?->channel;
        if (! $message || ! $channel || ! $channel->isConnected()) {
            return;
        }

        $result = $adapters->for($channel->type)->sendTyping($channel, $message);

        if (! $result->success) {
            Log::warning('meta.typing.failed', [
                'message_id' => $message->id,
                'channel_id' => $channel->id,
                'error_code' => $result->error_code,
                'error_message' => $result->error_message,
            ]);
        }
    }
}
