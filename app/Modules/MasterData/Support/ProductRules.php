<?php

namespace App\Modules\MasterData\Support;

use App\Modules\Fiscal\Support\FiscalRules;
use App\Modules\MasterData\Models\Product;
use App\Modules\MasterData\Rules\Gtin;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

/** Regras de produto/serviço, usadas pela API e pela importação CSV. */
final class ProductRules
{
    public static function normalize(array $data): array
    {
        foreach (['barcode', 'ncm', 'cest', 'ex_tipi', 'class_trib'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = Br::digits($data[$key]);
            }
        }
        if (isset($data['code'])) {
            $data['code'] = trim((string) $data['code']);
        }

        return $data;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(?Product $ignore = null): array
    {
        $tenantId = app(TenantContext::class)->tenantId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('tenant_id', $tenantId);

        return [
            'type' => ['required', Rule::in(['product', 'service'])],
            'code' => ['required', 'string', 'max:40', 'regex:/^[\w.\-\/]+$/u',
                // Código único na empresa, sem diferenciar maiúsculas.
                function (string $attribute, mixed $value, \Closure $fail) use ($tenantId, $ignore) {
                    $taken = Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')
                        ->whereRaw('lower(code) = ?', [mb_strtolower((string) $value)])
                        ->when($ignore, fn ($q) => $q->whereKeyNot($ignore->id))->exists();
                    if ($taken) {
                        $fail('Já existe um item com este código.');
                    }
                }],
            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'unit_id' => ['required', 'uuid', $own('units')],
            'category_id' => ['nullable', 'uuid', $own('categories')],
            'barcode' => ['nullable', new Gtin,
                Rule::unique('products', 'barcode')->where(fn (Builder $q) => $q->where('tenant_id', $tenantId)->whereNull('deleted_at'))->ignore($ignore?->id)],
            'ncm' => ['nullable', 'regex:/^\d{8}$/', FiscalRules::ncm()],
            'ex_tipi' => ['nullable', 'regex:/^\d{1,3}$/'],
            'sped_item_type' => ['nullable', Rule::in(['00', '01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '99'])],
            'class_trib' => ['nullable', 'regex:/^\d{6}$/'],
            'cest' => ['nullable', 'regex:/^\d{7}$/'],
            'origin' => ['nullable', 'integer', 'between:0,8'],
            // Serviço (NFS-e): item da LC 116, código de tributação nacional, NBS e retenções federais.
            'service_code' => ['nullable', 'prohibited_unless:type,service', 'regex:/^\d{2}\.\d{2}$/'],
            'national_tax_code' => ['nullable', 'prohibited_unless:type,service', 'regex:/^\d{6}$/'],
            'nbs' => ['nullable', 'prohibited_unless:type,service', 'regex:/^\d{9}$/'],
            'federal_retentions' => ['nullable', 'prohibited_unless:type,service', 'array', function (string $attribute, mixed $value, \Closure $fail) {
                if (in_array('irrf_1_5', (array) $value, true) && in_array('irrf_1', (array) $value, true)) {
                    $fail('Escolha só uma alíquota de IRRF (1,5% ou 1%).');
                }
            }],
            'federal_retentions.*' => ['string', 'distinct', Rule::in(['pis_cofins_csll', 'irrf_1_5', 'irrf_1', 'inss'])],
            'kitchen_station' => ['nullable', 'string', 'max:20'], // Food: onde é preparado (cozinha, bar…)
            'cost_cents' => ['nullable', 'integer', 'min:0'],
            'price_cents' => ['required', 'integer', 'min:0'],
            'active' => ['boolean'],
        ];
    }
}
