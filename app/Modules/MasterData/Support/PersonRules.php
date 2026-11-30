<?php

namespace App\Modules\MasterData\Support;

use App\Modules\Fiscal\Rules\IeMatchesIndicator;
use App\Modules\Fiscal\Support\FiscalRules;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Rules\BrazilianDocument;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Validation\Rule;

/** Regras de pessoa, usadas pela API e pela importação CSV. */
final class PersonRules
{
    /** Normaliza documentos e códigos antes de validar (aceita "12.345.678/0001-90"). */
    public static function normalize(array $data): array
    {
        foreach (['document', 'zip', 'city_ibge', 'suframa'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = Br::digits($data[$key]);
            }
        }
        if (array_key_exists('state_registration', $data)) {
            $data['state_registration'] = FiscalRules::normalizeIe($data['state_registration']);
        }
        if (isset($data['state'])) {
            $data['state'] = mb_strtoupper(trim((string) $data['state']));
        }

        return $data;
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(?string $kind, ?Person $ignore = null, ?string $state = null): array
    {
        $tenantId = app(TenantContext::class)->tenantId();

        return [
            'kind' => ['required', Rule::in(['individual', 'company'])],
            'name' => ['required', 'string', 'max:200'],
            'trade_name' => ['nullable', 'string', 'max:200'],
            'document' => ['nullable', 'string', new BrazilianDocument($kind),
                Rule::unique('people', 'document')->where('tenant_id', $tenantId)->whereNull('deleted_at')->ignore($ignore?->id)],
            'state_registration' => ['nullable', 'string', 'max:20', new IeMatchesIndicator],
            'municipal_registration' => ['nullable', 'string', 'max:20'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => [Rule::in(Person::ROLES)],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'zip' => ['nullable', 'regex:/^\d{8}$/'],
            'street' => ['nullable', 'string', 'max:150'],
            'number' => ['nullable', 'string', 'max:20'],
            'complement' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'city_ibge' => ['nullable', 'regex:/^\d{7}$/', FiscalRules::municipality($state)],
            'state' => ['nullable', Rule::in(Br::UF)],
            // indIEDest da NF-e: 1 contribuinte do ICMS, 2 contribuinte isento, 9 não contribuinte.
            'ie_indicator' => ['nullable', 'integer', Rule::in([1, 2, 9])],
            'final_consumer' => ['boolean'],
            'simples_optant' => ['boolean'],
            'suframa' => ['nullable', 'regex:/^\d{8,9}$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'active' => ['boolean'],
        ];
    }
}
