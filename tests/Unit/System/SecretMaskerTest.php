<?php

namespace Tests\Unit\System;

use App\Modules\System\Support\SecretMasker;
use PHPUnit\Framework\TestCase;

class SecretMaskerTest extends TestCase
{
    public function test_mascara_credenciais_comuns(): void
    {
        $cases = [
            'password=hunter2xyz' => 'hunter2xyz',
            '"api_key":"sk-12345678abc"' => 'sk-12345678abc',
            'DB_PASSWORD: s3cr3t!' => 's3cr3t!',
            'Authorization: Bearer abcdefghijklmnop.qrs' => 'abcdefghijklmnop',
            'redis://default:minhasenha@redis:6379' => 'minhasenha',
            'APP_KEY base64:Dmjcdqthuba7esw8032gUK2NfgonCcGMGM6cE9yvCL8=' => 'Dmjcdqthuba7esw8032',
            'token 12|abcdefghijklmnopqrstuvwxyz0123456789ABCD' => 'abcdefghijklmnopqrstuvwxyz0123456789',
        ];
        foreach ($cases as $input => $secret) {
            $masked = SecretMasker::mask($input);
            $this->assertStringNotContainsString($secret, $masked, $input);
            $this->assertStringContainsString('[mascarado]', $masked, $input);
        }
    }

    public function test_preserva_texto_comum(): void
    {
        $text = 'Pedido 123 criado por ana@empresa.com em 30/11/2026';
        $this->assertSame($text, SecretMasker::mask($text));
    }
}
