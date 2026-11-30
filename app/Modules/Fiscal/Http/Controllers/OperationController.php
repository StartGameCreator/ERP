<?php

namespace App\Modules\Fiscal\Http\Controllers;

use App\Modules\Fiscal\Models\FiscalOperation;
use App\Modules\Fiscal\Support\RuleSchema;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Naturezas de operação: as da plataforma valem para todos; a empresa cria as suas (ex.: "Venda balcão"). */
class OperationController
{
    public function __construct(private FiscalWriteGuard $guard) {}

    public function index(): JsonResponse
    {
        $rows = FiscalOperation::query()->orderByRaw('tenant_id IS NOT NULL')->orderBy('name')->get();

        return ApiResponse::success([
            'operations' => $rows->map(self::present(...))->all(),
            'kinds' => FiscalOperation::KINDS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $owner = $this->guard->owner();
        $data = $this->validated($request);
        if ($owner === null && FiscalOperation::query()->whereNull('tenant_id')->where('kind', $data['kind'])->exists()) {
            throw ValidationException::withMessages(['kind' => 'A plataforma já tem uma natureza deste tipo: edite a existente.']);
        }
        $this->ensureUniqueName($owner, $data['name']);

        return ApiResponse::success(self::present(FiscalOperation::create($data + ['tenant_id' => $owner])), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $operation = FiscalOperation::findOrFail($id);
        $this->guard->ensureCanChange($operation);
        $data = $this->validated($request);
        if ($data['kind'] !== $operation->kind) {
            throw ValidationException::withMessages(['kind' => 'O tipo da natureza não muda (as regras dependem dele). Crie outra natureza.']);
        }
        $this->ensureUniqueName($operation->tenant_id, $data['name'], $operation->id);
        $operation->update($data);

        return ApiResponse::success(self::present($operation));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate(RuleSchema::operation());
        // CFOP coerente com o sentido: saída 5 (interna) / 6 (interestadual); entrada 1 / 2.
        [$state, $interstate] = $data['direction'] === 'out' ? ['5', '6'] : ['1', '2'];
        $errors = [];
        foreach ($data['cfops'] as $key => $pair) {
            foreach (['state' => $state, 'interstate' => $interstate] as $scope => $digit) {
                $code = $pair[$scope] ?? null;
                if ($code !== null && $code[0] !== $digit) {
                    $errors["cfops.{$key}.{$scope}"] = "CFOP {$code} não serve aqui: deve começar com {$digit}.";
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $data['cfops'] = array_filter(array_map(fn ($pair) => array_filter($pair ?? []), $data['cfops']));

        return $data;
    }

    private function ensureUniqueName(?string $owner, string $name, ?string $ignore = null): void
    {
        if ($owner === null) {
            return; // na plataforma a natureza é única por tipo
        }
        $taken = FiscalOperation::query()->where('tenant_id', $owner)->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Já existe uma natureza com este nome.']);
        }
    }

    /** @return array<string, mixed> */
    public static function present(FiscalOperation $o): array
    {
        return $o->only(['id', 'kind', 'name', 'direction', 'purpose', 'is_revenue', 'cfops', 'active', 'notes'])
            + ['kind_label' => FiscalOperation::KINDS[$o->kind] ?? $o->kind, 'source' => $o->tenant_id === null ? 'platform' : 'company'];
    }
}
