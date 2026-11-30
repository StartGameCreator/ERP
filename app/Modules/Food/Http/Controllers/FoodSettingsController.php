<?php

namespace App\Modules\Food\Http\Controllers;

use App\Modules\Food\Models\FoodTable;
use App\Modules\Food\Models\Modifier;
use App\Modules\Food\Models\ModifierGroup;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Configuração do restaurante: mesas por filial, taxa de serviço e opções/adicionais de cada produto. */
class FoodSettingsController
{
    public function __construct(private TenantContext $context) {}

    public function tables(Request $request): JsonResponse
    {
        $branchId = $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];

        return ApiResponse::success(FoodTable::query()->where('branch_id', $branchId)->orderBy('number')->get(['id', 'number', 'name', 'seats', 'active'])->all());
    }

    /** Cria mesas em lote (de N a M) ou uma mesa; número repetido na filial é recusado. */
    public function storeTables(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $this->context->tenantId())],
            'from' => ['required', 'integer', 'between:1,9999'], 'to' => ['nullable', 'integer', 'gte:from', 'lte:9999'],
            'seats' => ['nullable', 'integer', 'between:1,50'], 'name' => ['nullable', 'string', 'max:40'],
        ], ['to.gte' => 'O número final deve ser maior ou igual ao inicial.']);
        $to = $data['to'] ?? $data['from'];
        if ($to - $data['from'] > 200) {
            return ApiResponse::error('VALIDATION_ERROR', 'Crie no máximo 200 mesas por vez.', 422, ['to' => ['Crie no máximo 200 mesas por vez.']]);
        }
        $existing = FoodTable::query()->where('branch_id', $data['branch_id'])->whereBetween('number', [$data['from'], $to])->pluck('number')->all();
        DB::transaction(function () use ($data, $to, $existing) {
            foreach (range($data['from'], $to) as $n) {
                if (! in_array($n, $existing, true)) {
                    FoodTable::create(['tenant_id' => $this->context->tenantId(), 'branch_id' => $data['branch_id'], 'number' => $n,
                        'name' => $data['from'] === $to ? ($data['name'] ?? null) : null, 'seats' => $data['seats'] ?? 4, 'active' => true]);
                }
            }
        });

        return ApiResponse::success(FoodTable::query()->where('branch_id', $data['branch_id'])->orderBy('number')->get(['id', 'number', 'name', 'seats', 'active'])->all(), 201);
    }

    public function updateTable(Request $request, string $id): JsonResponse
    {
        $table = FoodTable::query()->findOrFail($id);
        $table->update($request->validate(['name' => ['nullable', 'string', 'max:40'], 'seats' => ['sometimes', 'integer', 'between:1,50'], 'active' => ['sometimes', 'boolean']]));

        return ApiResponse::success($table->only(['id', 'number', 'name', 'seats', 'active']));
    }

    public function serviceFee(Request $request): JsonResponse
    {
        $pct = $request->validate(['service_fee_pct' => ['required', 'numeric', 'between:0,30']])['service_fee_pct'];
        Tenant::query()->findOrFail($this->context->tenantId())->forceFill(['food_service_fee_pct' => $pct])->save();

        return ApiResponse::success(['service_fee_pct' => number_format((float) $pct, 2, '.', '')]);
    }

    public function deliveryFee(Request $request): JsonResponse
    {
        $cents = (int) $request->validate(['delivery_fee_cents' => ['required', 'integer', 'min:0', 'max:100000']])['delivery_fee_cents'];
        Tenant::query()->findOrFail($this->context->tenantId())->forceFill(['food_delivery_fee_cents' => $cents])->save();

        return ApiResponse::success(['delivery_fee_cents' => $cents]);
    }

    public function modifiers(string $productId): JsonResponse
    {
        return ApiResponse::success($this->groups($productId));
    }

    /**
     * Substitui os grupos de opções do produto pelo enviado (o mais simples para a tela editar tudo de uma vez).
     * Opções e grupos que já estão em comandas ficam registrados nos itens (as comandas guardam nome e preço).
     */
    public function saveModifiers(Request $request, string $productId): JsonResponse
    {
        $data = $request->validate([
            'groups' => ['present', 'array', 'max:20'],
            'groups.*.name' => ['required', 'string', 'max:80'],
            'groups.*.min_choices' => ['required', 'integer', 'between:0,20'],
            'groups.*.max_choices' => ['required', 'integer', 'between:1,20', 'gte:groups.*.min_choices'],
            'groups.*.options' => ['required', 'array', 'min:1', 'max:50'],
            'groups.*.options.*.name' => ['required', 'string', 'max:80'],
            'groups.*.options.*.price_cents' => ['required', 'integer', 'min:0', 'max:9999999'],
        ], ['groups.*.max_choices.gte' => 'O máximo de escolhas não pode ser menor que o mínimo.']);
        $product = Product::query()->findOrFail($productId);
        DB::transaction(function () use ($product, $data) {
            ModifierGroup::query()->where('product_id', $product->id)->get()->each->delete();
            foreach ($data['groups'] as $g => $group) {
                $model = ModifierGroup::create(['tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'name' => $group['name'],
                    'min_choices' => $group['min_choices'], 'max_choices' => $group['max_choices'], 'position' => $g]);
                foreach ($group['options'] as $o => $option) {
                    Modifier::create(['tenant_id' => $product->tenant_id, 'group_id' => $model->id, 'name' => $option['name'], 'price_cents' => $option['price_cents'], 'position' => $o, 'active' => true]);
                }
            }
        });

        return ApiResponse::success($this->groups($product->id));
    }

    /** @return list<array<string, mixed>> */
    private function groups(string $productId): array
    {
        return ModifierGroup::query()->with('modifiers')->where('product_id', $productId)->orderBy('position')->get()
            ->map(fn (ModifierGroup $g) => $g->only(['id', 'name', 'min_choices', 'max_choices'])
                + ['options' => $g->modifiers->where('active', true)->values()->map(fn (Modifier $m) => $m->only(['id', 'name', 'price_cents']))->all()])->all();
    }
}
