<?php

use App\Http\Controllers\Api\V1\ApiTokenController;
use App\Http\Controllers\Api\V1\ChannelController;
use App\Http\Controllers\Api\V1\ConnectSessionController;
use App\Http\Controllers\Api\V1\LogController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\PublicIntegrationController;
use App\Http\Controllers\Api\V1\PublicCommentController;
use App\Http\Controllers\Api\V1\PublicMentionController;
use App\Http\Controllers\Api\V1\PublicPublicationController;
use App\Http\Controllers\Api\V1\PublicTemplateController;
use App\Http\Controllers\Api\V1\PublicReactionController;
use App\Http\Controllers\Api\V1\PublicMessageController;
use App\Http\Controllers\Api\V1\TemplateController;
use App\Http\Controllers\Api\V1\UploadController;
use App\Http\Controllers\Api\V1\WebhookEndpointController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Connect\GoogleConnectController;
use App\Http\Controllers\Connect\InstagramConnectController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Sinapsa
|--------------------------------------------------------------------------
*/

// Health (público — load balancer y deploy probes)
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'app' => config('app.name'),
        'env' => config('app.env'),
        'time' => now()->toIso8601String(),
    ]);
});

// Auth
Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])
        ->middleware('throttle:3,10');
    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:6,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

Route::middleware('auth:sanctum')->get('/user', fn (Request $r) => $r->user());

/*
|--------------------------------------------------------------------------
| API v1 — autenticada via Sanctum bearer (dashboard humano)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->prefix('v1')->name('v1.')->group(function () {
    // Archivos para publicar en Instagram desde el panel (Instagram los baja de una URL pública)
    Route::post('uploads', [UploadController::class, 'store'])->name('uploads.store');

    // Registros (llamadas a la API y webhooks entrantes)
    Route::get('logs/requests', [LogController::class, 'requests'])->name('logs.requests');
    Route::get('logs/webhooks', [LogController::class, 'webhooks'])->name('logs.webhooks');
    Route::get('logs/summary', [LogController::class, 'summary'])->name('logs.summary');

    // Channels
    Route::prefix('channels')->name('channels.')->group(function () {
        Route::post('whatsapp/connect', [ChannelController::class, 'connectWhatsApp'])->name('whatsapp.connect');
        Route::post('whatsapp/connect-manual', [ChannelController::class, 'connectWhatsAppManual'])->name('whatsapp.connect_manual');
        Route::post('instagram/connect-manual', [ChannelController::class, 'connectInstagramManual'])->name('instagram.connect_manual');
        Route::post('messenger/connect-manual', [ChannelController::class, 'connectMessengerManual'])->name('messenger.connect_manual');
        Route::post('{channel}/disconnect', [ChannelController::class, 'disconnect'])->name('disconnect');
        Route::get('{channel}/templates', [ChannelController::class, 'templates'])->name('templates');
        Route::post('{channel}/templates/sync', [ChannelController::class, 'syncTemplates'])->name('templates.sync');
        Route::post('{channel}/health-check', [ChannelController::class, 'healthCheck'])->name('health_check');
    });

    // Conversations + messages (bandeja)
    Route::prefix('conversations')->name('conversations.')->group(function () {
        Route::get('/', [ConversationController::class, 'index'])->name('index');
        Route::get('{conversation}', [ConversationController::class, 'show'])->name('show');
        Route::patch('{conversation}', [ConversationController::class, 'update'])->name('update');
        Route::post('{conversation}/read', [ConversationController::class, 'markRead'])->name('mark_read');
        Route::get('{conversation}/messages', [ConversationController::class, 'messages'])->name('messages');
        Route::post('{conversation}/messages', [MessageController::class, 'sendInConversation'])->name('messages.send');
    });

    // API tokens — solo dashboard humano via Sanctum
    Route::prefix('api-tokens')->name('api_tokens.')->group(function () {
        Route::get('/', [ApiTokenController::class, 'index'])->name('index');
        Route::post('/', [ApiTokenController::class, 'store'])->name('store');
        Route::patch('{apiToken}', [ApiTokenController::class, 'update'])->name('update');
        Route::delete('{apiToken}', [ApiTokenController::class, 'destroy'])->name('destroy');
    });

    // Webhook endpoints (salientes hacia CRMs externos) — solo dashboard humano
    Route::prefix('webhooks')->name('webhooks.')->group(function () {
        Route::get('/', [WebhookEndpointController::class, 'index'])->name('index');
        Route::post('/', [WebhookEndpointController::class, 'store'])->name('store');
        Route::get('{webhook}', [WebhookEndpointController::class, 'show'])->name('show');
        Route::patch('{webhook}', [WebhookEndpointController::class, 'update'])->name('update');
        Route::delete('{webhook}', [WebhookEndpointController::class, 'destroy'])->name('destroy');
        Route::post('{webhook}/test', [WebhookEndpointController::class, 'test'])->name('test');
        Route::get('{webhook}/deliveries', [WebhookEndpointController::class, 'deliveries'])->name('deliveries');
        Route::post('{webhook}/deliveries/{delivery}/replay', [WebhookEndpointController::class, 'replay'])->name('deliveries.replay');
    });

    // Templates WhatsApp managed
    Route::prefix('templates')->name('templates.')->group(function () {
        Route::get('/', [TemplateController::class, 'index'])->name('index');
        Route::post('/', [TemplateController::class, 'store'])->name('store');
        Route::post('sync', [TemplateController::class, 'syncChannel'])->name('sync');
        Route::get('{template}', [TemplateController::class, 'show'])->name('show');
        Route::delete('{template}', [TemplateController::class, 'destroy'])->name('destroy');
    });
});

/*
|--------------------------------------------------------------------------
| Test webhook receiver — DEV only
|--------------------------------------------------------------------------
| Endpoint local para que un WebhookEndpoint pueda apuntar a Sinapsa misma
| y ver el ciclo completo en local sin necesitar ngrok ni servicios externos.
| Cachea las últimas 50 entregas en Redis bajo `dev_webhook_received:{slug}`.
*/
if (app()->environment(['local', 'staging'])) {
    Route::post('__webhook-test/{slug}', function (\Illuminate\Http\Request $request, string $slug) {
        $entry = [
            'received_at' => now()->toIso8601String(),
            'event' => $request->header('X-Sinapsa-Event'),
            'event_id' => $request->header('X-Sinapsa-Event-Id'),
            'delivery' => $request->header('X-Sinapsa-Delivery'),
            'workspace' => $request->header('X-Sinapsa-Workspace'),
            'signature' => $request->header('X-Sinapsa-Signature'),
            'body' => $request->getContent(),
        ];
        $key = "dev_webhook_received:{$slug}";
        $list = Cache::get($key, []);
        array_unshift($list, $entry);
        Cache::put($key, array_slice($list, 0, 50), 3600);
        Log::info('dev_webhook_received', ['slug' => $slug] + $entry);

        return response()->json(['received' => true]);
    })->name('dev.webhook_test');
}

