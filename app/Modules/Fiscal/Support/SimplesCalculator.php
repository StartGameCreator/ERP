<?php

namespace App\Modules\Fiscal\Support;

/**
 * Cálculo do DAS do Simples Nacional (puro, sem banco).
 *
 * 1. RBT12 (receita bruta dos 12 meses anteriores) define a faixa de cada anexo.
 * 2. Alíquota efetiva = (RBT12 × alíquota nominal − parcela a deduzir) ÷ RBT12 (LC 123/2006, art. 18, §1º-A).
 *    Sem receita anterior (RBT12 = 0), vale a nominal da 1ª faixa.
 * 3. DAS do anexo = receita do mês × alíquota efetiva. Receita com ICMS já retido por substituição tributária paga
 *    o DAS sem a parcela do ICMS (segregação — art. 18, §4º-A).
 * 4. Serviços: Anexo IV se a atividade for do IV; senão fator "r" (folha 12 meses ÷ RBT12) ≥ 28% → III, abaixo → V.
 * 5. Avisos: RBT12 acima de R$ 3,6 milhões (ICMS/ISS fora do DAS) e acima de R$ 4,8 milhões (exclusão do Simples).
 */
final class SimplesCalculator
{
    /** @var array<string, mixed> */
    private array $table;

    public function __construct(?array $table = null)
    {
        $this->table = $table ?? require app_path('Modules/Fiscal/Data/simples.php');
    }

    /**
     * Anexo dos serviços pelo enquadramento da empresa e pelo fator "r".
     *
     * @param  list<string>  $annexes  anexos informados no perfil fiscal
     * @return array{annex: string, r_factor: ?string}
     */
    public function serviceAnnex(array $annexes, int $payroll12Cents, int $rbt12Cents): array
    {
        if (in_array('IV', $annexes, true)) {
            return ['annex' => 'IV', 'r_factor' => null];
        }
        $r = $rbt12Cents > 0 ? bcdiv((string) $payroll12Cents, (string) $rbt12Cents, 6) : null;
        if (in_array('V', $annexes, true) || in_array('III', $annexes, true)) {
            $annex = $r !== null && bccomp($r, $this->table['r_factor_threshold'], 6) >= 0 ? 'III' : 'V';
            // Só III informado e sem folha: mantém III (o contador confere o fator "r").
            if (! in_array('V', $annexes, true)) {
                $annex = 'III';
            }

            return ['annex' => $annex, 'r_factor' => $r];
        }

        return ['annex' => 'III', 'r_factor' => $r];
    }

    /**
     * @param  list<array{annex: string, cents: int, st_substituted_cents?: int}>  $revenues  receitas do mês por anexo
     * @return array{rbt12_cents: int, annexes: list<array<string, mixed>>, das_cents: int, revenue_cents: int, warnings: list<string>}
     */
    public function compute(int $rbt12Cents, array $revenues): array
    {
        $warnings = [];
        if ($rbt12Cents > $this->table['limit_cents']) {
            $warnings[] = 'RBT12 acima de R$ 4,8 milhões: a empresa deve ser excluída do Simples Nacional (LC 123/2006, art. 30). Procure o contador.';
        } elseif ($rbt12Cents > $this->table['sublimit_cents']) {
            $warnings[] = 'RBT12 acima do sublimite de R$ 3,6 milhões: ICMS e ISS são recolhidos fora do DAS, pelas regras normais.';
        }

        $byAnnex = [];
        foreach ($revenues as $r) {
            $key = $r['annex'];
            $byAnnex[$key]['cents'] = ($byAnnex[$key]['cents'] ?? 0) + $r['cents'];
            $byAnnex[$key]['st'] = ($byAnnex[$key]['st'] ?? 0) + ($r['st_substituted_cents'] ?? 0);
        }

        $lines = [];
        $total = 0;
        foreach ($byAnnex as $annex => $values) {
            $bracketIndex = $this->bracketIndex($annex, $rbt12Cents);
            $bracket = $this->table['annexes'][$annex]['brackets'][$bracketIndex];
            $effective = $this->effectiveRate($bracket, $rbt12Cents); // em %
            $icmsShare = $bracket['split']['icms'] ?? '0';
            $normal = $values['cents'] - $values['st'];
            $dasNormal = self::pct($normal, $effective);
            // Na parcela com ST, tira a fatia do ICMS da alíquota efetiva.
            $stRate = bcmul($effective, bcsub('1', bcdiv($icmsShare, '100', 10), 10), 10);
            $dasSt = self::pct($values['st'], $stRate);
            $das = $dasNormal + $dasSt;
            $total += $das;
            $lines[] = [
                'annex' => $annex, 'annex_name' => $this->table['annexes'][$annex]['name'], 'bracket' => $bracketIndex + 1,
                'nominal_rate' => $bracket['rate'], 'deduction_cents' => $bracket['deduction_cents'],
                'effective_rate' => bcadd($effective, '0', 6), 'revenue_cents' => $values['cents'], 'st_substituted_cents' => $values['st'],
                'das_cents' => $das, 'split' => self::split($dasNormal, $bracket['split']),
            ];
        }

        return ['rbt12_cents' => $rbt12Cents, 'annexes' => $lines, 'das_cents' => $total, 'revenue_cents' => array_sum(array_column($lines, 'revenue_cents')), 'warnings' => $warnings];
    }

    private function bracketIndex(string $annex, int $rbt12Cents): int
    {
        foreach ($this->table['annexes'][$annex]['brackets'] as $i => $bracket) {
            if ($rbt12Cents <= $bracket['limit_cents']) {
                return $i;
            }
        }

        return 5; // acima do teto: última faixa (com aviso de exclusão)
    }

    /** @param  array<string, mixed>  $bracket */
    private function effectiveRate(array $bracket, int $rbt12Cents): string
    {
        if ($rbt12Cents === 0) {
            return $bracket['rate'];
        }
        $gross = bcmul((string) $rbt12Cents, bcdiv($bracket['rate'], '100', 10), 10);

        return bcmul(bcdiv(bcsub($gross, (string) $bracket['deduction_cents'], 10), (string) $rbt12Cents, 10), '100', 10);
    }

    /** Partilha do DAS entre os tributos (informativa). @return array<string, int> */
    private static function split(int $cents, array $shares): array
    {
        $out = [];
        foreach ($shares as $tax => $share) {
            $out[$tax] = self::pct($cents, $share);
        }

        return $out;
    }

    private static function pct(int $cents, string $rate): int
    {
        return (int) bcadd(bcdiv(bcmul((string) $cents, $rate, 10), '100', 10), '0.5', 0);
    }
}
