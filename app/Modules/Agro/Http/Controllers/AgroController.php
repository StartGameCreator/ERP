<?php

namespace App\Modules\Agro\Http\Controllers;

use App\Modules\Agro\Models\Farm;
use App\Modules\Agro\Models\Field;
use App\Modules\Agro\Models\Operation;
use App\Modules\Agro\Models\OperationInput;
use App\Modules\Agro\Models\Planting;
use App\Modules\Agro\Models\Season;
use App\Modules\Agro\Services\AgroService;
use App\Modules\MasterData\Models\Product;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Agro: fazendas e talhões, safras, plantios, caderno de campo e resultado da safra. */
class AgroController
{
    public function __construct(private AgroService $agro, private TenantContext $context) {}

    public function farms(): JsonResponse
    {
        return ApiResponse::success(Farm::query()->with('fields')->orderBy('name')->get()->map(fn (Farm $f) => self::farm($f))->all());
    }

    public function storeFarm(Request $request): JsonResponse
    {
        $data = $this->farmData($request, true);
        Branch::query()->findOrFail($data['branch_id']);
        $farm = Farm::create($data + ['tenant_id' => $this->context->tenantId()]);

        return ApiResponse::success(self::farm($farm->load('fields')), 201);
    }

    public function updateFarm(Request $request, string $id): JsonResponse
    {
        $farm = Farm::query()->findOrFail($id);
        $farm->fill($this->farmData($request, false))->save();

        return ApiResponse::success(self::farm($farm->load('fields')));
    }

    public function storeField(Request $request, string $id): JsonResponse
    {
        $farm = Farm::query()->findOrFail($id);
        $data = $request->validate(['name' => ['required', 'string', 'max:60', Rule::unique('agro_fields', 'name')->where('farm_id', $farm->id)], 'area_ha' => ['required', 'numeric', 'gt:0', 'max:9999999']],
            ['name.unique' => 'Já existe um talhão com este nome na fazenda.']);
        Field::create($data + ['tenant_id' => $farm->tenant_id, 'farm_id' => $farm->id]);

        return ApiResponse::success(self::farm($farm->load('fields')), 201);
    }

    public function updateField(Request $request, string $fieldId): JsonResponse
    {
        $field = Field::query()->findOrFail($fieldId);
        $field->fill($request->validate(['name' => ['sometimes', 'string', 'max:60'], 'area_ha' => ['sometimes', 'numeric', 'gt:0'], 'active' => ['sometimes', 'boolean']]))->save();

        return ApiResponse::success(self::farm(Farm::query()->with('fields')->findOrFail($field->farm_id)));
    }

