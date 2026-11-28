<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'mfa_issuer' => env('MFA_ISSUER', 'ERP White Label'),

    // Papel restrito do PostgreSQL usado pela aplicação (sujeito ao RLS). Ver erp:db:app-role.
    'db_app_role' => [
        'username' => env('DB_APP_USERNAME'),
        'password' => env('DB_APP_PASSWORD'),
    ],

    // Preparação do RabbitMQ (o driver de fila só será instalado após
    // confirmar compatibilidade com Laravel 13; ver docs/decisions/0003).
    'rabbitmq' => [
        'host' => env('RABBITMQ_HOST', '127.0.0.1'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER'),
        'password' => env('RABBITMQ_PASSWORD'),
        'vhost' => env('RABBITMQ_VHOST', 'erp'),
    ],
];
