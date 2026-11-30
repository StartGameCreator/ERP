import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getCashFlow, getFinanceSettings, importStatement, lineCandidates, listAccounts, listStatementLines, matchLine, saveFinanceSettings } from '../../features/finance/api'
import { listSupport } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import CashFlowPage from './CashFlowPage'
import { bank, cash } from './finance.fixtures'
import FinanceSettingsPage from './FinanceSettingsPage'
import ReconciliationPage from './ReconciliationPage'

vi.mock('../../features/finance/api', async (original) => ({
  ...(await original<typeof import('../../features/finance/api')>()),
  getCashFlow: vi.fn(), listAccounts: vi.fn(), listStatementLines: vi.fn(), importStatement: vi.fn(), lineCandidates: vi.fn(), matchLine: vi.fn(),
  unmatchLine: vi.fn(), ignoreLine: vi.fn(), lineEntry: vi.fn(), listCategories: vi.fn(), getFinanceSettings: vi.fn(), saveFinanceSettings: vi.fn(),
}))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listSupport: vi.fn(), saveSupport: vi.fn(), deleteSupport: vi.fn() }))

const manager = tenantUser(['finance.view', 'finance.manage'])

describe('fluxo de caixa', () => {
  it('mostra vencidos e o saldo projetado por período', async () => {
    vi.mocked(getCashFlow).mockResolvedValue({
      from: '2026-11-28', to: '2026-12-31', group: 'month', opening_balance: 100000, overdue_receivable: 700, overdue_payable: 0, closing_projected: 130000,
      periods: [{ period: '2026-11', start: '2026-11-28', end: '2026-11-30', realized_in: 50000, realized_out: 20000, forecast_in: 0, forecast_out: 0, net: 30000, projected_balance: 130000 }],
    })
    renderWithProviders(<CashFlowPage />, { user: manager })

    expect(await screen.findByTestId('projected')).toHaveTextContent(/R\$\s1\.300,00/)
    expect(screen.getByRole('table', { name: 'Fluxo de caixa por período' })).toHaveTextContent(/novembro de 2026/)
  })
})

describe('conciliação', () => {
  beforeEach(() => {
    vi.mocked(listAccounts).mockResolvedValue([cash, bank])
    vi.mocked(listStatementLines).mockResolvedValue([{ id: 'l1', posted_at: '2026-11-28', amount_cents: 15000, memo: 'PIX RECEBIDO', status: 'unmatched', entry: null }])
    vi.mocked(importStatement).mockResolvedValue({ imported: 2, duplicates: 0, matched: 1 })
  })

  it('importa o OFX na conta bancária (caixa não aparece)', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ReconciliationPage />, { user: manager })

    expect(await screen.findByRole('option', { name: 'Banco do Brasil' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Caixa' })).not.toBeInTheDocument()
    const file = new File(['<OFX>'], 'extrato.ofx')
    await user.upload(screen.getByLabelText('Importar extrato (.ofx)'), file)

    await waitFor(() => expect(importStatement).toHaveBeenCalledWith('bank', file))
  })

  it('pareia a linha com um lançamento compatível', async () => {
    vi.mocked(lineCandidates).mockResolvedValue([{ id: 'e1', account_id: 'bank', direction: 'in', amount_cents: 15000, signed_cents: 15000, entry_date: '2026-11-27', origin: 'settlement', description: 'Recebimento — título 12', category: 'Vendas', title_id: 't1', reconciled: false }])
    vi.mocked(matchLine).mockResolvedValue({} as never)
    const user = userEvent.setup()
    renderWithProviders(<ReconciliationPage />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Parear linha PIX RECEBIDO' }))
    await user.click(await within(screen.getByRole('dialog', { name: 'Parear com lançamento' })).findByRole('button', { name: 'Parear com Recebimento — título 12' }))

    await waitFor(() => expect(matchLine).toHaveBeenCalledWith('l1', 'e1'))
  })
})

describe('plano de contas', () => {
  it('salva os encargos em pontos-base (1,5% → 150)', async () => {
    vi.mocked(listSupport).mockResolvedValue([])
    vi.mocked(getFinanceSettings).mockResolvedValue({ interest_monthly_bp: 100, fine_bp: 200 })
    vi.mocked(saveFinanceSettings).mockResolvedValue({ interest_monthly_bp: 150, fine_bp: 200 })
    const user = userEvent.setup()
    renderWithProviders(<FinanceSettingsPage />, { user: manager })

    const interest = await screen.findByLabelText('Juros ao mês (%)')
    expect(interest).toHaveValue('1')
    await user.clear(interest)
    await user.type(interest, '1,5')
    await user.click(screen.getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(saveFinanceSettings).mock.calls[0]?.[0]).toEqual({ interest_monthly_bp: 150, fine_bp: 200 }))
  })
})