    /** Produtos com estoque (insumos e o que se colhe), por nome ou código, com unidade, custo e saldo na filial da fazenda. */
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'farm_id' => ['nullable', 'uuid']]);
        $q = trim((string) ($data['q'] ?? ''));
        $branchId = isset($data['farm_id']) ? Farm::query()->whereKey($data['farm_id'])->value('branch_id') : null;
        $products = Product::query()->with('unit')->where('active', true)->where('type', 'product')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')->orWhereRaw('lower(code) = ?', [mb_strtolower($q)])))
            ->orderBy('name')->limit(30)->get();
        $stock = $branchId ? DB::table('stock_balances')->where('branch_id', $branchId)->whereIn('product_id', $products->pluck('id'))->pluck('quantity', 'product_id') : collect();

        return ApiResponse::success($products->map(fn (Product $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'unit' => $p->unit?->code,
            'cost_cents' => (int) $p->cost_cents, 'stock' => isset($stock[$p->id]) ? (string) $stock[$p->id] : null])->all());
    }

    public function seasons(Request $request): JsonResponse
    {
        $farmId = $request->validate(['farm_id' => ['nullable', 'uuid']])['farm_id'] ?? null;
        $seasons = Season::query()->when($farmId, fn ($q) => $q->where('farm_id', $farmId))->orderByDesc('starts_on')->get();

        return ApiResponse::success($seasons->map(fn (Season $s) => self::season($s) + ['summary' => array_diff_key($this->agro->summary($s), array_flip(['plantings', 'by_kind']))])->all());
    }

    public function storeSeason(Request $request): JsonResponse
    {
        $data = $request->validate([
            'farm_id' => ['required', 'uuid'], 'product_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:80'], 'crop' => ['required', 'string', 'max:30'],
            'starts_on' => ['required', 'date'], 'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'], 'target_yield' => ['nullable', 'numeric', 'gt:0'],
        ]);
        $farm = Farm::query()->findOrFail($data['farm_id']);
        Product::query()->where('type', 'product')->findOrFail($data['product_id']);
        $season = Season::create($data + ['tenant_id' => $farm->tenant_id, 'status' => 'active']);

        return ApiResponse::success($this->seasonDetail($season), 201);
    }

    public function showSeason(string $id): JsonResponse
    {
        return ApiResponse::success($this->seasonDetail(Season::query()->findOrFail($id)));
    }

    public function updateSeason(Request $request, string $id): JsonResponse
    {
        $season = Season::query()->findOrFail($id);
        $season->fill($request->validate(['name' => ['sometimes', 'string', 'max:80'], 'ends_on' => ['sometimes', 'nullable', 'date'], 'target_yield' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'status' => ['sometimes', Rule::in(['active', 'closed'])]]))->save();

        return ApiResponse::success($this->seasonDetail($season));
    }

    public function storePlanting(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['field_id' => ['required', 'uuid'], 'area_ha' => ['required', 'numeric', 'gt:0'], 'variety' => ['nullable', 'string', 'max:80'], 'planted_on' => ['nullable', 'date']]);
        $season = Season::query()->findOrFail($id);
        $this->agro->plant($season, $data);

        return ApiResponse::success($this->seasonDetail($season), 201);
    }

    public function storeOperation(Request $request, string $plantingId): JsonResponse
    {
        $planting = Planting::query()->findOrFail($plantingId);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(Operation::KINDS))], 'performed_on' => ['required', 'date', 'before_or_equal:today'], 'area_ha' => ['nullable', 'numeric', 'gt:0'],
            'service_cost_cents' => ['nullable', 'integer', 'min:0'], 'safety_interval_days' => ['nullable', 'integer', 'between:0,365'], 'harvested_quantity' => ['nullable', 'numeric'],
            'operator' => ['nullable', 'string', 'max:80'], 'agronomist' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:800'],
            'override_reason' => ['nullable', 'string', 'max:200'], 'inputs' => ['nullable', 'array', 'max:20'], 'inputs.*.product_id' => ['required', 'uuid'], 'inputs.*.quantity' => ['required', 'numeric'],
        ]);
        $this->agro->record($planting, $data);

        return ApiResponse::success($this->seasonDetail(Season::query()->findOrFail($planting->season_id)), 201);
    }

    public function cancelOperation(Request $request, string $operationId): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason'];
        $operation = $this->agro->cancel(Operation::query()->with('inputs')->findOrFail($operationId), $reason);

        return ApiResponse::success($this->seasonDetail(Season::query()->findOrFail(Planting::query()->findOrFail($operation->planting_id)->season_id)));
    }

    /** @return array<string, mixed> */
    private function farmData(Request $request, bool $creating): array
    {
        return $request->validate([
            'branch_id' => [$creating ? 'required' : 'sometimes', 'uuid'], 'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'], 'area_ha' => ['nullable', 'numeric', 'gt:0'],
            'city' => ['nullable', 'string', 'max:80'], 'uf' => ['nullable', 'string', 'size:2'], 'car_code' => ['nullable', 'string', 'max:60'],
            'state_registration' => ['nullable', 'string', 'max:20'], 'active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function seasonDetail(Season $s): array
    {
        $plantings = Planting::query()->with('field')->where('season_id', $s->id)->get();
        $operations = Operation::query()->with('inputs')->whereIn('planting_id', $plantings->pluck('id'))->orderByDesc('performed_on')->orderByDesc('created_at')->get();
        $products = Product::query()->whereIn('id', $operations->flatMap(fn (Operation $o) => $o->inputs->pluck('product_id'))->push($s->product_id)->unique())->with('unit')->get()->keyBy('id');

        return self::season($s) + [
            'product' => ['id' => $s->product_id, 'name' => $products[$s->product_id]->name ?? null, 'unit' => $products[$s->product_id]->unit?->code ?? null],
            'plantings' => $plantings->map(fn (Planting $p) => $p->only(['id', 'field_id', 'variety']) + ['field' => $p->field->name, 'area_ha' => (string) $p->area_ha,
                'planted_on' => $p->planted_on?->toDateString()])->all(),
            'operations' => $operations->map(fn (Operation $o) => $o->only(['id', 'planting_id', 'kind', 'service_cost_cents', 'safety_interval_days', 'operator', 'agronomist', 'notes', 'cancel_reason'])
                + ['kind_label' => Operation::KINDS[$o->kind], 'performed_on' => $o->performed_on->toDateString(), 'area_ha' => (string) $o->area_ha,
                    'harvested_quantity' => $o->harvested_quantity !== null ? (string) $o->harvested_quantity : null, 'canceled_at' => $o->canceled_at?->toIso8601String(),
                    'safe_from' => $o->kind === 'spraying' && $o->safety_interval_days ? $o->performed_on->copy()->addDays($o->safety_interval_days)->toDateString() : null,
                    'inputs' => $o->inputs->map(fn (OperationInput $i) => ['product_id' => $i->product_id, 'product' => $products[$i->product_id]->name ?? null,
                        'unit' => $products[$i->product_id]->unit?->code ?? null, 'quantity' => (string) $i->quantity, 'unit_cost_cents' => $i->unit_cost_cents])->all()])->all(),
            'summary' => $this->agro->summary($s),
        ];
    }

    /** @return array<string, mixed> */
    private static function farm(Farm $f): array
    {
        return $f->only(['id', 'branch_id', 'name', 'city', 'uf', 'car_code', 'state_registration', 'active']) + ['area_ha' => $f->area_ha !== null ? (string) $f->area_ha : null,
            'fields' => $f->fields->map(fn (Field $x) => $x->only(['id', 'name', 'active']) + ['area_ha' => (string) $x->area_ha])->all()];
    }

    /** @return array<string, mixed> */
    private static function season(Season $s): array
    {
        return $s->only(['id', 'farm_id', 'product_id', 'name', 'crop', 'status']) + ['starts_on' => $s->starts_on->toDateString(), 'ends_on' => $s->ends_on?->toDateString(),
            'target_yield' => $s->target_yield !== null ? (string) $s->target_yield : null];
    }
}
