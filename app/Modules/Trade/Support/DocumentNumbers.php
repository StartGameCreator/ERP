<?php

namespace App\Modules\Trade\Support;

use Illuminate\Support\Facades\DB;

/** Próximo número de um tipo de documento na empresa (atômico; sem buracos em transações confirmadas). */
final class DocumentNumbers
{
    public static function next(string $tenantId, string $key): int
    {
        return (int) DB::selectOne(
            'INSERT INTO document_sequences (tenant_id, key, last_number) VALUES (?, ?, 1)
             ON CONFLICT (tenant_id, key) DO UPDATE SET last_number = document_sequences.last_number + 1
             RETURNING last_number',
            [$tenantId, $key],
        )->last_number;
    }
}
