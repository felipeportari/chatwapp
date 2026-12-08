<?php

return [
    /*
    | Evolution API is only the WhatsApp gateway. Tenants never see these values.
    */
    'base_url' => rtrim((string) env('EVOLUTION_BASE_URL', 'http://localhost:8081'), '/'),

    // Global key: only for creating, listing and deleting instances.
    'api_key' => env('EVOLUTION_API_KEY'),

    // Base URL the Evolution container uses to reach this app.
    'webhook_url' => rtrim((string) env('EVOLUTION_WEBHOOK_URL', env('APP_URL', 'http://localhost:8000')), '/'),

    'timeout' => (int) env('EVOLUTION_TIMEOUT', 15),

    'connect_timeout' => (int) env('EVOLUTION_CONNECT_TIMEOUT', 5),

    // Retries for idempotent calls only (never for sends).
    'retries' => (int) env('EVOLUTION_RETRIES', 2),

    'instance_prefix' => 'cw-',

    'integration' => 'WHATSAPP-BAILEYS',

    'webhook_events' => [
        'QRCODE_UPDATED',
        'CONNECTION_UPDATE',
        'MESSAGES_UPSERT',
        'MESSAGES_UPDATE',
        'MESSAGES_DELETE',
        'SEND_MESSAGE',
        'CONTACTS_UPSERT',
        'CONTACTS_UPDATE',
    ],

    // Raw webhook events are kept for this many days.
    'webhook_retention_days' => 14,
];
