<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Models\FiscalRule;
use Illuminate\Support\Facades\DB;

/**
 * Semeia as naturezas de operação e as regras-base da plataforma (GO e DF) de Data/rules.php.
 * Idempotente e conservador: o que já existe (mesma natureza / mesma chave) NÃO é sobrescrito, para não
 * desfazer ajustes feitos pela plataforma ou a conferência do contador.
 */
class PlatformRulesSeeder
{
    private const DEFAULT_FROM = '2024-01-01';

    /** @return array{operations: int, rules: int} quantidades criadas agora */
    public function run(): array
    {
        $data = require app_path('Modules/Fiscal/Data/rules.php');

        return DB::transaction(function () use ($data) {
            $created = ['operations' => 0, 'rules' => 0];
            foreach ($data['operations'] as $kind => $operation) {
                $exists = FiscalOperation::withoutGlobalScopes()->whereNull('tenant_id')->where('kind', $kind)->exists();
                if (! $exists) {
                    FiscalOperation::withoutGlobalScopes()->create(['tenant_id' => null, 'kind' => $kind] + $operation);
                    $created['operations']++;
                }
            }

            foreach ($data['icms_ufs'] as $uf) {
                foreach ($data['icms_by_uf'] as $rule) {
                    $created['rules'] += $this->rule("icms.{$uf}.{$rule['key']}", 'icms', ['uf_origin' => $uf, 'name' => "{$rule['name']} ({$uf})"] + $rule);
                }
            }
            foreach ($data['pis_cofins'] as $rule) {
                $created['rules'] += $this->rule("pis_cofins.{$rule['key']}", 'pis_cofins', $rule);
            }
            foreach ($data['iss'] as $rule) {
                $created['rules'] += $this->rule("iss.{$rule['key']}", 'iss', $rule);
            }
            foreach ($data['ibs_cbs'] as $rule) {
                $created['rules'] += $this->rule("ibs_cbs.{$rule['key']}", 'ibs_cbs', $rule + $data['ibs_cbs_2026']);
            }

            return $created;
        });
    }

    /** @param  array<string, mixed>  $rule */
    private function rule(string $seedKey, string $tax, array $rule): int
    {
        if (FiscalRule::withoutGlobalScopes()->where('seed_key', $seedKey)->exists()) {
            return 0;
        }
        FiscalRule::withoutGlobalScopes()->create([
            'tenant_id' => null,
            'tax' => $tax,
            'seed_key' => $seedKey,
            'valid_from' => $rule['valid_from'] ?? self::DEFAULT_FROM,
            'validated' => false,
        ] + array_intersect_key($rule, array_flip([...FiscalRule::CONDITIONS, 'name', 'result', 'valid_until', 'legal_act', 'notes'])));

        return 1;
    }
}
