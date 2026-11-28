<?php

namespace App\Modules\Tenants;

use App\Modules\Tenants\Contracts\DnsResolver;
use App\Modules\Tenants\Services\SystemDnsResolver;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Multi-tenancy (Fase 3): contexto de isolamento por requisição e sessão de sistema no banco. */
class TenantsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
    }

    public function boot(): void
    {
        // Fila, agendador e artisan rodam como sistema: o RLS do PostgreSQL libera a leitura.
        // Em requisições HTTP o middleware ResolveTenancy redefine as variáveis a cada requisição.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event) {
            if ($this->app->runningInConsole() && $event->connection->getDriverName() === 'pgsql') {
                $event->connection->select(TenantContext::systemSessionSql());
            }
        });
    }
}
