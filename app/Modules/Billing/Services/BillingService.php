<?php

namespace App\Modules\Billing\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Billing\Enums\BillingCycle;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\Plan;
use App\Modules\Billing\Models\Subscription;
use App\Modules\Billing\Notifications\BillingNotice;
use App\Modules\Tenants\Models\Reseller;
use App\Modules\Tenants\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras de cobrança (Fase 5). Baixa de pagamento é manual; o gateway entra na Fase 10.
 *
 * Ciclo: teste grátis → ativa (fatura por período) → em atraso (fatura vencida) →
 * suspensa (após a carência; o cliente perde o acesso) → ativa de novo ao pagar.
 */
class BillingService
{
    /** Assina um plano para a empresa (plano do revendedor dela) ou para o revendedor (plano da plataforma). */
    public function subscribe(Plan $plan, BillingCycle $cycle, Tenant|Reseller $customer): Subscription
    {
        $this->ensurePlanFits($plan, $customer);
        $amount = $this->priceFor($plan, $cycle);
        [$tenantId, $resellerId] = $customer instanceof Tenant ? [$customer->id, $customer->reseller_id] : [null, $customer->id];

        $open = Subscription::withoutGlobalScopes()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id')->where('reseller_id', $resellerId))
            ->whereIn('status', Subscription::OPEN_STATUSES);
        if ($open->exists()) {
            throw ValidationException::withMessages(['plan_id' => 'Este cliente já tem uma assinatura vigente. Troque o plano ou cancele a atual.']);
        }
        $hadBefore = Subscription::withoutGlobalScopes()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId), fn ($q) => $q->whereNull('tenant_id')->where('reseller_id', $resellerId))
            ->exists();

        return DB::transaction(function () use ($plan, $cycle, $amount, $tenantId, $resellerId, $hadBefore, $customer) {
            $now = now();
            $trial = $plan->trial_days > 0 && ! $hadBefore; // teste grátis só na primeira assinatura
            $subscription = Subscription::create([
                'reseller_id' => $resellerId,
                'tenant_id' => $tenantId,
                'plan_id' => $plan->id,
                'cycle' => $cycle,
                'amount_cents' => $amount,
                'status' => $trial ? 'trialing' : 'active',
                'trial_ends_at' => $trial ? $now->copy()->addDays($plan->trial_days) : null,
                'current_period_start' => $now,
                'current_period_end' => $trial ? $now->copy()->addDays($plan->trial_days) : $now->copy()->addMonthsNoOverflow($cycle->months()),
            ]);
            $this->applyPlan($plan, $customer);
            if (! $trial) {
                $this->issueInvoice($subscription, $subscription->current_period_start, $subscription->current_period_end);
            }

            return $subscription;
        });
    }

    /** Troca de plano/ciclo: limites e módulos valem já; o novo preço, a partir da próxima fatura. */
    public function changePlan(Subscription $subscription, Plan $plan, BillingCycle $cycle): Subscription
    {
        $customer = $this->customer($subscription);
        $this->ensurePlanFits($plan, $customer);
        $amount = $this->priceFor($plan, $cycle);

        DB::transaction(function () use ($subscription, $plan, $cycle, $amount, $customer) {
            $subscription->update(['plan_id' => $plan->id, 'cycle' => $cycle, 'amount_cents' => $amount]);
            $this->applyPlan($plan, $customer);
        });

        return $subscription;
    }

    /** Cancela: faturas em aberto são anuladas; o acesso não é suspenso pela cobrança. */
    public function cancel(Subscription $subscription): void
    {
        DB::transaction(function () use ($subscription) {
            Invoice::withoutGlobalScopes()->where('subscription_id', $subscription->id)->where('status', 'open')->get()
                ->each(fn (Invoice $i) => $i->update(['status' => 'void', 'notes' => 'Anulada pelo cancelamento da assinatura.']));
            $subscription->update(['status' => 'canceled', 'canceled_at' => now()]);
            $this->reactivateIfSuspendedByBilling($this->customer($subscription));
        });
    }

    public function issueInvoice(Subscription $subscription, Carbon $start, Carbon $end): Invoice
    {
        $number = 'F'.DB::selectOne("select nextval('invoice_number_seq') as n")->n;

        $invoice = Invoice::create([
            'number' => $number,
            'subscription_id' => $subscription->id,
            'reseller_id' => $subscription->reseller_id,
            'tenant_id' => $subscription->tenant_id,
            'amount_cents' => $subscription->amount_cents,
            'period_start' => $start,
            'period_end' => $end,
            'due_at' => $start->copy()->addDays((int) config('erp.billing.due_days')),
        ]);

        $this->notifyCustomer($subscription, 'billing.invoice_issued', 'Nova fatura', sprintf(
            'Fatura %s de R$ %s, vencimento em %s.', $number, number_format($invoice->amount_cents / 100, 2, ',', '.'), $invoice->due_at->format('d/m/Y'),
        ));

        return $invoice;
    }

    /** Baixa do pagamento (manual, ou automática pelo HUB de pagamentos com $by nulo); se não restar fatura vencida, a assinatura volta a ativa (e o acesso, se a cobrança o suspendeu). */
    public function markPaid(Invoice $invoice, string $method, ?Carbon $paidAt, ?string $notes, ?User $by): Invoice
    {
        if ($invoice->status !== 'open') {
            throw ValidationException::withMessages(['invoice' => 'Só faturas em aberto podem receber baixa.']);
        }

        DB::transaction(function () use ($invoice, $method, $paidAt, $notes, $by) {
            $invoice->update(['status' => 'paid', 'paid_at' => $paidAt ?? now(), 'payment_method' => $method, 'notes' => $notes, 'paid_by' => $by?->id]);
            $this->refreshStanding($invoice->subscription);
        });

        return $invoice;
    }

    public function void(Invoice $invoice, ?string $notes): Invoice
    {
        if ($invoice->status !== 'open') {
            throw ValidationException::withMessages(['invoice' => 'Só faturas em aberto podem ser anuladas.']);
        }
        DB::transaction(function () use ($invoice, $notes) {
            $invoice->update(['status' => 'void', 'notes' => $notes]);
            $this->refreshStanding($invoice->subscription);
        });

        return $invoice;
    }

    /**
     * Rotina diária (erp:billing:run): fim do teste grátis, novos períodos com fatura,
     * atraso e suspensão após a carência. Idempotente.
     *
     * @return array{trials_ended: int, invoices: int, past_due: int, suspended: int}
     */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $stats = ['trials_ended' => 0, 'invoices' => 0, 'past_due' => 0, 'suspended' => 0];
        $subscriptions = fn () => Subscription::withoutGlobalScopes();

        // 1. Fim do teste grátis → primeiro período cobrado.
        $subscriptions()->where('status', 'trialing')->where('trial_ends_at', '<=', $now)->each(function (Subscription $s) use (&$stats) {
            DB::transaction(function () use ($s) {
                $start = $s->trial_ends_at->copy();
                $s->update(['status' => 'active', 'current_period_start' => $start, 'current_period_end' => $start->copy()->addMonthsNoOverflow($s->cycle->months())]);
                $this->issueInvoice($s, $start, $s->current_period_end->copy());
            });
            $stats['trials_ended']++;
            $stats['invoices']++;
        });

        // 2. Novos períodos (inclusive atrasados, sem pular nenhum). Suspensas não acumulam faturas.
        $subscriptions()->whereIn('status', ['active', 'past_due'])->where('current_period_end', '<=', $now)->each(function (Subscription $s) use ($now, &$stats) {
            while ($s->current_period_end <= $now) {
                DB::transaction(function () use ($s) {
                    $start = $s->current_period_end->copy();
                    $s->update(['current_period_start' => $start, 'current_period_end' => $start->copy()->addMonthsNoOverflow($s->cycle->months())]);
                    $this->issueInvoice($s, $start, $s->current_period_end->copy());
                });
                $stats['invoices']++;
            }
        });

        // 3. Fatura vencida → em atraso; 4. vencida há mais que a carência → suspensa.
        $grace = (int) config('erp.billing.grace_days');
        $overdue = fn (Carbon $limit) => Invoice::withoutGlobalScopes()->where('status', 'open')->where('due_at', '<', $limit)->select('subscription_id');

        $subscriptions()->where('status', 'active')->whereIn('id', $overdue($now))->each(function (Subscription $s) use (&$stats) {
            $s->update(['status' => 'past_due']);
            $this->notifyCustomer($s, 'billing.past_due', 'Fatura em atraso', 'Há fatura vencida. Regularize para evitar a suspensão do acesso.');
            $stats['past_due']++;
        });

        $subscriptions()->where('status', 'past_due')->whereIn('id', $overdue($now->copy()->subDays($grace)))->each(function (Subscription $s) use (&$stats) {
            DB::transaction(function () use ($s) {
                $s->update(['status' => 'suspended']);
                $customer = $this->customer($s);
                if ($customer->status === 'active') {
                    $customer->forceFill(['status' => 'suspended', 'suspended_reason' => 'billing'])->save();
                }
            });
            $this->notifyCustomer($s, 'billing.suspended', 'Acesso suspenso', 'O acesso foi suspenso por falta de pagamento. Ele volta assim que a fatura for paga.');
            $stats['suspended']++;
        });

        return $stats;
    }

    /** Copia limites e módulos do plano para o cliente (o vendedor ainda pode ajustar limites à mão). */
    public function applyPlan(Plan $plan, Tenant|Reseller $customer): void
    {
        $limits = $plan->limits ?? [];
        $attributes = ['modules' => array_values($plan->modules ?? [])];
        $keys = $customer instanceof Tenant ? ['max_users', 'max_branches'] : ['max_tenants'];
        foreach ($keys as $key) {
            $attributes[$key] = $limits[$key] ?? null;
        }
        $customer->forceFill($attributes)->save();
    }

    private function refreshStanding(Subscription $subscription): void
    {
        if ($subscription->status === 'canceled' || $subscription->status === 'trialing') {
            return;
        }
        $stillOverdue = Invoice::withoutGlobalScopes()->where('subscription_id', $subscription->id)->where('status', 'open')->where('due_at', '<', now())->exists();
        if (! $stillOverdue && in_array($subscription->status, ['past_due', 'suspended'], true)) {
            $subscription->update(['status' => 'active']);
            $this->reactivateIfSuspendedByBilling($this->customer($subscription));
            AuditService::record('billing.reactivated', $subscription);
        }
    }

    private function reactivateIfSuspendedByBilling(Tenant|Reseller $customer): void
    {
        if ($customer->status === 'suspended' && $customer->suspended_reason === 'billing') {
            $customer->forceFill(['status' => 'active'])->save();
        }
    }

    private function customer(Subscription $subscription): Tenant|Reseller
    {
        return $subscription->isResellerSubscription()
            ? Reseller::withoutGlobalScopes()->findOrFail($subscription->reseller_id)
            : Tenant::withoutGlobalScopes()->findOrFail($subscription->tenant_id);
    }

    /** O plano precisa ser do vendedor certo e estar ativo. */
    private function ensurePlanFits(Plan $plan, Tenant|Reseller $customer): void
    {
        $seller = $customer instanceof Tenant ? $customer->reseller_id : null;
        if ($plan->reseller_id !== $seller || $plan->status !== 'active') {
            throw ValidationException::withMessages(['plan_id' => 'Plano indisponível para este cliente.']);
        }
    }

    private function priceFor(Plan $plan, BillingCycle $cycle): int
    {
        $price = $plan->prices()->where('cycle', $cycle->value)->first();
        if ($price === null) {
            throw ValidationException::withMessages(['cycle' => "O plano não é oferecido no ciclo {$cycle->label()}."]);
        }

        return $price->amount_cents;
    }

    private function notifyCustomer(Subscription $subscription, string $event, string $title, string $message): void
    {
        User::query()
            ->where('status', 'active')
            ->where('is_platform_admin', false)
            ->when(
                $subscription->tenant_id,
                fn ($q) => $q->where('tenant_id', $subscription->tenant_id),
                fn ($q) => $q->whereNull('tenant_id')->where('reseller_id', $subscription->reseller_id),
            )
            ->get()
            ->filter(fn (User $u) => $u->hasPermission('billing.view'))
            ->each(fn (User $u) => $u->notify(new BillingNotice($event, $title, $message)));
    }
}
