<?php

namespace App\Modules\MasterData\Http\Controllers;

use App\Modules\Fiscal\Support\FiscalRules;
use App\Modules\MasterData\Models\Person;
use App\Modules\MasterData\Support\PersonRules;
use App\Modules\Shared\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Pessoas (clientes, fornecedores, transportadoras) da empresa. */
class PersonController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(Person::ROLES)],
            'active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Person::query()
            ->when($data['q'] ?? null, function (Builder $query, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $digits = preg_replace('/\D/', '', $term);
                $query->where(fn (Builder $q) => $q->where('name', 'ilike', $like)->orWhere('trade_name', 'ilike', $like)->orWhere('email', 'ilike', $like)
                    ->when($digits !== '', fn (Builder $d) => $d->orWhere('document', 'like', $digits.'%')));
            })
            ->when($data['role'] ?? null, fn (Builder $q, string $role) => $q->whereJsonContains('roles', $role))
            ->when(isset($data['active']), fn (Builder $q) => $q->where('active', (bool) $data['active']))
            ->orderBy('name')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::paginated($page, $page->getCollection()->map(self::present(...))->all());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(self::present(Person::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $request->replace(PersonRules::normalize($request->all()));
        $person = Person::create($request->validate(PersonRules::rules($request->input('kind'), null, $request->input('state'))));

        return ApiResponse::success(self::present($person), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $person = Person::findOrFail($id);
        $request->replace(PersonRules::normalize($request->all() + ['kind' => $person->kind]));
        $person->update($request->validate(PersonRules::rules($request->input('kind'), $person, $request->input('state'))));

        return ApiResponse::success(self::present($person));
    }

    public function destroy(string $id): JsonResponse
    {
        Person::findOrFail($id)->delete();

        return ApiResponse::success(null);
    }

    /** @return array<string,mixed> */
    public static function present(Person $p): array
    {
        return $p->only([
            'id', 'kind', 'name', 'trade_name', 'document', 'state_registration', 'municipal_registration', 'roles', 'email', 'phone',
            'zip', 'street', 'number', 'complement', 'district', 'city', 'city_ibge', 'state', 'notes', 'active',
            'ie_indicator', 'final_consumer', 'simples_optant', 'suframa',
        ]) + ['fiscal_warnings' => FiscalRules::ieWarnings($p->state, $p->state_registration)];
    }
}
