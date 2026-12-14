<?php

namespace App\Console\Commands;

use App\Channels\Enums\ChannelType;
use App\Channels\Instagram\Services\InstagramBusinessLoginService;
use App\Models\Channel;
use Illuminate\Console\Command;
use Throwable;

/**
 * Vuelve a suscribir los webhooks de las cuentas conectadas con inicio de sesión de Instagram.
 * Se usa cuando Sinapsa empieza a escuchar un campo nuevo (p. ej. `mentions`), para no tener
 * que pedir a cada cliente que reconecte. Si una cuenta falla, sigue con las demás.
 */
class ResubscribeInstagramWebhooks extends Command
{
    protected $signature = 'instagram:resubscribe-webhooks';

    protected $description = 'Vuelve a suscribir los webhooks de las cuentas de Instagram conectadas';

    public function handle(InstagramBusinessLoginService $instagram): int
    {
        $channels = Channel::withoutGlobalScopes()
            ->where('type', ChannelType::Instagram->value)
            ->where('status', Channel::STATUS_CONNECTED)
            ->where('config->connected_via', InstagramBusinessLoginService::CONNECTED_VIA)
            ->get();

        foreach ($channels as $channel) {
            try {
                $instagram->resubscribe($channel);
                $this->info("Suscrito: {$channel->display_name}");
            } catch (Throwable $e) {
                $this->warn("Falló {$channel->display_name}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
