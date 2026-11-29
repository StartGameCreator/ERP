<?php

namespace App\Modules\Fiscal\Support;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Models\FiscalProfile;
use App\Modules\Fiscal\Models\FiscalRule;
use Illuminate\Validation\Rule;

/**
 * Formato das regras fiscais: condições (comuns a todos os tributos) e resultado (próprio de cada tributo).
 * Percentuais são strings decimais ("19", "4.5"); "auto" na alíquota de ICMS = tabela oficial (interna/interestadual/4%).
 */
final class RuleSchema
{
    /** @return array<string, array<int, mixed>> */
    public static function conditions(?string $tenantId): array
    {
        $product = Rule::exists('products', 'id')->whereNull('deleted_at');
        if ($tenantId !== null) {
            $product->where('tenant_id', $tenantId);
        }

        return [
            'operation_kind' => ['nullable', Rule::in(array_keys(FiscalOperation::KINDS))],
            'operation_id' => ['nullable', 'uuid', Rule::exists('fiscal_operations', 'id')->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId))],
            'issuer_regime' => ['nullable', Rule::in(array_keys(FiscalProfile::REGIMES))],
            'uf_origin' => ['nullable', Rule::in(Uf::all())],
            'uf_destination' => ['nullable', Rule::in(Uf::all())],
            'scope' => ['nullable', Rule::in(['state', 'interstate'])],
            'recipient_type' => ['nullable', Rule::in(['contributor', 'exempt', 'non_contributor'])],
            'final_consumer' => ['nullable', 'boolean'],
            'ncm_prefix' => ['nullable', 'regex:/^\d{2,8}$/'],
            'cest' => ['nullable', 'regex:/^\d{7}$/'],
            'product_origin' => ['nullable', 'integer', 'between:0,8'],
            'item_nature' => ['nullable', Rule::in(['resale', 'production', 'service'])],
            'municipality' => ['nullable', 'regex:/^\d{7}$/'],
            'service_code' => ['nullable', 'regex:/^\d{2}\.\d{2}$/'],
            // Regra por produto só existe na empresa (a plataforma não conhece os produtos).
            'product_id' => $tenantId === null ? ['prohibited'] : ['nullable', 'uuid', $product],
        ];
    }

    /** @return array<string, array<int, mixed>> regras de validação do resultado, prefixadas por "result." */
    public static function result(string $tax): array
    {
        $pct = ['nullable', 'numeric', 'min:0', 'max:100'];
        $rules = match ($tax) {
            'cfop' => [
                'code' => ['required', 'regex:/^[1-7]\d{3}$/', Rule::exists('fiscal_cfops', 'code')],
            ],
            'icms' => [
                // Uma regra pode atender os dois regimes: CST para o regime normal, CSOSN para Simples/MEI.
                'cst' => ['nullable', 'required_without:result.csosn', Rule::exists('fiscal_csts', 'code')->where('tax', 'icms')],
                'csosn' => ['nullable', 'required_without:result.cst', Rule::exists('fiscal_csts', 'code')->where('tax', 'csosn')],
                'rate' => ['required', function (string $attribute, mixed $value, \Closure $fail) {
                    if ($value !== 'auto' && (! is_numeric($value) || $value < 0 || $value > 100)) {
                        $fail('Alíquota: informe um percentual entre 0 e 100 ou "auto" (tabela oficial).');
                    }
                }],
                'base_reduction_pct' => $pct,
                'deferral_pct' => $pct,
                'fcp_rate' => $pct,
                'destination_rate' => $pct,      // alíquota interna do destino para DIFAL, quando diferente da modal
                'destination_fcp_rate' => $pct,  // FCP do destino no DIFAL
                'difal_base' => ['nullable', Rule::in(['single', 'double'])], // base única ou dupla (LC 190/2022); padrão por tipo de destinatário
                'exemption_reason' => ['nullable', Rule::in(['1', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '16', '90'])], // motDesICMS
            ],
            'icms_st' => [
                'mva_pct' => ['nullable', 'required_without:result.pauta_cents', 'numeric', 'min:0', 'max:1000'],
                'adjust_mva' => ['boolean'],     // MVA ajustada nas interestaduais (Conv. ICMS 142/2018, cl. 13)
                'pauta_cents' => ['nullable', 'integer', 'min:1'],
                'internal_rate' => ['required', function (string $attribute, mixed $value, \Closure $fail) {
                    if ($value !== 'auto' && (! is_numeric($value) || $value < 0 || $value > 100)) {
                        $fail('Alíquota interna do destino: percentual entre 0 e 100 ou "auto".');
                    }
                }],
                'base_reduction_pct' => $pct,
                'fcp_st_rate' => $pct,
            ],
            'ipi' => [
                'cst' => ['required', Rule::exists('fiscal_csts', 'code')->where('tax', 'ipi')],
                'rate' => ['required', 'numeric', 'min:0', 'max:400'],
                'enquadramento' => ['nullable', 'regex:/^\d{3}$/'],
            ],
            'pis_cofins' => [
                'cst' => ['required', Rule::exists('fiscal_csts', 'code')->where('tax', 'pis_cofins')],
                'pis_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                'cofins_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                'revenue_nature' => ['nullable', 'regex:/^\d{3}$/'], // natureza da receita (EFD-Contribuições) para CST 04 a 09
            ],
            'ibs_cbs' => [
                'cst' => ['required', 'regex:/^\d{3}$/'],
                'class_trib' => ['required', 'regex:/^\d{6}$/'],
                'cbs_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                'ibs_uf_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                'ibs_mun_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            ],
            'iss' => [
                'rate' => ['required', 'numeric', 'min:0', 'max:5'],      // 2% a 5% (LC 116, art. 8º e 8º-A); 0 = no DAS / não incide
                // tribISSQN da NFS-e: 1 tributável, 2 imunidade, 3 exportação, 4 não incidência.
                'taxation' => ['nullable', Rule::in(['1', '2', '3', '4'])],
                // Retenção pelo tomador: nunca, quando o tomador é PJ (lei municipal) ou sempre.
                'withholding' => ['nullable', Rule::in(['never', 'company_customer', 'always'])],
                'base_reduction_pct' => $pct,
            ],
            default => [],
        };

        return ['result' => ['required', 'array:'.implode(',', array_keys($rules))]]
            + collect($rules)->mapWithKeys(fn ($r, $k) => ["result.{$k}" => $r])->all();
    }

    /** @return array<string, array<int, mixed>> */
    public static function rule(?string $tenantId, string $tax): array
    {
        return [
            'tax' => ['required', Rule::in(array_keys(FiscalRule::TAXES))],
            'name' => ['required', 'string', 'max:150'],
            ...self::conditions($tenantId),
            ...self::result($tax),
            'valid_from' => ['required', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'legal_act' => ['nullable', 'string', 'max:300'],
            'validated' => ['boolean'],
            'active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public static function operation(): array
    {
        $cfop = ['nullable', 'regex:/^[1-7]\d{3}$/', Rule::exists('fiscal_cfops', 'code')];
        $rules = [
            'kind' => ['required', Rule::in(array_keys(FiscalOperation::KINDS))],
            'name' => ['required', 'string', 'max:120'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'purpose' => ['required', 'integer', Rule::in([1, 4])],
            'is_revenue' => ['boolean'],
            'cfops' => ['required', 'array:'.implode(',', FiscalOperation::CFOP_KEYS)],
            'cfops.resale' => ['required', 'array:state,interstate'],
            'active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
        foreach (FiscalOperation::CFOP_KEYS as $key) {
            $rules["cfops.{$key}"] ??= ['nullable', 'array:state,interstate'];
            $rules["cfops.{$key}.state"] = $cfop;
            $rules["cfops.{$key}.interstate"] = $cfop;
        }

        return $rules;
    }
}
