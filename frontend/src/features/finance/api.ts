import { request } from '../../lib/api'
import type { ApiMeta } from '../../lib/types'

const data = async <T>(config: Parameters<typeof request>[0]) => (await request<T>(config)).data
const clean = (p: Record<string, unknown>) => Object.fromEntries(Object.entries(p).filter(([, v]) => v !== undefined && v !== '' && v !== null))

export type TitleKind = 'receivable' | 'payable'
export interface Title {
  id: string
  kind: TitleKind
  number: number
  status: 'open' | 'partial' | 'paid' | 'canceled'
  overdue: boolean
  person: { id: string; name: string } | null
  category: { id: string; name: string } | null
  description: string
  installment: number
  installments: number
  document_type: string | null
  document_id: string | null
  issue_date: string
  due_date: string
  amount_cents: number
  paid_cents: number
  deducted_cents: number
  open_cents: number
  interest_cents: number
  fine_cents: number
  discount_cents: number
}
export interface SettlementRow {
  id: string
  paid_at: string
  principal_cents: number
  interest_cents: number
  fine_cents: number
  discount_cents: number
  total_cents: number
  account: string | null
  reversed: boolean
}
export interface TitleDetail extends Title { notes: string | null; settlements: SettlementRow[] }

export interface Account {
  id: string
  type: 'bank' | 'cash' | 'wallet'
  name: string
  branch_id: string | null
  bank_code: string | null
  agency: string | null
  number: string | null
  opening_balance_cents: number
  opening_date: string | null
  active: boolean
  balance_cents: number
  open_session_id: string | null
}
export interface Entry {
  id: string
  account_id: string
  direction: 'in' | 'out'
  amount_cents: number
  signed_cents: number
  entry_date: string
  origin: string
  description: string
  category: string | null
  title_id: string | null
  reconciled: boolean
}
export interface Category { id: string; type: 'income' | 'expense'; name: string; parent_id: string | null; system_key: string | null; active: boolean }
export interface CashSession {
  id: string
  account: { id: string; name: string | null }
  status: 'open' | 'closed'
  opening_balance_cents: number
  opened_at: string | null
  expected_cents: number | null
  counted_cents: number | null
  difference_cents: number | null
  closed_at: string | null
  notes: string | null
  in_cents?: number
  out_cents?: number
  current_balance_cents?: number
}
export interface CashFlowPeriod { period: string; start: string; end: string; realized_in: number; realized_out: number; forecast_in: number; forecast_out: number; net: number; projected_balance: number }
export interface CashFlow { from: string; to: string; group: string; opening_balance: number; overdue_receivable: number; overdue_payable: number; periods: CashFlowPeriod[]; closing_projected: number }
export interface StatementLine { id: string; posted_at: string; amount_cents: number; memo: string | null; status: 'unmatched' | 'matched' | 'ignored'; entry: Entry | null }

// Títulos
export async function listTitles(p: { kind: TitleKind; status?: string; q?: string; page?: number }): Promise<{ rows: Title[]; meta: ApiMeta & { open_total_cents?: number } }> {
  const res = await request<Title[]>({ method: 'get', url: '/finance/titles', params: clean({ per_page: 25, ...p }) })
  return { rows: res.data, meta: res.meta as ApiMeta & { open_total_cents?: number } }
}
export const getTitle = (id: string) => data<TitleDetail>({ method: 'get', url: `/finance/titles/${id}` })
export interface TitleInput { kind?: TitleKind; description: string; amount_cents: number; due_date: string; person_id: string | null; category_id: string | null; notes: string | null }
export const saveTitle = (input: TitleInput, id?: string) => data<Title>({ method: id ? 'put' : 'post', url: id ? `/finance/titles/${id}` : '/finance/titles', data: input })
export const cancelTitle = (id: string) => data<Title>({ method: 'post', url: `/finance/titles/${id}/cancel` })
export const getCharges = (id: string, paidAt: string) => data<{ days_late: number; interest_cents: number; fine_cents: number; open_cents: number }>({ method: 'get', url: `/finance/titles/${id}/charges`, params: { paid_at: paidAt } })
export interface SettleInput { account_id: string; paid_at: string; principal_cents: number; interest_cents: number; fine_cents: number; discount_cents: number; payment_method_id: string | null }
export const settleTitle = (id: string, input: SettleInput) => data<Title & { settlement_id: string; total_cents: number }>({ method: 'post', url: `/finance/titles/${id}/settle`, data: input })
export const reverseSettlement = (id: string) => data<Title>({ method: 'post', url: `/finance/settlements/${id}/reverse` })

