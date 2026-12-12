<?php

namespace App\Console\Commands;

use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Models\Channel;
use Illuminate\Console\Command;
use Throwable;

/**
 * Los tokens del inicio de sesión de Instagram duran 60 días. Los renovamos cuando les
 * quedan menos de 15; si falla, el canal queda en error para que el cliente reconecte.
 */
class RefreshInstagramTokens extends Command
{
    protected $signature = 'instagram:refresh-tokens';

    protected $description = 'Renueva los tokens de las cuentas conectadas con inicio de sesión de Instagram';

    public function handle(InstagramBusinessLoginService $instagram): int
    {
        $channels = Channel::withoutGlobalScopes()
            ->where('type', ChannelType::Instagram->value)
            ->where('status', Channel::STATUS_CONNECTED)
            ->where('config->connected_via', InstagramBusinessLoginService::CONNECTED_VIA)
            ->where('token_expires_at', '<', now()->addDays(15))
            ->get();

        foreach ($channels as $channel) {
            try {
                $instagram->refresh($channel);
                $this->info("Renovado: {$channel->display_name}");
            } catch (Throwable $e) {
                $channel->forceFill([
                    'status' => Channel::STATUS_ERROR,
                    'last_error_code' => 'token_refresh_failed',
                    'last_error_message' => substr($e->getMessage(), 0, 500),
                ])->save();
                $this->warn("Falló {$channel->display_name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
