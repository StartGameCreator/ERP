<?php

namespace App\Modules\Fiscal\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Validações fiscais reaproveitadas pelos cadastros (filial, produto, pessoa).
 * Conferência contra tabela oficial só acontece quando a tabela foi carregada (erp:fiscal:reference);
 * sem a tabela, vale só o formato — o cadastro não trava por falta de importação.
 */
final class FiscalRules
{
    /** NCM de 8 dígitos existente e vigente na data (hoje, por padrão). */
    public static function ncm(?string $date = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($date) {
            if ($value === null || $value === '' || ! self::loaded('fiscal_ncms')) {
                return;
            }
            $on = $date ?? now()->toDateString();
            $exists = DB::table('fiscal_ncms')->where('code', $value)->where('level', 8)
                ->where('valid_from', '<=', $on)
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $on))
                ->exists();
            if (! $exists) {
                $fail('NCM não encontrado na tabela oficial vigente.');
            }
        };
    }

    /** Código IBGE do município existente e, se a UF for informada, pertencente a ela. */
    public static function municipality(?string $uf): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($uf) {
            if ($value === null || $value === '' || ! self::loaded('ibge_municipalities')) {
                return;
            }
            $found = DB::table('ibge_municipalities')->where('code', $value)->value('uf');
            if ($found === null) {
                $fail('Município (código IBGE) não encontrado.');
            } elseif ($uf !== null && $uf !== '' && $found !== $uf) {
                $fail("O município informado é de {$found}, não de {$uf}.");
            }
        };
    }

    /** Avisos (não bloqueiam) sobre a inscrição estadual. @return list<string> */
    public static function ieWarnings(?string $uf, ?string $ie): array
    {
        if ($uf === null || $ie === null || $ie === '') {
            return [];
        }
        $check = StateRegistration::check($uf, $ie);

        return $check['message'] !== null ? [$check['message']] : [];
    }

    /** IE só com dígitos (ou "ISENTO"). */
    public static function normalizeIe(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $value = trim((string) $value);

        return mb_strtoupper($value) === 'ISENTO' ? 'ISENTO' : preg_replace('/\D/', '', $value);
    }

    private static function loaded(string $table): bool
    {
        return DB::table($table)->exists();
    }
}
