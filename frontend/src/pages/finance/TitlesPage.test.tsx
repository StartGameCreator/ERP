import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getCharges, getTitle, listAccounts, listTitles, reverseSettlement, settleTitle } from '../../features/finance/api'
import { listSupport } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { bank, cash, overdueTitle } from './finance.fixtures'
import TitlesPage from './TitlesPage'

vi.mock('../../features/finance/api', async (original) => ({
  ...(await original<typeof import('../../features/finance/api')>()),
  listTitles: vi.fn(), getTitle: vi.fn(), getCharges: vi.fn(), settleTitle: vi.fn(), reverseSettlement: vi.fn(), cancelTitle: vi.fn(), listAccounts: vi.fn(), listCategories: vi.fn(), saveTitle: vi.fn(),
}))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listSupport: vi.fn(), listPeople: vi.fn() }))

const manager = tenantUser(['finance.view', 'finance.manage'])

describe('contas a receber', () => {
  beforeEach(() => {
    vi.mocked(listTitles).mockReset().mockResolvedValue({ rows: [overdueTitle], meta: { open_total_cents: 100000 } })
    vi.mocked(listAccounts).mockReset().mockResolvedValue([cash, bank])
    vi.mocked(listSupport).mockReset().mockResolvedValue([])
    vi.mocked(getCharges).mockReset().mockResolvedValue({ days_late: 15, interest_cents: 500, fine_cents: 2000, open_cents: 100000 })
    vi.mocked(settleTitle).mockReset().mockResolvedValue({ ...overdueTitle, status: 'paid', settlement_id: 's1', total_cents: 102500 })
  })

  it('mostra o vencido em destaque e o total em aberto', async () => {
    renderWithProviders(<TitlesPage kind="receivable" />, { user: tenantUser(['finance.view']) })

    const table = await screen.findByRole('table', { name: 'Contas a receber' })
    expect(within(table).getByText('Vencida')).toBeInTheDocument()
    expect(screen.getByTestId('open-total')).toHaveTextContent(/R\$\s1\.000,00/)
    expect(within(table).queryByRole('button', { name: 'Receber título 12' })).not.toBeInTheDocument()
  })

  it('recebe com juros e multa sugeridos, na conta bancária por padrão', async () => {
    const user = userEvent.setup()
    renderWithProviders(<TitlesPage kind="receivable" />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Receber título 12' }))
    const dialog = screen.getByRole('dialog', { name: 'Receber título 12' })
    await waitFor(() => expect(within(dialog).getByLabelText('Multa (R$)')).toHaveValue('20,00'))
    expect(within(dialog).getByLabelText('Juros (R$)')).toHaveValue('5,00')
    expect(within(dialog).getByTestId('settle-total')).toHaveTextContent(/R\$\s1\.025,00/)
    expect(within(dialog).getByLabelText('Conta')).toHaveValue('bank')
    expect(within(dialog).getByRole('option', { name: 'Caixa (caixa fechado)' })).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Confirmar recebimento' }))

    await waitFor(() => expect(vi.mocked(settleTitle).mock.calls[0]).toEqual(['t1', expect.objectContaining({ account_id: 'bank', principal_cents: 100000, interest_cents: 500, fine_cents: 2000, discount_cents: 0 })]))
  })

  it('baixa parcial com desconto', async () => {
    const user = userEvent.setup()
    renderWithProviders(<TitlesPage kind="receivable" />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Receber título 12' }))
    const dialog = screen.getByRole('dialog', { name: 'Receber título 12' })
    await waitFor(() => expect(within(dialog).getByLabelText('Multa (R$)')).toHaveValue('20,00'))
    await user.clear(within(dialog).getByLabelText('Valor baixado (R$)'))
    await user.type(within(dialog).getByLabelText('Valor baixado (R$)'), '400')
    await user.clear(within(dialog).getByLabelText('Juros (R$)'))
    await user.clear(within(dialog).getByLabelText('Multa (R$)'))
    await user.type(within(dialog).getByLabelText('Desconto (R$)'), '10')

    expect(within(dialog).getByTestId('settle-total')).toHaveTextContent(/R\$\s390,00/)
    await user.click(within(dialog).getByRole('button', { name: 'Confirmar recebimento' }))
    await waitFor(() => expect(vi.mocked(settleTitle).mock.calls[0]?.[1]).toMatchObject({ principal_cents: 40000, interest_cents: 0, fine_cents: 0, discount_cents: 1000 }))
  })

  it('estorna uma baixa no detalhe do título', async () => {
    vi.mocked(getTitle).mockResolvedValue({ ...overdueTitle, status: 'paid', open_cents: 0, paid_cents: 100000, notes: null,
      settlements: [{ id: 's1', paid_at: '2026-11-28', principal_cents: 100000, interest_cents: 0, fine_cents: 0, discount_cents: 0, total_cents: 100000, account: 'Banco do Brasil', reversed: false }] })
    vi.mocked(reverseSettlement).mockResolvedValue(overdueTitle)
    const user = userEvent.setup()
    renderWithProviders(<TitlesPage kind="receivable" />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Detalhes do título 12' }))
    await user.click(await screen.findByRole('button', { name: 'Estornar baixa de 28/11/2026' }))

    await waitFor(() => expect(vi.mocked(reverseSettlement).mock.calls[0]?.[0]).toBe('s1'))
  })
})
