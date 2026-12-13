<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Purga registros de API de más de 30 días
Schedule::command('model:prune', ['--model' => [App\Models\ApiRequestLog::class]])->daily();

// Tokens del inicio de sesión de Instagram (duran 60 días)
Schedule::command('instagram:refresh-tokens')->daily();

// Instagram no avisa los me gusta de publicaciones: se revisan cada 10 min (media.reactions_updated)
Schedule::command('instagram:poll-media')->everyTenMinutes()->withoutOverlapping();
