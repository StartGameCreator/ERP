import type { Invoice, Plan, Subscription } from '../../features/billing/api'
import { TENANT_ID } from '../../test/fixtures'

export const essencial: Plan = {
  id: 'p1', name: 'Essencial', description: null, status: 'active', audience: 'tenant', trial_days: 7,
  limits: { max_users: 5 }, modules: ['estoque'], prices: { monthly: 9900, yearly: 99000 },
}

export const subscription: Subscription = {
  id: 's1', customer: { type: 'tenant', id: TENANT_ID, name: 'Padaria Sol' }, plan: { id: 'p1', name: 'Essencial' },
  cycle: 'monthly', amount_cents: 9900, status: 'past_due', trial_ends_at: null, current_period_end: '2026-02-10T09:00:00+00:00', canceled_at: null,
}

export const overdueInvoice: Invoice = {
  id: 'i1', number: 'F1000', subscription_id: 's1', customer_name: 'Padaria Sol', amount_cents: 9900, currency: 'BRL', status: 'open', overdue: true,
  period_start: '2026-01-10T09:00:00+00:00', period_end: '2026-02-10T09:00:00+00:00', due_at: '2026-01-15T09:00:00+00:00',
  paid_at: null, payment_method: null, notes: null,
}