/*
|--------------------------------------------------------------------------
| Connect Sessions — endpoints PÚBLICOS para la Hosted Connect Page
|--------------------------------------------------------------------------
| Auth: el token JWT va en el path. Validez = firma + expiry + DB row.
*/
Route::prefix('v1/connect-sessions')->name('public.connect_sessions.')->group(function () {
    Route::get('{token}/info', [ConnectSessionController::class, 'info'])->name('info');
    Route::post('{token}/complete', [ConnectSessionController::class, 'complete'])->name('complete');
    Route::get('{token}/google/authorize', [GoogleConnectController::class, 'authorizationUrl'])->name('google.authorize');
    Route::get('{token}/instagram/authorize', [InstagramConnectController::class, 'authorizationUrl'])->name('instagram.authorize');
});

// OAuth callback de Google (redirect URI registrada en Google Cloud). Auth: `state` = JWT de la sesión.
Route::get('oauth/google/callback', [GoogleConnectController::class, 'callback'])->name('oauth.google.callback');
// OAuth callback de Instagram (URI de redirección del inicio de sesión de empresa de Instagram).
Route::get('oauth/instagram/callback', [InstagramConnectController::class, 'callback'])->name('oauth.instagram.callback');

/*
|--------------------------------------------------------------------------
| API v1 PÚBLICA — para CRMs / bots / integradores externos
|--------------------------------------------------------------------------
| Auth: bearer `sk_live_xxx` o `sk_test_xxx` (modelo ApiToken).
| Errores tipados estilo Stripe (ApiException → JSON).
| Idempotency-Key opcional en POSTs.
| Cada endpoint declara el scope mínimo requerido.
*/
// El panel (Sanctum) también las usa: sección Instagram (comentarios y publicar)
Route::middleware(['auth:api-token,sanctum', 'log.api', 'idempotency'])->prefix('v1')->name('public.v1.')->group(function () {
    Route::get('messages', [PublicMessageController::class, 'index'])
        ->middleware('scope:messages:read')
        ->name('messages.index');
    Route::get('messages/{message}', [PublicMessageController::class, 'show'])
        ->middleware('scope:messages:read')
        ->name('messages.show');
    Route::post('messages', [PublicMessageController::class, 'send'])
        ->middleware('scope:messages:write')
        ->name('messages.send');
    Route::post('messages/{message}/typing', [PublicMessageController::class, 'typing'])
        ->middleware('scope:messages:write')
        ->name('messages.typing');

    // Plantillas de WhatsApp Business (para escribir pasadas 24 h)
    Route::get('channels/{channel}/templates', [PublicTemplateController::class, 'index'])
        ->middleware('scope:templates:read')
        ->name('templates.index');
    Route::post('channels/{channel}/templates', [PublicTemplateController::class, 'store'])
        ->middleware('scope:templates:write')
        ->name('templates.store');
    Route::post('channels/{channel}/templates/sync', [PublicTemplateController::class, 'sync'])
        ->middleware('scope:templates:write')
        ->name('templates.sync');
    Route::get('templates/{template}', [PublicTemplateController::class, 'show'])
        ->middleware('scope:templates:read')
        ->name('templates.show');
    Route::delete('templates/{template}', [PublicTemplateController::class, 'destroy'])
        ->middleware('scope:templates:write')
        ->name('templates.destroy');

    // Comentarios de Instagram
    Route::get('comments', [PublicCommentController::class, 'index'])
        ->middleware('scope:comments:read')
        ->name('comments.index');
    Route::get('comments/{comment}', [PublicCommentController::class, 'show'])
        ->middleware('scope:comments:read')
        ->name('comments.show');
    Route::post('comments/{comment}/reply', [PublicCommentController::class, 'reply'])
        ->middleware('scope:comments:write')
        ->name('comments.reply');
    Route::post('comments/{comment}/private-reply', [PublicCommentController::class, 'privateReply'])
        ->middleware('scope:comments:write')
        ->name('comments.private_reply');
    Route::post('comments/{comment}/hide', [PublicCommentController::class, 'hide'])
        ->middleware('scope:comments:write')
        ->name('comments.hide');
    Route::delete('comments/{comment}', [PublicCommentController::class, 'destroy'])
        ->middleware('scope:comments:write')
        ->name('comments.destroy');

    // Reacciones: a mensajes directos (al instante) y a publicaciones (revisión cada 10 min)
    Route::get('reactions', [PublicReactionController::class, 'index'])
        ->middleware('scope:reactions:read')
        ->name('reactions.index');

    // Menciones: @cuenta en publicaciones, comentarios o historias de otras personas
    Route::get('mentions', [PublicMentionController::class, 'index'])
        ->middleware('scope:mentions:read')
        ->name('mentions.index');

    // Publicar en Instagram (imagen, carrusel, reel o historia). El resultado llega por webhook.
    Route::post('channels/{channel}/publications', [PublicPublicationController::class, 'store'])
        ->middleware('scope:publications:write')
        ->name('publications.store');
    Route::get('publications', [PublicPublicationController::class, 'index'])
        ->middleware('scope:publications:read')
        ->name('publications.index');
    Route::get('publications/{publication}', [PublicPublicationController::class, 'show'])
        ->middleware('scope:publications:read')
        ->name('publications.show');
});

