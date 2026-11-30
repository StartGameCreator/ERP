<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Services\FiscalContextBuilder;
use App\Modules\Fiscal\Services\TaxCalculator;
use App\Modules\Fiscal\Services\TaxDetermination;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** "Se eu fizer esta operação com este produto, para este destinatário, nesta data: qual a tributação e por quê?" */
class SimulatorController
{
    public function __invoke(Request $request, FiscalContextBuilder $builder, TaxDetermination $taxes, TaxCalculator $calculator, TenantContext $context): JsonResponse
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
            // Opcional: com quantidade e preço, o simulador também calcula os valores (9.3).
            'quantity' => ['nullable', 'numeric', 'gt:0', 'max:9999999'],
            'unit_price_cents' => ['nullable', 'required_with:quantity', 'integer', 'min:0'],
            'discount_cents' => ['nullable', 'integer', 'min:0'],
        ]);
        $operation = FiscalOperation::query()->where('active', true)->findOrFail($data['operation_id']);
        $recipient = isset($data['destination_branch_id']) ? Branch::findOrFail($data['destination_branch_id']) : Person::findOrFail($data['person_id']);

        $fiscal = $builder->build($operation, Branch::findOrFail($data['branch_id']), Product::findOrFail($data['product_id']), $recipient, Carbon::parse($data['date'] ?? now())->startOfDay());

        $result = $taxes->determine($fiscal);
        if (isset($data['quantity']) && $result['errors'] === []) {
            $tenant = Tenant::query()->findOrFail($tenantId);
            $quantity = bcadd((string) $data['quantity'], '0', 3);
            $gross = (int) bcadd(bcmul($quantity, (string) $data['unit_price_cents'], 4), '0.5', 0);
            $result['calculation'] = $calculator->calculate($result, [
                'gross_cents' => $gross,
                'discount_cents' => min((int) ($data['discount_cents'] ?? 0), $gross),
                'quantity' => $quantity,
                'exclude_icms_from_pis_cofins' => (bool) $tenant->fiscal_exclude_icms_from_pis_cofins,
                'sn_credit_rate' => DB::table('simples_credit_rates')->where('tenant_id', $tenantId)->where('period', $fiscal->date->copy()->startOfMonth()->toDateString())->value('rate'),
            ]) + ['gross_cents' => $gross];
        }

        return ApiResponse::success($result);
    }
}
