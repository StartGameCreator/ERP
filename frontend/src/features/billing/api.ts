import { request } from '../../lib/api'
import type { Pagination } from '../../lib/types'

export type Cycle = 'monthly' | 'quarterly' | 'yearly'
export const CYCLES: Array<{ value: Cycle; label: string }> = [
  { value: 'monthly', label: 'Mensal' },
  { value: 'quarterly', label: 'Trimestral' },
  { value: 'yearly', label: 'Anual' },
]
export const cycleLabel = (c: Cycle) => CYCLES.find((x) => x.value === c)?.label ?? c

/** Limites do plano conforme quem compra: revendedor (empresas) ou empresa (usuários e filiais). */
export const LIMIT_FIELDS = {
  reseller: [{ key: 'max_tenants', label: 'Limite de empresas' }],
  tenant: [
    { key: 'max_users', label: 'Limite de usuários' },
    { key: 'max_branches', label: 'Limite de filiais' },
  ],
} as const

export interface Plan {
  id: string
  name: string
  description: string | null
  status: 'active' | 'archived'
  audience: 'reseller' | 'tenant'
  trial_days: number
  limits: { max_users?: number; max_branches?: number; max_tenants?: number }
  modules: string[]
  prices: Partial<Record<Cycle, number>>
}

export type SubscriptionStatus = 'trialing' | 'active' | 'past_due' | 'suspended' | 'canceled'

export interface Subscription {
  id: string
  customer: { type: 'tenant' | 'reseller'; id: string; name: string | null }
  plan: { id: string; name: string | null }
  cycle: Cycle
  amount_cents: number
  status: SubscriptionStatus
  trial_ends_at: string | null
  current_period_end: string | null
  canceled_at: string | null
}

export interface Invoice {
  id: string
  number: string
  subscription_id: string
  customer_name: string | null
  amount_cents: number
  currency: string
  status: 'open' | 'paid' | 'void'
  overdue: boolean
  period_start: string
  period_end: string
  due_at: string
  paid_at: string | null
  payment_method: string | null
  notes: string | null
}

/** Situação exibida: fatura em aberto e vencida aparece como "Vencida". */
export const invoiceStatus = (i: Invoice): string => (i.overdue ? 'overdue' : i.status)

export interface ModuleOption {
  code: string
  name: string
}

export interface MyBilling {
  subscription: (Subscription & { plan_details: Plan }) | null
  invoices: Invoice[]
  modules: ModuleOption[]
}

export interface Page<T> {
  rows: T[]
  pagination?: Pagination
}

async function page<T>(url: string, params: Record<string, unknown>): Promise<Page<T>> {
  const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== ''))
  const { data, meta } = await request<T[]>({ method: 'get', url, params: clean })
  return { rows: data, pagination: meta.pagination }
}

export async function listPlans(status?: string): Promise<Plan[]> {
  return (await request<Plan[]>({ method: 'get', url: '/billing/plans', params: status ? { status } : {} })).data
}
export async function listModules(): Promise<ModuleOption[]> {
  return (await request<ModuleOption[]>({ method: 'get', url: '/billing/modules' })).data
}
export interface PlanInput {
  name: string
  description: string | null
  status: 'active' | 'archived'
  trial_days: number
  prices: Partial<Record<Cycle, number | null>>
  limits: Record<string, number | null>
  modules: string[]
}
export async function createPlan(input: PlanInput): Promise<Plan> {
  return (await request<Plan>({ method: 'post', url: '/billing/plans', data: input })).data
}
export async function updatePlan(id: string, input: PlanInput): Promise<Plan> {
  return (await request<Plan>({ method: 'put', url: `/billing/plans/${id}`, data: input })).data
}

export const listSubscriptions = (params: { status?: string; page?: number } = {}) => page<Subscription>('/billing/subscriptions', { per_page: 25, ...params })
export async function createSubscription(input: { customer_id: string; plan_id: string; cycle: Cycle }): Promise<Subscription> {
  return (await request<Subscription>({ method: 'post', url: '/billing/subscriptions', data: input })).data
}
export async function changeSubscription(id: string, input: { plan_id: string; cycle: Cycle }): Promise<Subscription> {
  return (await request<Subscription>({ method: 'patch', url: `/billing/subscriptions/${id}`, data: input })).data
}
export async function cancelSubscription(id: string): Promise<Subscription> {
  return (await request<Subscription>({ method: 'post', url: `/billing/subscriptions/${id}/cancel` })).data
}

export const listInvoices = (params: { status?: string; page?: number } = {}) => page<Invoice>('/billing/invoices', { per_page: 25, ...params })
export async function payInvoice(id: string, input: { method: string; paid_at?: string; notes?: string }): Promise<Invoice> {
  return (await request<Invoice>({ method: 'post', url: `/billing/invoices/${id}/pay`, data: input })).data
}
export async function voidInvoice(id: string, notes: string): Promise<Invoice> {
  return (await request<Invoice>({ method: 'post', url: `/billing/invoices/${id}/void`, data: { notes } })).data
}

export async function fetchMyBilling(): Promise<MyBilling> {
  return (await request<MyBilling>({ method: 'get', url: '/billing/my' })).data
}
