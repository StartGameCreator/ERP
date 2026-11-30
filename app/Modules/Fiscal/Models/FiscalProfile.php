<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Perfil fiscal da empresa num período (o regime tem histórico; o passado não é reescrito). */
class FiscalProfile extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected $table = 'tenant_fiscal_profiles';

    public const REGIMES = ['mei' => 'MEI', 'simples' => 'Simples Nacional (ME/EPP)', 'presumido' => 'Lucro Presumido', 'real' => 'Lucro Real'];

    protected $fillable = [
        'tenant_id', 'valid_from', 'valid_until', 'regime', 'crt', 'pis_cofins_regime', 'irpj_period', 'estimate_method',
        'simples_annexes', 'simples_sublimit_exceeded', 'main_cnae', 'secondary_cnaes', 'notes', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date', 'valid_until' => 'date', 'crt' => 'integer', 'simples_annexes' => 'array',
            'simples_sublimit_exceeded' => 'boolean', 'secondary_cnaes' => 'array',
        ];
    }
}
