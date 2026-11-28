<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Tenants\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Evento de uma nota (cancelamento, carta de correção, EPEC) com o pedido e a resposta da SEFAZ. */
class FiscalDocumentEvent extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['tenant_id', 'document_id', 'type', 'sequence', 'payload', 'request_xml', 'response_xml', 'status', 'status_code', 'status_message', 'protocol', 'user_id'];

    protected $hidden = ['request_xml', 'response_xml'];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'payload' => 'array', 'status_code' => 'integer'];
    }
}
