<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\Fiscal\Support\FiscalContext;
use Illuminate\Support\Collection;

/**
 * Escolhe, para um tributo, a regra aplicável ao contexto.
 *
 * 1. Candidatas: ativas, vigentes na data, da plataforma ou da empresa emitente, cujas condições preenchidas
 *    coincidem com o contexto (condição nula = qualquer valor; NCM por prefixo).
 * 2. Regra da EMPRESA vence regra da PLATAFORMA.
 * 3. No mesmo nível vence a mais específica. Os pesos são potências de 2 ordenadas
 *    (produto > NCM mais longo > CEST > natureza da operação > origem > natureza do item > UFs > âmbito >
 *    tipo do destinatário > consumidor final > regime), então cada combinação de condições tem pontuação
 *    única e uma condição mais forte sempre supera qualquer soma das mais fracas.
 * 4. Duas candidatas com a mesma pontuação = conflito de configuração: nada é escolhido em silêncio.
 */
class RuleResolver
{
    private const WEIGHTS = [
        'issuer_regime' => 1, 'final_consumer' => 2, 'recipient_type' => 4, 'scope' => 8, 'uf_origin' => 16, 'uf_destination' => 32,
        'item_nature' => 64, 'product_origin' => 128, 'operation_kind' => 256, 'operation_id' => 512, 'cest' => 1024,
    ];

    private const NCM_DIGIT = 2048;      // por dígito do prefixo de NCM (2 a 8 dígitos → 4.096 a 16.384)

    /** ISS: item da LC 116 vence município, que vence qualquer condição de mercadoria. */
    private const MUNICIPALITY = 1 << 15;

    private const SERVICE_CODE = 1 << 16;

    private const PRODUCT = 1 << 20;

    /**
     * @return array{rule: ?FiscalRule, score: ?int, candidates: int, conflict: ?list<array{id: string, name: string}>, matched: list<string>}
     */
    public function resolve(string $tax, FiscalContext $context): array
    {
        $ranked = $this->candidates($tax, $context)
            ->map(fn (FiscalRule $rule) => ['rule' => $rule, 'level' => $rule->tenant_id === null ? 0 : 1, 'score' => self::score($rule)])
            ->sortBy([['level', 'desc'], ['score', 'desc']])->values();

        $best = $ranked->first();
        if ($best === null) {
            return ['rule' => null, 'score' => null, 'candidates' => 0, 'conflict' => null, 'matched' => []];
        }
        $tied = $ranked->filter(fn ($r) => $r['level'] === $best['level'] && $r['score'] === $best['score']);
        if ($tied->count() > 1) {
            return [
                'rule' => null, 'score' => $best['score'], 'candidates' => $ranked->count(),
                'conflict' => $tied->map(fn ($r) => ['id' => $r['rule']->id, 'name' => $r['rule']->name])->values()->all(),
                'matched' => [],
            ];
        }

        return ['rule' => $best['rule'], 'score' => $best['score'], 'candidates' => $ranked->count(), 'conflict' => null, 'matched' => self::matched($best['rule'])];
    }

    /** @return Collection<int, FiscalRule> */
    private function candidates(string $tax, FiscalContext $context): Collection
    {
        $date = $context->date->toDateString();
        $query = FiscalRule::withoutGlobalScopes()
            ->where('tax', $tax)->where('active', true)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $context->tenantId))
            ->where('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $date));

        foreach ($context->conditionValues() as $column => $value) {
            $query->where(fn ($q) => $value === null ? $q->whereNull($column) : $q->whereNull($column)->orWhere($column, $value));
        }
        // NCM: a regra vale para o NCM que COMEÇA com o prefixo dela.
        $query->where(fn ($q) => $context->ncm === null
            ? $q->whereNull('ncm_prefix')
            : $q->whereNull('ncm_prefix')->orWhereRaw('? LIKE ncm_prefix || \'%\'', [$context->ncm]));

        return $query->get();
    }

    public static function score(FiscalRule $rule): int
    {
        $score = 0;
        foreach (self::WEIGHTS as $column => $weight) {
            if ($rule->getAttribute($column) !== null) {
                $score += $weight;
            }
        }
        if ($rule->ncm_prefix !== null) {
            $score += strlen($rule->ncm_prefix) * self::NCM_DIGIT;
        }
        if ($rule->municipality !== null) {
            $score += self::MUNICIPALITY;
        }
        if ($rule->service_code !== null) {
            $score += self::SERVICE_CODE;
        }
        if ($rule->product_id !== null) {
            $score += self::PRODUCT;
        }

        return $score;
    }

    /** @return list<string> condições preenchidas da regra (o "porquê" da escolha) */
    private static function matched(FiscalRule $rule): array
    {
        return array_values(array_filter(FiscalRule::CONDITIONS, fn ($c) => $rule->getAttribute($c) !== null));
    }
}
