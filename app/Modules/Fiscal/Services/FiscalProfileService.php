<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regime tributário com histórico. Um novo perfil começa no 1º dia de um mês e encerra o anterior na
 * véspera. CRT e regime de PIS/COFINS são DERIVADOS do regime (nunca digitados), para ficarem coerentes.
 */
class FiscalProfileService
{
    public function current(string $tenantId, ?Carbon $on = null): ?FiscalProfile
    {
        $date = ($on ?? now())->toDateString();

        return FiscalProfile::withoutGlobalScopes()->where('tenant_id', $tenantId)
            ->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $date))
            ->orderByDesc('valid_from')->first();
    }

    /**
     * @param  array{regime: string, valid_from: string, simples_annexes?: ?array, simples_sublimit_exceeded?: ?bool, irpj_period?: ?string, estimate_method?: ?string, main_cnae?: ?string, secondary_cnaes?: ?array, notes?: ?string}  $data
     */
    public function define(string $tenantId, array $data): FiscalProfile
    {
        $from = Carbon::parse($data['valid_from'])->startOfDay();
        if ($from->day !== 1) {
            throw ValidationException::withMessages(['valid_from' => 'O regime vale a partir do 1º dia de um mês.']);
        }
        $attributes = $this->derive($data);

        return DB::transaction(function () use ($tenantId, $from, $attributes, $data) {
            $open = FiscalProfile::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('valid_until')->lockForUpdate()->first();
            if ($open !== null) {
                if ($from->lte($open->valid_from)) {
                    throw ValidationException::withMessages(['valid_from' => 'A nova vigência deve começar depois de '.$open->valid_from->format('d/m/Y').' (início do regime atual).']);
                }
                $open->forceFill(['valid_until' => $from->copy()->subDay()->toDateString()])->save();
            }

            return FiscalProfile::create($attributes + [
                'tenant_id' => $tenantId,
                'valid_from' => $from->toDateString(),
                'main_cnae' => $data['main_cnae'] ?? null,
                'secondary_cnaes' => array_values($data['secondary_cnaes'] ?? []),
                'notes' => $data['notes'] ?? null,
                'user_id' => Auth::id(),
            ]);
        });
    }

    /** @return array<string,mixed> */
    private function derive(array $data): array
    {
        $regime = $data['regime'];

        return match ($regime) {
            'mei' => ['regime' => 'mei', 'crt' => 4, 'pis_cofins_regime' => 'mei', 'irpj_period' => 'none', 'estimate_method' => null, 'simples_annexes' => null, 'simples_sublimit_exceeded' => false],
            'simples' => $this->simples($data),
            'presumido' => ['regime' => 'presumido', 'crt' => 3, 'pis_cofins_regime' => 'cumulative', 'irpj_period' => 'quarterly', 'estimate_method' => null, 'simples_annexes' => null, 'simples_sublimit_exceeded' => false],
            'real' => $this->real($data),
            default => throw ValidationException::withMessages(['regime' => 'Regime inválido.']),
        };
    }

    private function simples(array $data): array
    {
        $annexes = array_values(array_unique($data['simples_annexes'] ?? []));
        if ($annexes === []) {
            throw ValidationException::withMessages(['simples_annexes' => 'Informe o(s) anexo(s) do Simples Nacional das atividades da empresa.']);
        }
        $exceeded = (bool) ($data['simples_sublimit_exceeded'] ?? false);

        // CRT 2 = Simples Nacional com excesso de sublimite de receita bruta (ICMS/ISS fora do DAS).
        return ['regime' => 'simples', 'crt' => $exceeded ? 2 : 1, 'pis_cofins_regime' => 'simples', 'irpj_period' => 'none', 'estimate_method' => null, 'simples_annexes' => $annexes, 'simples_sublimit_exceeded' => $exceeded];
    }

    private function real(array $data): array
    {
        $period = $data['irpj_period'] ?? null;
        if (! in_array($period, ['quarterly', 'annual_estimate'], true)) {
            throw ValidationException::withMessages(['irpj_period' => 'No Lucro Real, escolha a apuração do IRPJ/CSLL: trimestral ou anual por estimativa.']);
        }
        $method = $period === 'annual_estimate' ? ($data['estimate_method'] ?? null) : null;
        if ($period === 'annual_estimate' && ! in_array($method, ['revenue', 'balance'], true)) {
            throw ValidationException::withMessages(['estimate_method' => 'Na estimativa mensal, escolha a base: receita bruta ou balancete de suspensão/redução.']);
        }

        return ['regime' => 'real', 'crt' => 3, 'pis_cofins_regime' => 'non_cumulative', 'irpj_period' => $period, 'estimate_method' => $method, 'simples_annexes' => null, 'simples_sublimit_exceeded' => false];
    }
}
