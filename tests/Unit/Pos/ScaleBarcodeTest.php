<?php

namespace Tests\Unit\Pos;

use App\Modules\Pos\Support\ScaleBarcode;
use PHPUnit\Framework\TestCase;

/** Etiqueta de balança EAN-13: código nas posições 2–7, valor nas 8–12, dígito verificador conferido. */
class ScaleBarcodeTest extends TestCase
{
    private function ean(string $twelve): string
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $twelve[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return $twelve.((10 - $sum % 10) % 10);
    }

    public function test_le_codigo_e_preco_ou_peso(): void
    {
        $label = $this->ean('201234002385'); // código 01234, valor 02385

        $this->assertSame(['code' => '1234', 'price_cents' => 2385, 'weight_grams' => null], ScaleBarcode::parse($label, '2', 5, 'price'));
        $this->assertSame(['code' => '1234', 'price_cents' => null, 'weight_grams' => 2385], ScaleBarcode::parse($label, '2', 5, 'weight'));
        $this->assertSame('123', ScaleBarcode::parse($label, '2', 4, 'price')['code']); // só os 4 primeiros dígitos contam
    }

    public function test_recusa_o_que_nao_e_etiqueta_valida(): void
    {
        $label = $this->ean('201234002385');

        $this->assertNull(ScaleBarcode::parse(substr($label, 0, 12).(((int) $label[12] + 1) % 10), '2', 5, 'price'), 'dígito verificador errado');
        $this->assertNull(ScaleBarcode::parse($this->ean('789123400238'), '2', 5, 'price'), 'código de barras comum (não começa com 2)');
        $this->assertNull(ScaleBarcode::parse('2012340', '2', 5, 'price'));
        $this->assertNull(ScaleBarcode::parse($this->ean('201234000000'), '2', 5, 'price'), 'valor zerado');
    }
}
