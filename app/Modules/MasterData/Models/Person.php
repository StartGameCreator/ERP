<?php

namespace App\Modules\MasterData\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Modules\Tenants\Concerns\BelongsToTenant;
use Database\Factories\PersonFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Pessoa física ou jurídica com papéis: cliente, fornecedor, transportadora. */
#[UseFactory(PersonFactory::class)]
class Person extends Model
{
    /** @use HasFactory<PersonFactory> */
    use Auditable, BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    public const ROLES = ['customer', 'supplier', 'carrier'];

    public const ADDRESS = ['zip', 'street', 'number', 'complement', 'district', 'city', 'city_ibge', 'state'];

    protected $table = 'people';

    protected $fillable = [
        'tenant_id', 'kind', 'name', 'trade_name', 'document', 'state_registration', 'municipal_registration', 'roles',
        'email', 'phone', 'zip', 'street', 'number', 'complement', 'district', 'city', 'city_ibge', 'state', 'notes', 'active',
        'ie_indicator', 'final_consumer', 'simples_optant', 'suframa',
    ];

    protected function casts(): array
    {
        return ['roles' => 'array', 'active' => 'boolean', 'ie_indicator' => 'integer', 'final_consumer' => 'boolean', 'simples_optant' => 'boolean'];
    }
}
