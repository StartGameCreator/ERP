<?php

namespace App\Modules\Shared;

use Illuminate\Support\ServiceProvider;
use PhpAmqpLib\Connection\AMQPLazyConnection;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\Jobs\RabbitMQJob;

/**
 * Infraestrutura compartilhada: conexão RabbitMQ da fila e canais de log.
 * A configuração é montada em tempo de execução a partir de config/erp.php,
 * assim não é preciso editar config/queue.php nem config/logging.php.
 */
class SharedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $rmq = (array) config('erp.rabbitmq');

        config(['queue.connections.rabbitmq' => [
            'driver' => 'rabbitmq',
            'queue' => env('RABBITMQ_QUEUE', 'erp.default'),
            'connection' => AMQPLazyConnection::class,
            'hosts' => [[
                'host' => $rmq['host'] ?? '127.0.0.1',
                'port' => $rmq['port'] ?? 5672,
                'user' => $rmq['user'] ?? 'guest',
                'password' => $rmq['password'] ?? 'guest',
                'vhost' => $rmq['vhost'] ?? '/',
            ]],
            'options' => [
                'ssl_options' => [
                    'cafile' => env('RABBITMQ_SSL_CAFILE'),
                    'local_cert' => env('RABBITMQ_SSL_LOCALCERT'),
                    'local_key' => env('RABBITMQ_SSL_LOCALKEY'),
                    'verify_peer' => env('RABBITMQ_SSL_VERIFY_PEER', true),
                    'passphrase' => env('RABBITMQ_SSL_PASSPHRASE'),
                ],
                'queue' => [
                    'job' => RabbitMQJob::class,
                ],
            ],
            'worker' => env('RABBITMQ_WORKER', 'default'),
            'after_commit' => true,
        ]]);

        config([
            'logging.channels.security' => [
                'driver' => 'daily',
                'path' => storage_path('logs/security.log'),
                'level' => 'info',
                'days' => 90,
                'replace_placeholders' => true,
            ],
            'logging.channels.audit' => [
                'driver' => 'daily',
                'path' => storage_path('logs/audit.log'),
                'level' => 'info',
                'days' => 365,
                'replace_placeholders' => true,
            ],
            'logging.channels.app' => [
                'driver' => 'daily',
                'path' => storage_path('logs/app.log'),
                'level' => env('LOG_LEVEL', 'debug'),
                'days' => 14,
                'replace_placeholders' => true,
            ],
        ]);
    }
}