// Connect Session — el cliente SaaS (sk_) o el dashboard (Sanctum) inician el flujo de conexión
Route::middleware(['auth:api-token,sanctum', 'log.api', 'idempotency'])->prefix('v1')->name('public.v1.')->group(function () {
    Route::post('connect-sessions', [ConnectSessionController::class, 'store'])
        ->middleware('scope:channels:write')
        ->name('connect_sessions.store');

    // Cuentas conectadas (?end_user_id= para las de un usuario final)
    Route::get('channels', [ChannelController::class, 'index'])
        ->middleware('scope:channels:read')
        ->name('channels.index');
    Route::get('channels/{channel}', [ChannelController::class, 'show'])
        ->middleware('scope:channels:read')
        ->name('channels.show');
    // Publicaciones y reels de una cuenta de Instagram
    Route::get('channels/{channel}/media', [ChannelController::class, 'media'])
        ->middleware('scope:channels:read')
        ->name('channels.media');

    // Métricas de Instagram (cuenta y publicación)
    Route::get('channels/{channel}/insights', [ChannelController::class, 'insights'])
        ->middleware('scope:insights:read')
        ->name('channels.insights');
    Route::get('channels/{channel}/media/{media}/insights', [ChannelController::class, 'mediaInsights'])
        ->middleware('scope:insights:read')
        ->name('channels.media_insights');
});

/*
|--------------------------------------------------------------------------
| Integraciones (Google Calendar) — API pública Y dashboard
|--------------------------------------------------------------------------
| Mismas rutas para ambos: `sk_` (con scopes) o Sanctum (dashboard humano).
*/
Route::middleware(['auth:api-token,sanctum', 'log.api', 'idempotency'])->prefix('v1/integrations')->name('public.v1.integrations.')->group(function () {
    Route::get('/', [PublicIntegrationController::class, 'index'])->middleware('scope:integrations:read')->name('index');
    Route::get('{integration}', [PublicIntegrationController::class, 'show'])->middleware('scope:integrations:read')->name('show');
    Route::delete('{integration}', [PublicIntegrationController::class, 'destroy'])->middleware('scope:integrations:write')->name('destroy');

    Route::get('{integration}/calendar/availability', [PublicIntegrationController::class, 'availability'])->middleware('scope:calendar:read')->name('calendar.availability');
    Route::get('{integration}/calendar/events', [PublicIntegrationController::class, 'events'])->middleware('scope:calendar:read')->name('calendar.events');
    Route::post('{integration}/calendar/events', [PublicIntegrationController::class, 'createEvent'])->middleware('scope:calendar:write')->name('calendar.events.store');
    Route::delete('{integration}/calendar/events/{eventId}', [PublicIntegrationController::class, 'deleteEvent'])->middleware('scope:calendar:write')->name('calendar.events.destroy');
});
