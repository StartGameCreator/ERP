<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Support\Uf;
use Illuminate\Support\Facades\DB;

/** Semeia as tabelas de referência escritas à mão (CST, CFOP, alíquotas de ICMS). Idempotente. */
class ReferenceSeeder
{
    /** @return array<string,int> quantidades por tabela */
    public function run(): array
    {
        $data = require app_path('Modules/Fiscal/Data/reference.php');

        return DB::transaction(function () use ($data) {
            $counts = ['csts' => 0, 'cfops' => 0, 'icms_rates' => 0];

            foreach ($data['csts'] as $tax => $codes) {
                foreach ($codes as $code => $value) {
                    [$description, $direction] = is_array($value) ? $value : [$value, 'out'];
                    DB::table('fiscal_csts')->updateOrInsert(['tax' => $tax, 'code' => (string) $code], ['description' => $description, 'direction' => $direction]);
                    $counts['csts']++;
                }
            }

            foreach ($data['cfops'] as $code => $description) {
                $first = (int) substr((string) $code, 0, 1);
                DB::table('fiscal_cfops')->updateOrInsert(['code' => (string) $code], [
                    'description' => $description,
                    'direction' => $first <= 3 ? 'in' : 'out',
                    'scope' => match ($first) {
                        1, 5 => 'state', 2, 6 => 'interstate', default => 'foreign'
                    },
                    'legal_act' => 'Convênio s/nº de 15/12/1970 – Anexo CFOP (Ajuste SINIEF 07/01)',
                ]);
                $counts['cfops']++;
            }

            // Interestaduais (todas as combinações de UF): regra geral e importados 4%.
            foreach (Uf::all() as $origin) {
                foreach (Uf::all() as $destination) {
                    if ($origin === $destination) {
                        continue;
                    }
                    $this->rate('interstate', $origin, $destination, Uf::interstateRate($origin, $destination), '1989-06-01', 'Resolução do Senado Federal nº 22/1989', true);
                    $this->rate('interstate_imported', $origin, $destination, '4.0000', '2013-01-01', 'Resolução do Senado Federal nº 13/2012 (origens 1, 2, 3 e 8)', true);
                    $counts['icms_rates'] += 2;
                }
            }

            foreach ($data['internal_modal'] as $row) {
                $this->rate('internal_modal', $row['uf'], null, $row['rate'], $row['valid_from'], $row['legal_act'], false, 'Conferir com o contador antes de usar em produção.');
                $counts['icms_rates']++;
            }

            DB::table('fiscal_reference_imports')->insert(['dataset' => 'reference_seed', 'source' => 'app/Modules/Fiscal/Data/reference.php', 'rows' => array_sum($counts), 'imported_at' => now()]);

            return $counts;
        });
    }

    /** Insere a alíquota se ainda não existe para a mesma chave e vigência (não sobrescreve validações do contador). */
    private function rate(string $kind, string $origin, ?string $destination, string $rate, string $from, string $act, bool $validated, ?string $notes = null): void
    {
        $exists = DB::table('fiscal_icms_rates')->where('kind', $kind)->where('uf_origin', $origin)
            ->where(fn ($q) => $destination === null ? $q->whereNull('uf_destination') : $q->where('uf_destination', $destination))
            ->where('valid_from', $from)->exists();
        if (! $exists) {
            DB::table('fiscal_icms_rates')->insert([
                'kind' => $kind, 'uf_origin' => $origin, 'uf_destination' => $destination, 'rate' => $rate,
                'valid_from' => $from, 'legal_act' => $act, 'validated' => $validated, 'notes' => $notes,
            ]);
        }
    }
}
