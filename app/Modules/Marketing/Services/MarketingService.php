<?php

namespace App\Modules\Marketing\Services;

use App\Modules\Marketing\Models\MarketingSetting;
use App\Modules\Marketing\Support\MarketingCatalog;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Configuração de marketing do nível do usuário e leitura pública (páginas sem login). */
class MarketingService
{
    public function __construct(private TenantContext $context) {}

    /** @return array{0: ?string, 1: ?string, 2: string} [reseller_id, tenant_id, nível] do usuário atual. */
    public function owner(): array
    {
        if ($this->context->tenantId() !== null) {
            return [null, $this->context->tenantId(), 'tenant'];
        }
        if ($this->context->isPlatform()) {
            return [null, null, 'platform'];
        }
        if ($this->context->resellerId() !== null) {
            return [$this->context->resellerId(), null, 'reseller'];
        }
        throw ValidationException::withMessages(['scope' => 'Sem nível de configuração.']);
    }

    public function current(): MarketingSetting
    {
        [$reseller, $tenant] = $this->owner();

        return MarketingSetting::query()->where('reseller_id', $reseller)->where('tenant_id', $tenant)->first()
            ?? new MarketingSetting(['reseller_id' => $reseller, 'tenant_id' => $tenant, 'tags' => [], 'verifications' => [], 'consent' => []]);
    }

    /** @param  array{tags?: array<string, ?string>, verifications?: array<string, ?string>, consent?: array{policy_url?: ?string}}  $data */
    public function save(array $data): MarketingSetting
    {
        [, , $level] = $this->owner();
        $tags = $this->clean($data['tags'] ?? [], MarketingCatalog::TAGS, 'tags');
        // Empresa: as tags valem na página de agendamento dela (no domínio de quem a atende); verificação de site é do dono do domínio.
        $verifications = $level === 'tenant' ? [] : $this->clean($data['verifications'] ?? [], MarketingCatalog::VERIFICATIONS, 'verifications');
        if (isset($tags['google_ads_label']) && ! isset($tags['google_ads_id'])) {
            throw ValidationException::withMessages(['tags.google_ads_label' => 'Informe também o ID da conta do Google Ads.']);
        }
        $policy = trim((string) ($data['consent']['policy_url'] ?? ''));
        if ($policy !== '' && ! preg_match('#^https://[^\s]{4,250}$#', $policy)) {
            throw ValidationException::withMessages(['consent.policy_url' => 'Informe o endereço https da política de privacidade.']);
        }
        $setting = $this->current();
        $setting->fill(['tags' => $tags, 'verifications' => $verifications, 'consent' => array_filter(['policy_url' => $policy ?: null]), 'updated_by' => Auth::id()])->save();

        return $setting;
    }

    /**
     * Configuração pública: na página de agendamento, só a da empresa dona da página; nas demais páginas públicas,
     * a do dono do domínio (revendedor ou plataforma).
     *
     * @return array{tags: array<string, string>, verifications: array<string, string>, consent: array<string, string>}
     */
    public function public(?string $resellerId, ?string $tenantId): array
    {
        $row = DB::selectOne('SELECT tags, verifications, consent FROM erp_public_marketing(?, ?)', [$tenantId ? null : $resellerId, $tenantId]);

        return [
            'tags' => $row ? (json_decode($row->tags, true) ?: []) : [],
            'verifications' => $row ? (json_decode($row->verifications, true) ?: []) : [],
            'consent' => $row ? (json_decode($row->consent, true) ?: []) : [],
        ];
    }

    /**
     * @param  array<string, ?string>  $values
     * @param  array<string, array{label: string, pattern: string}>  $catalog
     * @return array<string, string>
     */
    private function clean(array $values, array $catalog, string $field): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (! isset($catalog[$key])) {
                throw ValidationException::withMessages(["{$field}.{$key}" => 'Ferramenta não suportada.']);
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            if (! preg_match($catalog[$key]['pattern'], $value)) {
                throw ValidationException::withMessages(["{$field}.{$key}" => "{$catalog[$key]['label']}: formato inválido (ex.: {$catalog[$key]['example']})."]);
            }
            $out[$key] = $value;
        }

        return $out;
    }
}
