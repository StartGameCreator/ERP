<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Services\FiscalContextBuilder;
use App\Modules\Fiscal\Services\TaxDetermination;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** "Se eu fizer esta operação com este produto, para este destinatário, nesta data: qual a tributação e por quê?" */
class SimulatorController
{
    public function __invoke(Request $request, FiscalContextBuilder $builder, TaxDetermination $taxes, TenantContext $context): JsonResponse
    {
        $tenantId = $context->tenantId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at');
        $data = $request->validate([
            'operation_id' => ['required', 'uuid'],
            'branch_id' => ['required', 'uuid', $own('branches')],
            'product_id' => ['required', 'uuid', $own('products')],
            'person_id' => ['nullable', 'required_without:destination_branch_id', 'uuid', $own('people')],
            'destination_branch_id' => ['nullable', 'required_without:person_id', 'uuid', $own('branches')],
            'date' => ['nullable', 'date'],
        ]);
        $operation = FiscalOperation::query()->where('active', true)->findOrFail($data['operation_id']);
        $recipient = isset($data['destination_branch_id']) ? Branch::findOrFail($data['destination_branch_id']) : Person::findOrFail($data['person_id']);

        $fiscal = $builder->build($operation, Branch::findOrFail($data['branch_id']), Product::findOrFail($data['product_id']), $recipient, Carbon::parse($data['date'] ?? now())->startOfDay());

        return ApiResponse::success($taxes->determine($fiscal));
    }
}
