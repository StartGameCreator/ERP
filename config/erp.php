<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    // Protocolo dos links para domínios de revendedor (https em produção).
    'brand_url_scheme' => env('BRAND_URL_SCHEME', 'https'),
    // Validade do convite de usuário, em minutos (padrão: 7 dias).
    'invitation_expire' => (int) env('INVITATION_EXPIRE_MINUTES', 10080),
    'mfa_issuer' => env('MFA_ISSUER', 'ERP White Label'),

    // index.html do front-end compilado (servido pelo Laravel em "/" com as meta tags de verificação — ADR 0031).
    'frontend_index' => env('FRONTEND_INDEX', base_path('frontend/dist/index.html')),

    // Catálogo de módulos contratáveis (liberados pelo plano). Cada fase de negócio entra aqui.
    'modules' => [
        'estoque' => 'Estoque, compras e vendas',
        'financeiro' => 'Financeiro',
        'fiscal' => 'Fiscal (NF-e, NFC-e, NFS-e)',
        'pagamentos' => 'HUB de pagamentos',
        'food' => 'Food (restaurantes)',
        'agenda' => 'Agenda',
        'clinicas' => 'Clínicas',
        'pet' => 'Pet',
        'agro' => 'Agro',
        'pdv' => 'PDV (SEUPOS / SEUPDV)',
    ],

    // Consulta pública de CNPJ e CEP para preencher cadastros (Fase 6). Falhas não bloqueiam o cadastro manual.
    'brasilapi' => [
        'url' => env('BRASILAPI_URL', 'https://brasilapi.com.br/api'),
        'timeout' => (int) env('BRASILAPI_TIMEOUT', 5),
    ],

    // Cobrança (Fase 5): prazo de pagamento após o início do período e carência antes da suspensão.
    'billing' => [
        'due_days' => (int) env('BILLING_DUE_DAYS', 5),
        'grace_days' => (int) env('BILLING_GRACE_DAYS', 7),
    ],

    // Backup automático (transversal de segurança): banco (pg_dump) + arquivos enviados, criptografado (AES-256) e com
    // retenção. Em produção o servidor precisa do postgresql-client na mesma versão do banco. Ver docs/guias/implantacao.md.
    'backup' => [
        'enabled' => (bool) env('BACKUP_ENABLED', false),
        'dir' => env('BACKUP_DIR', storage_path('backups')),
        'pg_dump' => env('BACKUP_PG_DUMP', 'pg_dump'),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
        // Senha da criptografia: guarde-a FORA do servidor (sem ela o backup não abre).
        'passphrase' => env('BACKUP_PASSPHRASE'),
    ],

    // Retenção (LGPD): por quanto tempo cada dado técnico fica guardado. Documentos fiscais e prontuários seguem os
    // prazos legais próprios e NÃO são apagados por aqui. Ver ADR 0029.
    'retention' => [
        'audit_days' => max(365, (int) env('RETENTION_AUDIT_DAYS', 1825)),       // 5 anos (mínimo 1 ano)
        'notifications_read_days' => (int) env('RETENTION_NOTIFICATIONS_DAYS', 180),
        'webhooks_days' => (int) env('RETENTION_WEBHOOKS_DAYS', 90),
        'failed_jobs_days' => (int) env('RETENTION_FAILED_JOBS_DAYS', 30),
        'reservations_days' => (int) env('RETENTION_RESERVATIONS_DAYS', 365),   // contato de reservas (Food) já atendidas
    ],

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
