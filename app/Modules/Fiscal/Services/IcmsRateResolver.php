<?php

namespace App\Modules\Fiscal\Services;

use App\Modules\Fiscal\Support\Uf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alíquota de ICMS vigente numa data: interna (mesma UF) ou interestadual (com os 4% de importados).
 * Devolve também a fonte legal e se a alíquota já foi validada pelo contador.
 */
class IcmsRateResolver
{
    /** @return array{rate: string, kind: string, legal_act: string, validated: bool}|null */
    public function resolve(string $origin, string $destination, Carbon $date, int $productOrigin = 0): ?array
    {
        if ($origin === $destination) {
            return $this->find('internal_modal', $origin, null, $date);
        }
        if (in_array($productOrigin, Uf::IMPORTED_ORIGINS, true)) {
            return $this->find('interstate_imported', $origin, $destination, $date) ?? $this->find('interstate', $origin, $destination, $date);
        }

        return $this->find('interstate', $origin, $destination, $date);
    }

    /** @return array{rate: string, kind: string, legal_act: string, validated: bool}|null */
    private function find(string $kind, string $origin, ?string $destination, Carbon $date): ?array
    {
        $row = DB::table('fiscal_icms_rates')->where('kind', $kind)->where('uf_origin', $origin)
            ->where(fn ($q) => $destination === null ? $q->whereNull('uf_destination') : $q->where('uf_destination', $destination))
            ->where('valid_from', '<=', $date->toDateString())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $date->toDateString()))
            ->orderByDesc('valid_from')->first();

        return $row ? ['rate' => (string) $row->rate, 'kind' => $row->kind, 'legal_act' => $row->legal_act, 'validated' => (bool) $row->validated] : null;
    }
}
