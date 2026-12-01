<?php

/*
| Painel "Saúde do sistema" (/api/v1/system/*). Somente administradores da plataforma.
| Nada aqui é simulado: se uma fonte não estiver disponível, o painel mostra
| "indisponível" com o motivo, em vez de inventar números.
*/
return [
    // Raiz do procfs/sysfs lidos para CPU, memória, uptime e rede.
    // Dentro de um container, monte o /proc do host em modo leitura
    // (ex.: "/proc:/host/proc:ro") e aponte para ele para ver a VPS inteira.
    'proc_path' => env('SYSTEM_MONITOR_PROC_PATH', '/proc'),
    'sys_path' => env('SYSTEM_MONITOR_SYS_PATH', '/sys'),
    'os_release' => env('SYSTEM_MONITOR_OS_RELEASE', '/etc/os-release'),

    // Partição cujo uso de disco é medido (no container, um volume montado do host).
    'disk_path' => env('SYSTEM_MONITOR_DISK_PATH', '/'),

    // Nome exibido para o servidor. Padrão: conteúdo de hostname_file (no container, monte o
    // /etc/hostname do host) e, na falta dele, o hostname de quem roda o PHP.
    'host_label' => env('SYSTEM_MONITOR_HOST_LABEL'),
    'hostname_file' => env('SYSTEM_MONITOR_HOSTNAME_FILE'),

    // Docker Engine API. Vazio = desabilitado.
    // Recomendado: um docker-socket-proxy só-leitura (tcp://docker-proxy:2375).
    // Também aceita unix:///var/run/docker.sock (dá ao PHP acesso total ao Docker: evite em produção).
    'docker' => [
        'host' => env('SYSTEM_MONITOR_DOCKER_HOST', ''),
        'api_version' => env('SYSTEM_MONITOR_DOCKER_API', 'v1.43'),
        'timeout' => (float) env('SYSTEM_MONITOR_DOCKER_TIMEOUT', 4),
        // Prefixo de nome para filtrar os containers do projeto (vazio = todos).
        'name_filter' => env('SYSTEM_MONITOR_DOCKER_FILTER', ''),
    ],

    // Limites (em %) que mudam o estado para "atenção" e "crítico".
    'thresholds' => [
        'cpu' => ['warning' => 80, 'critical' => 95],
        'memory' => ['warning' => 85, 'critical' => 95],
        'disk' => ['warning' => 80, 'critical' => 92],
    ],

    // Serviços TCP extras verificados por conexão (nome => host:porta).
    'tcp_checks' => array_filter([
        'RabbitMQ' => env('RABBITMQ_HOST') ? env('RABBITMQ_HOST').':'.env('RABBITMQ_PORT', 5672) : null,
    ]),

    'logs' => [
        // Quanto ler do fim do arquivo de log (bytes) e máximo de entradas retornadas.
        'tail_bytes' => (int) env('SYSTEM_MONITOR_LOG_TAIL_BYTES', 1024 * 1024),
        'max_entries' => 500,
        'container_tail' => 300,
    ],

    // Cache curto da coleta para não sobrecarregar o servidor com várias abas abertas.
    'cache_seconds' => (int) env('SYSTEM_MONITOR_CACHE_SECONDS', 5),
];
