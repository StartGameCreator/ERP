<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalRule;
use App\Modules\Fiscal\Services\RuleResolver;
use App\Modules\Fiscal\Support\RuleSchema;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** Regras fiscais (um tributo por regra). Empresa vê as da plataforma (só leitura) e mantém as suas. */
class RuleController
{
    public function __construct(private FiscalWriteGuard $guard, private TenantContext $context) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tax' => ['nullable', Rule::in(array_keys(FiscalRule::TAXES))],
            'operation_kind' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', Rule::in(['platform', 'company'])],
            'uf' => ['nullable', 'string', 'size:2'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $page = FiscalRule::query()->with('operation:id,name')
            ->when($data['tax'] ?? null, fn ($q, $tax) => $q->where('tax', $tax))
            ->when($data['operation_kind'] ?? null, fn ($q, $kind) => $q->where('operation_kind', $kind))
            ->when(($data['source'] ?? null) === 'platform', fn ($q) => $q->whereNull('tenant_id'))
            ->when(($data['source'] ?? null) === 'company', fn ($q) => $q->whereNotNull('tenant_id'))
            // A plataforma lista só as regras compartilhadas (as das empresas são delas).
            ->when($this->context->isPlatform(), fn ($q) => $q->whereNull('tenant_id'))
            ->when($data['uf'] ?? null, fn ($q, $uf) => $q->where(fn ($w) => $w->whereNull('uf_origin')->orWhere('uf_origin', strtoupper($uf))))
            ->orderBy('tax')->orderByRaw('tenant_id IS NULL')->orderBy('name')
            ->paginate($data['per_page'] ?? 100);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::present(...))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $owner = $this->guard->owner();
        $data = $request->validate(RuleSchema::rule($owner, (string) $request->input('tax')));
        $rule = FiscalRule::create($this->normalize($data) + ['tenant_id' => $owner, 'user_id' => Auth::id()]);

        return ApiResponse::success(self::present($rule->load('operation:id,name')), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $rule = FiscalRule::findOrFail($id);
        $this->guard->ensureCanChange($rule);
        $data = $request->validate(['tax' => ['required', Rule::in([$rule->tax])]] + RuleSchema::rule($rule->tenant_id, $rule->tax));
        $rule->update($this->normalize($data) + ['user_id' => Auth::id()]);

        return ApiResponse::success(self::present($rule->load('operation:id,name')));
    }

    public function destroy(string $id): JsonResponse
    {
        $rule = FiscalRule::findOrFail($id);
        $this->guard->ensureCanChange($rule);
        $rule->delete();

        return ApiResponse::success(null);
    }

    // Condições não enviadas = "qualquer"; percentuais guardados como texto decimal.
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        foreach (FiscalRule::CONDITIONS as $condition) {
            $data[$condition] ??= null;
        }
        // Toda gravação precisa reafirmar a conferência: editar uma regra conferida sem marcá-la volta a "a conferir".
        $data['validated'] ??= false;
        $data['active'] ??= true;
        $data['result'] = array_map(fn ($v) => is_int($v) || is_float($v) ? (string) $v : $v, array_filter($data['result'], fn ($v) => $v !== null && $v !== ''));

        return $data;
    }

    /** @return array<string, mixed> */
    public static function present(FiscalRule $r): array
    {
        return $r->only(['id', 'tax', 'name', ...FiscalRule::CONDITIONS, 'result', 'legal_act', 'validated', 'active', 'notes'])
            + [
                'operation_name' => $r->operation?->name,
                'source' => $r->tenant_id === null ? 'platform' : 'company',
                'valid_from' => $r->valid_from->toDateString(),
                'valid_until' => $r->valid_until?->toDateString(),
                'specificity' => RuleResolver::score($r),
            ];
    }
}
