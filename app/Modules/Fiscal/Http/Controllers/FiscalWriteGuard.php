<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Identity\Exceptions\AuthFailure;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Quem grava o quê: a plataforma grava os registros compartilhados (tenant_id nulo); a empresa grava os seus.
 * Revendedor só consulta. Registro de outro nível é recusado com 403 e explicação.
 */
final class FiscalWriteGuard
{
    public function __construct(private TenantContext $context) {}

    /** tenant_id que o usuário grava (nulo = plataforma). */
    public function owner(): ?string
    {
        if ($this->context->isPlatform()) {
            return null;
        }
        if ($this->context->tenantId() === null) {
            throw new AuthFailure('FISCAL_READ_ONLY', 'Regras fiscais são mantidas pela plataforma ou pela própria empresa.', 403);
        }

        return $this->context->tenantId();
    }

    public function ensureCanChange(Model $record): void
    {
        if ($record->getAttribute('tenant_id') !== $this->owner()) {
            throw new AuthFailure('FISCAL_OTHER_LEVEL', $record->getAttribute('tenant_id') === null
                ? 'Este registro é da plataforma e vale para todas as empresas. Crie um registro da empresa para substituí-lo.'
                : 'Este registro é de uma empresa; a plataforma mantém apenas os registros compartilhados.', 403);
        }
    }
}
