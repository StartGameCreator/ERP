<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalEmitter;
use App\Modules\Fiscal\Services\EmitterService;
use App\Modules\Fiscal\Services\SpedService;
use App\Modules\Fiscal\Sped\EfdIcmsIpi;
use App\Modules\Fiscal\Sped\SpedCommon;
use App\Modules\Shared\Support\ApiResponse;
use App\Modules\Tenants\Models\Branch;
use App\Modules\Tenants\Models\Tenant;
use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * SPED (Fase 9.7): gerar, listar e baixar a EFD ICMS/IPI e a EFD-Contribuições, e as configurações que os arquivos
 * pedem (contador, códigos por UF, conta do estoque, perfil e atividade da EFD por estabelecimento).
 */
class SpedController
{
    private const CODE_KEYS = ['icms_rec', 'fcp_rec', 'st_rec', 'difal_rec', 'ciap_adjustment'];

    public function __construct(private TenantContext $context, private SpedService $sped, private EmitterService $emitters) {}

    public function index(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['nullable', Rule::in(['icms_ipi', 'contribuicoes'])]])['kind'] ?? null;

        return ApiResponse::success(['files' => $this->sped->list($this->context->tenantId(), $kind)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['icms_ipi', 'contribuicoes'])],
            'period' => ['required', 'date_format:Y-m'],
            'branch_id' => ['nullable', 'uuid'],
            'inventory_date' => ['nullable', 'date_format:Y-m-d'],
        ], ['period.date_format' => 'Informe o mês no formato AAAA-MM.']);
        $tenant = Tenant::query()->findOrFail($this->context->tenantId());
        $file = $this->sped->generate($tenant, $data['kind'], Carbon::parse($data['period'].'-01'), $data['branch_id'] ?? null,
            isset($data['inventory_date']) ? Carbon::parse($data['inventory_date']) : null);

        return ApiResponse::success($file, 201);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->sped->find($this->context->tenantId(), $id));
    }

    public function download(string $id): Response
    {
        $file = $this->sped->download($this->context->tenantId(), $id);

        return response($file['content'], 200, [
            'Content-Type' => 'text/plain; charset=ISO-8859-1',
            'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
        ]);
    }

    public function settings(): JsonResponse
    {
        return ApiResponse::success($this->presentSettings());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'accountant' => ['required', 'array'],
            'accountant.name' => ['required', 'string', 'max:100'],
            'accountant.cpf' => ['required', 'regex:/^\d{3}\.?\d{3}\.?\d{3}-?\d{2}$/'],
            'accountant.crc' => ['required', 'string', 'max:15'],
            'accountant.cnpj' => ['nullable', 'regex:/^\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}$/'],
            'accountant.email' => ['required', 'email', 'max:255'],
            'accountant.zip' => ['nullable', 'string', 'max:9'],
            'accountant.street' => ['nullable', 'string', 'max:60'],
            'accountant.number' => ['nullable', 'string', 'max:10'],
            'accountant.complement' => ['nullable', 'string', 'max:60'],
            'accountant.district' => ['nullable', 'string', 'max:60'],
            'accountant.phone' => ['nullable', 'string', 'max:20'],
            'accountant.city_ibge' => ['nullable', 'regex:/^\d{7}$/'],
            'codes' => ['nullable', 'array'],
            'codes.*' => ['array:'.implode(',', self::CODE_KEYS)],
            'codes.*.*' => ['nullable', 'string', 'max:20'],
            'inventory_account' => ['nullable', 'string', 'max:255'],
            'establishments' => ['nullable', 'array'],
            'establishments.*.branch_id' => ['required', 'uuid'],
            'establishments.*.efd_profile' => ['required', Rule::in(['A', 'B', 'C'])],
            'establishments.*.efd_activity' => ['required', Rule::in([0, 1])],
        ], ['accountant.cpf.regex' => 'CPF do contador inválido.', 'accountant.city_ibge.regex' => 'O código IBGE do município tem 7 dígitos.']);
        $tenant = Tenant::query()->findOrFail($this->context->tenantId());
        $codes = [];
        foreach ($data['codes'] ?? [] as $uf => $values) {
            if (preg_match('/^[A-Z]{2}$/', (string) $uf)) {
                $codes[$uf] = array_filter(array_intersect_key($values, array_flip(self::CODE_KEYS)), fn ($v) => $v !== null && $v !== '');
            }
        }
        $tenant->fiscal_sped = [
            'accountant' => array_intersect_key($data['accountant'], array_flip(SpedCommon::ACCOUNTANT_FIELDS)),
            'codes' => array_filter($codes), 'inventory_account' => $data['inventory_account'] ?? null,
        ];
        $tenant->save();
        foreach ($data['establishments'] ?? [] as $row) {
            $branch = Branch::query()->where('tenant_id', $tenant->id)->findOrFail($row['branch_id']);
            $this->emitters->for($branch)->update(['efd_profile' => $row['efd_profile'], 'efd_activity' => (int) $row['efd_activity']]);
        }

        return ApiResponse::success($this->presentSettings());
    }

    /** @return array<string, mixed> */
    private function presentSettings(): array
    {
        $tenant = Tenant::query()->findOrFail($this->context->tenantId());
        $branches = Branch::query()->where('tenant_id', $tenant->id)->whereNotNull('uf')->orderByDesc('is_headquarters')->orderBy('name')->get();
        $emitters = FiscalEmitter::query()->whereIn('branch_id', $branches->pluck('id'))->get()->keyBy('branch_id');
        $ufs = $branches->pluck('uf')->unique()->values();

        return [
            'accountant' => $tenant->fiscal_sped['accountant'] ?? null,
            'inventory_account' => $tenant->fiscal_sped['inventory_account'] ?? null,
            'codes' => $ufs->mapWithKeys(fn ($uf) => [$uf => array_merge(array_fill_keys(self::CODE_KEYS, null), EfdIcmsIpi::codes($tenant, $uf))])->all(),
            'establishments' => $branches->map(fn (Branch $b) => ['branch_id' => $b->id, 'name' => $b->name, 'uf' => $b->uf,
                'efd_profile' => $emitters[$b->id]->efd_profile ?? 'A', 'efd_activity' => (int) ($emitters[$b->id]->efd_activity ?? 1)])->values()->all(),
        ];
    }
}
