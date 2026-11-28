<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * CRUD das tabelas de apoio da empresa (unidades, categorias, formas e condições de pagamento).
 * O escopo da empresa vem do BelongsToTenant (+ RLS); cada subclasse define modelo, regras e formato.
 */
abstract class SupportTableController
{
    /** @return class-string<Model> */
    abstract protected function model(): string;

    /** @return array<string, array<int, mixed>> */
    abstract protected function rules(?Model $record): array;

    /** @return array<string, mixed> */
    abstract protected function present(Model $record): array;

    /** Motivo para não excluir (registro em uso), ou null se pode excluir. */
    protected function inUse(Model $record): ?string
    {
        return null;
    }

    protected function orderBy(): string
    {
        return 'name';
    }

    public function index(Request $request): JsonResponse
    {
        $onlyActive = $request->boolean('active_only');
        $records = $this->model()::query()->when($onlyActive, fn ($q) => $q->where('active', true))->orderBy($this->orderBy())->get();

        return ApiResponse::success($records->map(fn (Model $r) => $this->present($r))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $record = $this->model()::create($request->validate($this->rules(null)));

        return ApiResponse::success($this->present($record), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $record = $this->model()::query()->findOrFail($id);
        $record->update($request->validate($this->rules($record)));

        return ApiResponse::success($this->present($record));
    }

    public function destroy(string $id): JsonResponse
    {
        $record = $this->model()::query()->findOrFail($id);
        if ($reason = $this->inUse($record)) {
            throw ValidationException::withMessages(['id' => $reason.' Desative em vez de excluir.']);
        }
        $record->delete();

        return ApiResponse::success(null);
    }
}
