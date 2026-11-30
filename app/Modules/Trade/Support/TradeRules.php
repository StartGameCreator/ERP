<?php

namespace App\Modules\Trade\Support;

use App\Modules\Tenants\Support\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/** Referências de documentos comerciais: tudo precisa ser da empresa atual. */
final class TradeRules
{
    public static function own(string $table): Exists
    {
        $rule = Rule::exists($table, 'id')->where('tenant_id', app(TenantContext::class)->tenantId());

        return in_array($table, ['people', 'products', 'branches'], true) ? $rule->whereNull('deleted_at') : $rule;
    }

    /** Pessoa da empresa com o papel informado (customer | supplier). */
    public static function personWithRole(string $role): Exists
    {
        return self::own('people')->where(fn (Builder $q) => $q->whereRaw('roles @> ?::jsonb', [json_encode([$role])]));
    }

    /** @return array<string, array<int, mixed>> */
    public static function items(bool $withCost): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product_id' => ['required', 'uuid', self::own('products')->where('active', true)],
            'items.*.quantity' => ['required'],
        ] + ($withCost
            ? ['items.*.unit_cost_cents' => ['required', 'integer', 'min:0']]
            : ['items.*.unit_price_cents' => ['nullable', 'integer', 'min:0'], 'items.*.discount_cents' => ['nullable', 'integer', 'min:0']]);
    }

    /** @return array<string, array<int, mixed>> */
    public static function returnItems(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required'],
        ];
    }
}
