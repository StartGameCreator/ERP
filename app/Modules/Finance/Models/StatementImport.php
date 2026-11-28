<?php

namespace App\Modules\Finance\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Extrato bancário importado (OFX). */
class StatementImport extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'account_id', 'file_name', 'period_start', 'period_end', 'lines_count', 'user_id'];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date', 'lines_count' => 'integer'];
    }
}
