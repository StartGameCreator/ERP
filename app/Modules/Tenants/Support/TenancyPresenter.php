<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Fiscal\Support\FiscalRules;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Brand;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Services\DomainVerifier;
use Illuminate\Support\Facades\Storage;

/** Formato público (JSON) das entidades de multi-tenancy. */
class TenancyPresenter
{
    /** @return array<string,mixed> */
    public static function reseller(Reseller $reseller): array
    {
        return [
            'id' => $reseller->id,
            'name' => $reseller->name,
            'slug' => $reseller->slug,
            'status' => $reseller->status,
            'contact_email' => $reseller->contact_email,
            'max_tenants' => $reseller->max_tenants,
            'uf' => $reseller->uf,
            'city_ibge' => $reseller->city_ibge,
            'created_at' => $reseller->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    public static function tenant(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'reseller_id' => $tenant->reseller_id,
            'legal_name' => $tenant->legal_name,
            'trade_name' => $tenant->trade_name,
            'tax_id' => $tenant->tax_id,
            'status' => $tenant->status,
            'timezone' => $tenant->timezone,
            'max_users' => $tenant->max_users,
            'max_branches' => $tenant->max_branches,
            'created_at' => $tenant->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    public static function branch(Branch $branch): array
    {
        return [
            'id' => $branch->id,
            'tenant_id' => $branch->tenant_id,
            'name' => $branch->name,
            'code' => $branch->code,
            'is_headquarters' => $branch->is_headquarters,
            'address' => $branch->address,
            'status' => $branch->status,
            // Estabelecimento emissor (Fase 9.1).
            'cnpj' => $branch->cnpj,
            'state_registration' => $branch->state_registration,
            'municipal_registration' => $branch->municipal_registration,
            'uf' => $branch->uf,
            'city_ibge' => $branch->city_ibge,
            'fiscal_warnings' => FiscalRules::ieWarnings($branch->uf, $branch->state_registration),
        ];
    }

    /** @return array<string,mixed> */
    public static function domain(Domain $domain): array
    {
        return [
            'id' => $domain->id,
            'hostname' => $domain->hostname,
            'is_primary' => $domain->is_primary,
            'verified' => $domain->verified_at !== null,
            'verified_at' => $domain->verified_at?->toIso8601String(),
            'last_checked_at' => $domain->last_checked_at?->toIso8601String(),
            // Instruções de DNS enquanto o domínio não estiver verificado.
            'verification' => $domain->verified_at === null ? [
                'type' => 'TXT',
                'name' => DomainVerifier::recordName($domain),
                'value' => DomainVerifier::recordValue($domain),
            ] : null,
        ];
    }

    /**
     * Marca exibida ao público (tela de login, tema). Sem marca: identidade padrão da plataforma.
     *
     * @return array{reseller_id: ?string, display_name: string, logo_url: ?string, favicon_url: ?string, colors: object, default_theme: string, support_email: ?string}
     */
    public static function brand(?Brand $brand): array
    {
        $disk = Storage::disk('public');

        return [
            'reseller_id' => $brand?->reseller_id,
            'display_name' => $brand?->display_name ?? (string) config('app.name'),
            'logo_url' => $brand?->logo_path ? $disk->url($brand->logo_path) : null,
            'favicon_url' => $brand?->favicon_path ? $disk->url($brand->favicon_path) : null,
            'colors' => (object) ($brand?->colors ?? []),
            'default_theme' => $brand?->default_theme ?? 'system',
            'support_email' => $brand?->support_email,
        ];
    }
}