// Contas, lançamentos, caixa
export const listAccounts = () => data<Account[]>({ method: 'get', url: '/finance/accounts' })
export const saveAccount = (input: Partial<Account>, id?: string) => data<Account>({ method: id ? 'put' : 'post', url: id ? `/finance/accounts/${id}` : '/finance/accounts', data: input })
export async function getStatement(id: string, from: string, to: string): Promise<{ rows: Entry[]; previous: number; balance: number }> {
  const res = await request<Entry[]>({ method: 'get', url: `/finance/accounts/${id}/statement`, params: { from, to, per_page: 200 } })
  const meta = res.meta as ApiMeta & { previous_balance_cents: number; balance_cents: number }
  return { rows: res.data, previous: meta.previous_balance_cents, balance: meta.balance_cents }
}
export const postEntry = (accountId: string, input: { direction: 'in' | 'out'; amount_cents: number; entry_date: string; category_id: string; description: string }) =>
  data<Entry>({ method: 'post', url: `/finance/accounts/${accountId}/entries`, data: input })
export const transfer = (input: { from_account_id: string; to_account_id: string; amount_cents: number; entry_date: string; description?: string }) =>
  data<{ transfer_id: string }>({ method: 'post', url: '/finance/transfers', data: input })
export const openCash = (accountId: string) => data<CashSession>({ method: 'post', url: '/finance/cash-sessions', data: { account_id: accountId } })
export const getCashSession = (id: string) => data<CashSession>({ method: 'get', url: `/finance/cash-sessions/${id}` })
export const closeCash = (id: string, counted_cents: number, notes?: string) => data<CashSession>({ method: 'post', url: `/finance/cash-sessions/${id}/close`, data: { counted_cents, notes } })
export const listCashSessions = (accountId?: string) => data<CashSession[]>({ method: 'get', url: '/finance/cash-sessions', params: clean({ account_id: accountId }) })

// Plano de contas e configurações
export const listCategories = () => data<Category[]>({ method: 'get', url: '/finance/categories' })
export const getFinanceSettings = () => data<{ interest_monthly_bp: number; fine_bp: number }>({ method: 'get', url: '/finance/settings' })
export const saveFinanceSettings = (input: { interest_monthly_bp: number; fine_bp: number }) => data<{ interest_monthly_bp: number; fine_bp: number }>({ method: 'put', url: '/finance/settings', data: input })

// Fluxo de caixa
export const getCashFlow = (p: { from: string; to: string; group: string }) => data<CashFlow>({ method: 'get', url: '/finance/cash-flow', params: p })

// Conciliação
export async function importStatement(accountId: string, file: File): Promise<{ imported: number; duplicates: number; matched: number }> {
  const form = new FormData()
  form.append('account_id', accountId)
  form.append('file', file)
  return data({ method: 'post', url: '/finance/statement-imports', data: form })
}
export const listStatementLines = (accountId: string, status?: string) => data<StatementLine[]>({ method: 'get', url: '/finance/statement-lines', params: clean({ account_id: accountId, status, per_page: 200 }) })
export const lineCandidates = (id: string) => data<Entry[]>({ method: 'get', url: `/finance/statement-lines/${id}/candidates` })
export const matchLine = (id: string, entryId: string) => data<StatementLine>({ method: 'post', url: `/finance/statement-lines/${id}/match`, data: { entry_id: entryId } })
export const unmatchLine = (id: string) => data<StatementLine>({ method: 'post', url: `/finance/statement-lines/${id}/unmatch` })
export const ignoreLine = (id: string) => data<StatementLine>({ method: 'post', url: `/finance/statement-lines/${id}/ignore` })
export const lineEntry = (id: string, category_id: string, description: string) => data<StatementLine>({ method: 'post', url: `/finance/statement-lines/${id}/entry`, data: { category_id, description } })

export const ACCOUNT_TYPES: Record<Account['type'], string> = { bank: 'Banco', cash: 'Caixa', wallet: 'Carteira digital' }
export const today = () => new Date().toISOString().slice(0, 10)
