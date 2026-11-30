import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { closeCash, getCashSession, listAccounts, openCash } from '../../features/finance/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import AccountsPage from './AccountsPage'
import { bank, cash } from './finance.fixtures'

vi.mock('../../features/finance/api', async (original) => ({
  ...(await original<typeof import('../../features/finance/api')>()),
  listAccounts: vi.fn(), openCash: vi.fn(), closeCash: vi.fn(), getCashSession: vi.fn(), getStatement: vi.fn(), listCategories: vi.fn(), postEntry: vi.fn(), transfer: vi.fn(), saveAccount: vi.fn(),
}))

describe('contas e caixa', () => {
  beforeEach(() => {
    vi.mocked(listAccounts).mockReset().mockResolvedValue([cash, bank])
    vi.mocked(openCash).mockReset().mockResolvedValue({} as never)
    vi.mocked(closeCash).mockReset().mockResolvedValue({} as never)
  })

  it('mostra saldos e o total; abre o caixa fechado', async () => {
    const user = userEvent.setup()
    renderWithProviders(<AccountsPage />, { user: tenantUser(['finance.view', 'finance.manage']) })

    expect(await screen.findByTestId('accounts-total')).toHaveTextContent(/R\$\s2\.600,00/)
    await user.click(screen.getByRole('button', { name: 'Abrir caixa Caixa' }))

    await waitFor(() => expect(vi.mocked(openCash).mock.calls[0]?.[0]).toBe('cash'))
  })

  it('fechamento mostra o esperado e a quebra antes de confirmar', async () => {
    vi.mocked(listAccounts).mockResolvedValue([{ ...cash, open_session_id: 'sess1' }, bank])
    vi.mocked(getCashSession).mockResolvedValue({ id: 'sess1', account: { id: 'cash', name: 'Caixa' }, status: 'open', opening_balance_cents: 0, opened_at: null, expected_cents: null, counted_cents: null, difference_cents: null, closed_at: null, notes: null, in_cents: 10000, out_cents: 0, current_balance_cents: 10000 })
    const user = userEvent.setup()
    renderWithProviders(<AccountsPage />, { user: tenantUser(['finance.view', 'finance.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Fechar caixa Caixa' }))
    const dialog = screen.getByRole('dialog', { name: 'Fechar caixa — Caixa' })
    expect(await within(dialog).findByTestId('cash-expected')).toHaveTextContent(/R\$\s100,00/)
    await user.type(within(dialog).getByLabelText('Valor contado (R$)'), '95')
    expect(within(dialog).getByRole('status')).toHaveTextContent(/Quebra de R\$\s5,00/)
    await user.click(within(dialog).getByRole('button', { name: 'Fechar caixa' }))

    await waitFor(() => expect(closeCash).toHaveBeenCalledWith('sess1', 9500))
  })

  it('operador de caixa vê só o caixa, sem saldos', async () => {
    renderWithProviders(<AccountsPage />, { user: tenantUser(['cash.operate']) })

    expect(await screen.findByRole('button', { name: 'Abrir caixa Caixa' })).toBeInTheDocument()
    expect(screen.queryByText('Banco do Brasil')).not.toBeInTheDocument()
    expect(screen.queryByTestId('accounts-total')).not.toBeInTheDocument()
  })
})
