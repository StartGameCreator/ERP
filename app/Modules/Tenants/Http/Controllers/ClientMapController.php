<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Mapa de clientes do painel: onde estão os revendedores (só a plataforma vê) e as empresas (lojistas), por UF e
 * município. Localização do revendedor = o próprio cadastro; da empresa = a filial matriz (ou a primeira com UF).
 * Revendedor logado vê só as empresas dele (escopo/RLS de sempre).
 */
class ClientMapController
{
    public function __construct(private TenantContext $context) {}

    public function __invoke(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(['resellers', 'tenants'])]])['kind'];
        abort_if($kind === 'resellers' && ! $this->context->isPlatform(), 403);

        $items = $kind === 'resellers' ? $this->resellers() : $this->tenants();
        $names = DB::table('ibge_municipalities')->whereIn('code', array_filter(array_column($items, 'city_ibge')))->pluck('name', 'code');
        $items = array_map(fn ($i) => $i + ['city' => $names[$i['city_ibge']] ?? null], $items);
        $located = array_values(array_filter($items, fn ($i) => $i['uf'] !== null));

        $byUf = [];
        $byCity = [];
        foreach ($located as $i) {
            $byUf[$i['uf']] = ($byUf[$i['uf']] ?? 0) + 1;
            $key = $i['uf'].'|'.($i['city_ibge'] ?? '');
            $byCity[$key] ??= ['uf' => $i['uf'], 'city_ibge' => $i['city_ibge'], 'city' => $i['city'] ?? 'Município não informado', 'count' => 0];
            $byCity[$key]['count']++;
        }
        arsort($byUf);
        $cities = array_values($byCity);
        usort($cities, fn ($a, $b) => [$b['count'], $a['city']] <=> [$a['count'], $b['city']]);

        return ApiResponse::success([
            'kind' => $kind, 'total' => count($items), 'located' => count($located), 'without_location' => count($items) - count($located),
            'by_uf' => array_map(fn ($uf, $n) => ['uf' => $uf, 'count' => $n], array_keys($byUf), $byUf),
            'by_city' => $cities, 'items' => $items,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function resellers(): array
    {
        $tenants = Tenant::query()->selectRaw('reseller_id, count(*) as n')->groupBy('reseller_id')->pluck('n', 'reseller_id');

        return Reseller::query()->orderBy('name')->limit(5000)->get(['id', 'name', 'status', 'uf', 'city_ibge'])
            ->map(fn (Reseller $r) => ['id' => $r->id, 'name' => $r->name, 'status' => $r->status, 'uf' => $r->uf, 'city_ibge' => $r->city_ibge,
                'detail' => ((int) ($tenants[$r->id] ?? 0)).' empresa(s)'])->all();
    }

    /** @return list<array<string, mixed>> */
    private function tenants(): array
    {
        $tenants = Tenant::query()->with('reseller:id,name')->orderBy('legal_name')->limit(5000)->get(['id', 'legal_name', 'trade_name', 'status', 'reseller_id']);
        $branches = DB::table('branches')->whereIn('tenant_id', $tenants->pluck('id'))->whereNull('deleted_at')->whereNotNull('uf')
            ->orderByDesc('is_headquarters')->orderBy('created_at')->get(['tenant_id', 'uf', 'city_ibge'])->unique('tenant_id')->keyBy('tenant_id');

        return $tenants->map(fn (Tenant $t) => ['id' => $t->id, 'name' => $t->trade_name ?: $t->legal_name, 'status' => $t->status,
            'uf' => $branches[$t->id]->uf ?? null, 'city_ibge' => $branches[$t->id]->city_ibge ?? null, 'detail' => $t->reseller?->name ? "Revendedor: {$t->reseller->name}" : null])->all();
    }
}
