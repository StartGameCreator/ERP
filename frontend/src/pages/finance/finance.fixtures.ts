import type { Account, Title } from '../../features/finance/api'

export const overdueTitle: Title = {
  id: 't1', kind: 'receivable', number: 12, status: 'open', overdue: true, person: { id: 'p1', name: 'Ana Cliente' }, category: { id: 'c1', name: 'Vendas' },
  description: 'Pedido de venda 7', installment: 1, installments: 1, document_type: 'sales_order', document_id: 'o1', issue_date: '2026-10-01', due_date: '2026-10-15',
  amount_cents: 100000, paid_cents: 0, deducted_cents: 0, open_cents: 100000, interest_cents: 0, fine_cents: 0, discount_cents: 0,
}

const account = (over: Partial<Account>): Account => ({
  id: 'a', type: 'bank', name: 'Conta', branch_id: null, bank_code: null, agency: null, number: null, opening_balance_cents: 0, opening_date: '2026-11-01', active: true, balance_cents: 0, open_session_id: null, ...over,
})
export const bank = account({ id: 'bank', type: 'bank', name: 'Banco do Brasil', balance_cents: 250000, agency: '1234', number: '5678-9' })
export const cash = account({ id: 'cash', type: 'cash', name: 'Caixa', balance_cents: 10000 })
