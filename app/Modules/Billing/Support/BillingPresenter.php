<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;

class BillingPresenter
{
    /** @return array<string,mixed> */
    public static function plan(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'status' => $plan->status,
            'audience' => $plan->isPlatformPlan() ? 'reseller' : 'tenant',
            'trial_days' => $plan->trial_days,
            'limits' => (object) ($plan->limits ?? []),
            'modules' => array_values($plan->modules ?? []),
            'prices' => (object) $plan->prices->mapWithKeys(fn ($p) => [$p->cycle->value => $p->amount_cents])->all(),
        ];
    }

    /** @return array<string,mixed> */
    public static function subscription(Subscription $s): array
    {
        return [
            'id' => $s->id,
            'customer' => $s->isResellerSubscription()
                ? ['type' => 'reseller', 'id' => $s->reseller_id, 'name' => $s->reseller?->name]
                : ['type' => 'tenant', 'id' => $s->tenant_id, 'name' => $s->tenant ? ($s->tenant->trade_name ?: $s->tenant->legal_name) : null],
            'plan' => ['id' => $s->plan_id, 'name' => $s->plan?->name],
            'cycle' => $s->cycle->value,
            'amount_cents' => $s->amount_cents,
            'status' => $s->status,
            'trial_ends_at' => $s->trial_ends_at?->toIso8601String(),
            'current_period_end' => $s->current_period_end?->toIso8601String(),
            'canceled_at' => $s->canceled_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    public static function invoice(Invoice $i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'subscription_id' => $i->subscription_id,
            'customer_name' => $i->tenant_id ? ($i->tenant?->trade_name ?: $i->tenant?->legal_name) : $i->subscription?->reseller?->name,
            'amount_cents' => $i->amount_cents,
            'currency' => $i->currency,
            'status' => $i->status,
            'overdue' => $i->status === 'open' && $i->due_at->isPast(),
            'period_start' => $i->period_start->toIso8601String(),
            'period_end' => $i->period_end->toIso8601String(),
            'due_at' => $i->due_at->toIso8601String(),
            'paid_at' => $i->paid_at?->toIso8601String(),
            'payment_method' => $i->payment_method,
            'notes' => $i->notes,
        ];
    }
}
