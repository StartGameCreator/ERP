<?php

namespace App\Modules\Pos\Support;

/**
 * Etiqueta de balança (EAN-13 de uso interno), posições 1 a 13:
 *   1      prefixo (padrão "2")
 *   2–7    código do produto: os N primeiros dígitos (configurável, 4 a 6); o restante é preenchimento
 *   8–12   valor (5 dígitos): preço total em centavos (modo "price") ou peso em gramas (modo "weight")
 *   13     dígito verificador
 * Ex. (código de 5 dígitos, modo preço): 2 01234 0 01590 D → produto 1234, R$ 15,90.
 */
final class ScaleBarcode
{
    /** @return ?array{code: string, price_cents: ?int, weight_grams: ?int} nulo se não for etiqueta de balança válida */
    public static function parse(string $barcode, string $prefix, int $codeDigits, string $mode): ?array
    {
        if (! preg_match('/^\d{13}$/', $barcode) || $barcode[0] !== $prefix || ! self::validEan13($barcode)) {
            return null;
        }
        $code = ltrim(substr($barcode, 1, $codeDigits), '0');
        $value = (int) substr($barcode, 7, 5);
        if ($code === '' || $value === 0) {
            return null;
        }

        return ['code' => $code, 'price_cents' => $mode === 'price' ? $value : null, 'weight_grams' => $mode === 'weight' ? $value : null];
    }

    public static function validEan13(string $barcode): bool
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $barcode[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) $barcode[12];
    }
}
