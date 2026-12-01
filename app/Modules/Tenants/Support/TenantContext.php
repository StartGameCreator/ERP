<?php

namespace App\Modules\Tenants\Support;

use App\Models\User;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Contexto de isolamento da requisição atual (Fase 3).
 *
 * - Em requisições HTTP o contexto é "aplicado" (enforced): os escopos do Eloquent filtram
 *   por empresa/revendedor e, sem usuário, nada é visível.
 * - Fora de HTTP (fila, agendador, artisan) o código é de sistema e não é filtrado.
 *
 * O mesmo contexto é repassado ao PostgreSQL (RLS) como variáveis de sessão.
 */
class TenantContext
{
    private bool $enforced = false;

    private bool $platform = false;

    private ?string $tenantId = null;

    private ?string $resellerId = null;

    private ?string $domainResellerId = null;

    private ?Tenant $tenant = null;

    private ?Reseller $reseller = null;

    /** Revendedor identificado pelo domínio da requisição (antes do login). */
    public function setDomainReseller(?string $resellerId): void
    {
        $this->domainResellerId = $resellerId;
    }

    public function domainResellerId(): ?string
    {
        return $this->domainResellerId;
    }

    /** Inicia o contexto de uma requisição HTTP para o usuário (ou visitante, se null). */
    public function enterRequest(?User $user): void
    {
        $this->enforced = true;
        $this->platform = (bool) $user?->is_platform_admin;
        $this->tenantId = $user?->tenant_id;
        $this->resellerId = $user?->reseller_id;
        $this->tenant = null;
        $this->reseller = null;
        $this->applyToDatabase();

        // Usuário de empresa: o revendedor é o da empresa (a linha já é visível pelo RLS via app.tenant_id).
        if ($this->tenantId !== null) {
            $this->tenant = Tenant::withoutGlobalScopes()->withTrashed()->find($this->tenantId);
            $this->resellerId = $this->tenant?->reseller_id ?? $this->resellerId;
            $this->applyToDatabase();
        }

        if ($this->resellerId !== null) {
            $this->reseller = Reseller::withoutGlobalScopes()->withTrashed()->find($this->resellerId);
        }
    }

    /**
     * Requisição pública de uma empresa já identificada por um link próprio (ex.: agendamento online), sem usuário:
     * só os dados dessa empresa ficam visíveis, como para um usuário dela.
     */
    public function enterPublicTenant(string $tenantId): void
    {
        $this->enforced = true;
        $this->platform = false;
        $this->tenantId = $tenantId;
        $this->applyToDatabase();
        $this->tenant = Tenant::withoutGlobalScopes()->find($tenantId);
        $this->resellerId = $this->tenant?->reseller_id;
        $this->reseller = null;
        $this->applyToDatabase();
    }

    /**
     * Chamada de serviço já autenticada por chave própria (ex.: provisionamento pelo marketplace): age como
     * plataforma só durante esta requisição. Use apenas em rotas com autenticação de máquina verificada antes.
     */
    public function enterService(): void
    {
        $this->enforced = true;
        $this->platform = true;
        $this->tenantId = null;
        $this->resellerId = null;
        $this->tenant = null;
        $this->reseller = null;
        $this->applyToDatabase();
    }

    /** Volta ao estado fora de requisição (chamado ao fim de cada requisição). */
    public function reset(): void
    {
        $this->enforced = false;
        $this->platform = false;
        $this->tenantId = null;
        $this->resellerId = null;
        $this->domainResellerId = null;
        $this->tenant = null;
        $this->reseller = null;
        $this->applyToDatabase();
    }

    public function isEnforced(): bool
    {
        return $this->enforced;
    }

    public function isPlatform(): bool
    {
        return $this->platform;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }

    public function resellerId(): ?string
    {
        return $this->resellerId;
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function reseller(): ?Reseller
    {
        return $this->reseller;
    }

    /** Usuário de revendedor (não pertence a uma empresa específica). */
    public function isResellerLevel(): bool
    {
        return ! $this->platform && $this->tenantId === null && $this->resellerId !== null;
    }

    /** Variáveis de sessão lidas pelas políticas de RLS (ver migration enable_row_level_security). */
    private function applyToDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Fora de requisição (fila/agendador/artisan) o processo é de sistema.
        $platform = $this->enforced ? $this->platform : app()->runningInConsole();

        DB::select(
            "select set_config('app.tenant_id', ?, false), set_config('app.reseller_id', ?, false), set_config('app.is_platform', ?, false)",
            [(string) $this->tenantId, (string) $this->resellerId, $platform ? 'on' : 'off'],
        );
    }

    /** Aplicado quando uma conexão é aberta fora de requisição (worker, agendador, artisan). */
    public static function systemSessionSql(): string
    {
        return "select set_config('app.is_platform', 'on', false)";
    }
}
