<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
// Token del servicio Cron de Railway para POST /api/interno/cuentas/purgar
'cron' => [
        'token' => env('CRON_TOKEN'),
    ],
// Eliminación de cuentas: con false solo se anonimiza la base y los archivos del disco propio;
// no se borra nada en servicios externos (Cloudinary, OneSignal). En local/pruebas va en false.
'cuentas' => [
        'purge_remote_delete' => (bool) env('ACCOUNT_PURGE_REMOTE_DELETE', true),
    ],
'onesignal' => [
        'app_id' => env('ONESIGNAL_APP_ID'),
        'rest_api_key' => env('ONESIGNAL_REST_API_KEY'),
        // Dominio del frontend: al tocar la notificación se abre aquí (no en el dominio de la API)
        'frontend_url' => env('FRONTEND_URL', 'https://agente-solutions-production.up.railway.app'),
    ],
'anthropic' => [
        // Asistente de ayuda con IA (Claude). Sin key, el asistente responde "no configurado".
        'key' => env('ANTHROPIC_API_KEY'),
        // claude-haiku-5-5 cuesta mucho menos y alcanza para preguntas de ayuda
        'modelo' => env('ASISTENTE_MODELO', 'claude-opus-5-5'),
        // Preguntas por usuario al día
        'limite_diario' => (int) env('ASISTENTE_LIMITE_DIARIO', 40),
    ],
'recaptcha' => [
        // Llave secreta de Google reCAPTCHA (la del sitio va en VITE_RECAPTCHA_SITE_KEY del frontend)
        'secret' => env('RECAPTCHA_SECRET_KEY'),
    ],
'google' => [
        // OAuth Client ID (tipo "Aplicación web") de Google Cloud; el mismo que VITE_GOOGLE_CLIENT_ID del frontend
        'client_id' => env('GOOGLE_CLIENT_ID'),
        // OAuth Client ID tipo "iOS" (bundle mx.com.agentesolutions.app) que usa la app de iPhone
        'ios_client_id' => env('GOOGLE_IOS_CLIENT_ID'),
    ],
'apple' => [
        // A quién va dirigido el token de Sign in with Apple: el bundle id de la app de iPhone
        // (y, si algún día se usa en la web, el Services ID). Separados por coma.
        'client_ids' => env('APPLE_CLIENT_IDS', 'mx.com.agentesolutions.app'),
    ],
];
