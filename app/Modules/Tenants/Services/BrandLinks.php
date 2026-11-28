<?php

namespace App\Modules\Tenants\Services;

use App\Modules\Tenants\Models\Domain;

/**
 * Endereço do front-end para links enviados ao usuário (convite, redefinição de senha):
 * o domínio principal verificado do revendedor; sem ele, o endereço padrão da plataforma.
 */
class BrandLinks
{
    public function frontendUrl(?string $resellerId): string
    {
        if ($resellerId !== null) {
            $domain = Domain::withoutGlobalScopes()
                ->where('reseller_id', $resellerId)
                ->whereNotNull('verified_at')
                ->orderByDesc('is_primary')
                ->orderBy('hostname')
                ->first();
            if ($domain !== null) {
                return config('erp.brand_url_scheme').'://'.$domain->hostname;
            }
        }

        return rtrim((string) config('erp.frontend_url'), '/');
    }
}
