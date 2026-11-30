<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Domain;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Services\DomainVerifier;
use App\Modules\Tenants\Support\TenancyPresenter;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Domínios personalizados do revendedor. A posse é verificada por registro DNS TXT (verify ou
 * agendador); a plataforma também pode marcar manualmente. Só domínio verificado identifica o
 * revendedor (erp_resolve_domain).
 */
class DomainController
{
    private const HOSTNAME = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/';

    public function __construct(private TenantContext $context) {}

    public function index(string $resellerId): JsonResponse
    {
        $reseller = Reseller::findOrFail($resellerId);

        return ApiResponse::success($reseller->domains()->orderBy('hostname')->get()->map(TenancyPresenter::domain(...))->all());
    }

    public function store(Request $request, string $resellerId): JsonResponse
    {
        $reseller = Reseller::findOrFail($resellerId);
        $request->merge(['hostname' => mb_strtolower(trim((string) $request->input('hostname')))]);

        $data = $request->validate([
            'hostname' => ['required', 'string', 'max:253', 'regex:'.self::HOSTNAME, 'unique:domains,hostname'],
            'is_primary' => ['nullable', 'boolean'],
            'verified' => ['nullable', 'boolean'],
        ]);

        $domain = DB::transaction(function () use ($reseller, $data) {
            $domain = $reseller->domains()->create([
                'hostname' => $data['hostname'],
                'is_primary' => (bool) ($data['is_primary'] ?? false),
                'verified_at' => $this->context->isPlatform() && ($data['verified'] ?? false) ? now() : null,
            ]);
            $this->keepSinglePrimary($domain);

            return $domain;
        });

        return ApiResponse::success(TenancyPresenter::domain($domain), 201);
    }

    public function update(Request $request, string $resellerId, string $domainId): JsonResponse
    {
        $domain = Reseller::findOrFail($resellerId)->domains()->findOrFail($domainId);

        $data = $request->validate([
            'is_primary' => ['sometimes', 'boolean'],
            'verified' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('verified', $data)) {
            abort_unless($this->context->isPlatform(), 403);
            $domain->verified_at = $data['verified'] ? ($domain->verified_at ?? now()) : null;
        }
        if (array_key_exists('is_primary', $data)) {
            $domain->is_primary = $data['is_primary'];
        }

        DB::transaction(function () use ($domain) {
            $domain->save();
            $this->keepSinglePrimary($domain);
        });

        return ApiResponse::success(TenancyPresenter::domain($domain));
    }

    /** Confere agora o registro TXT do domínio no DNS. */
    public function verify(DomainVerifier $verifier, string $resellerId, string $domainId): JsonResponse
    {
        $domain = Reseller::findOrFail($resellerId)->domains()->findOrFail($domainId);

        if (! $verifier->check($domain)) {
            return ApiResponse::error('DOMAIN_NOT_VERIFIED', 'O registro de verificação ainda não foi encontrado no DNS. A propagação pode levar algumas horas.', 422, [
                'record' => ['type' => 'TXT', 'name' => DomainVerifier::recordName($domain), 'value' => DomainVerifier::recordValue($domain)],
            ]);
        }

        return ApiResponse::success(TenancyPresenter::domain($domain));
    }

    public function destroy(string $resellerId, string $domainId): JsonResponse
    {
        Reseller::findOrFail($resellerId)->domains()->findOrFail($domainId)->delete();

        return ApiResponse::success(null);
    }

    private function keepSinglePrimary(Domain $domain): void
    {
        if ($domain->is_primary) {
            Domain::query()->where('reseller_id', $domain->reseller_id)->whereKeyNot($domain->id)->update(['is_primary' => false]);
        }
    }
}
