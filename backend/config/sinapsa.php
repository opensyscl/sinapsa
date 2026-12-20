<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sinapsa configuration
    |--------------------------------------------------------------------------
    | Settings específicos del producto. Todo lo del entorno (.env) entra por aquí.
    | Nada de leer env() directamente desde modelos / jobs / controllers.
    */

    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'graph_version' => env('META_GRAPH_VERSION', 'v22.0'),
        'graph_url' => 'https://graph.facebook.com/' . env('META_GRAPH_VERSION', 'v22.0'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN', 'cambiame-en-prod'),
        'wa_embedded_signup_config_id' => env('META_WA_EMBEDDED_SIGNUP_CONFIG_ID'),
        // Config "API de Instagram (inicio de sesión unificado)" de Facebook Login para empresas
        'ig_embedded_signup_config_id' => env('META_IG_EMBEDDED_SIGNUP_CONFIG_ID'),
        // Config de Facebook Login para empresas para Messenger (pages_messaging y compañía)
        'messenger_config_id' => env('META_MESSENGER_CONFIG_ID'),
        'public_webhook_url' => env('META_PUBLIC_WEBHOOK_URL'),
    ],

    // "API de Instagram con inicio de sesión con Instagram": el cliente entra con su usuario
    // de Instagram, sin página de Facebook. Usa el ID y la clave de la app de Instagram que
    // muestra el caso de uso (no los de la app Meta).
    'instagram_login' => [
        'app_id' => env('INSTAGRAM_APP_ID'),
        'app_secret' => env('INSTAGRAM_APP_SECRET'),
        'graph_url' => 'https://graph.instagram.com/' . env('META_GRAPH_VERSION', 'v22.0'),
        // Debe coincidir EXACTO con la URI de redirección del inicio de sesión de empresa de Instagram.
        'redirect_uri' => env('INSTAGRAM_REDIRECT_URI', env('APP_URL', 'http://localhost:48000') . '/api/oauth/instagram/callback'),
        'scopes' => [
            'instagram_business_basic',
            'instagram_business_manage_messages',
        ],
        // Comentarios: pedir instagram_business_manage_comments antes de que Meta lo apruebe
        // hace fallar el alta de cuentas nuevas para todos (lección de Wasin). Con la app en
        // modo desarrollo (solo testers) se puede prender; al publicarla, apagar hasta la aprobación.
        // Las cuentas ya conectadas tienen que volver a conectar para recibir el permiso.
        'comments_enabled' => (bool) env('INSTAGRAM_COMMENTS_ENABLED', false),
        'comments_scope' => 'instagram_business_manage_comments',
        // Métricas (alcance, interacciones, seguidores): misma regla que comentarios.
        'insights_enabled' => (bool) env('INSTAGRAM_INSIGHTS_ENABLED', false),
        'insights_scope' => 'instagram_business_manage_insights',
        // Publicar (imagen, carrusel, reel, historia): misma regla que comentarios.
        'publish_enabled' => (bool) env('INSTAGRAM_PUBLISH_ENABLED', false),
        'publish_scope' => 'instagram_business_content_publish',
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        // Debe coincidir EXACTO con el "Authorized redirect URI" del OAuth client en Google Cloud.
        'redirect_uri' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost:48000') . '/api/oauth/google/callback'),
        // Scopes mínimos por producto. Cada scope extra hay que justificarlo en la verificación OAuth.
        'scopes' => [
            'calendar' => [
                'https://www.googleapis.com/auth/calendar.events',
                'https://www.googleapis.com/auth/calendar.freebusy',
            ],
        ],
    ],

    'queues' => [
        // Cada cola tiene su política de retries y prioridad.
        'inbound' => 'inbound',           // alto throughput, retry suave
        'outbound' => 'outbound',         // crítico, retry agresivo
        'webhooks_out' => 'webhooks-out', // hacia clientes externos
        'media_download' => 'media-download',
        'token_refresh' => 'token-refresh',
    ],

    'whatsapp' => [
        // Ventana 24h: fuera de aquí solo se permiten plantillas APPROVED
        'customer_service_window_hours' => 24,
        // Plan free de WA Cloud: 250 conversaciones/mes con clientes nuevos
        // Plan paid: 1k convos init/24h por número (cliente puede subir techo)
        'send_rate_limit_per_second' => 80,
    ],

    'instagram' => [
        'customer_service_window_hours' => 24,
    ],

    'messenger' => [
        'customer_service_window_hours' => 168, // 7 días
    ],

    'idempotency' => [
        // TTL del store de Idempotency-Key (en Redis). 24h cubre el típico window
        // de retries de un cliente legítimo sin desbordar memoria.
        'ttl_seconds' => 86400,
    ],

    'connect' => [
        // URL base del frontend que sirve la Hosted Connect Page (`/connect?token=...`).
        // En docker compose el frontend corre en :3002 desde el host.
        'hosted_url_base' => env('SINAPSA_HOSTED_URL_BASE', env('FRONTEND_URL', 'http://localhost:3002')),
    ],
];
