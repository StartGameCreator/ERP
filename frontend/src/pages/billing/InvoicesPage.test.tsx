import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listInvoices, payInvoice, voidInvoice } from '../../features/billing/api'
import { resellerUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { overdueInvoice } from './billing.fixtures'
import InvoicesPage from './InvoicesPage'

vi.mock('../../features/billing/api', async (original) => ({
  ...(await original<typeof import('../../features/billing/api')>()),
  listInvoices: vi.fn(), payInvoice: vi.fn(), voidInvoice: vi.fn(),
}))

describe('tela de faturas', () => {
  beforeEach(() => {
    vi.mocked(listInvoices).mockReset().mockResolvedValue({ rows: [overdueInvoice] })
    vi.mocked(payInvoice).mockReset().mockResolvedValue({ ...overdueInvoice, status: 'paid' })
    vi.mocked(voidInvoice).mockReset().mockResolvedValue({ ...overdueInvoice, status: 'void' })
  })

  it('destaca a fatura vencida', async () => {
    renderWithProviders(<InvoicesPage />, { user: resellerUser(['billing.manage']) })

    const table = await screen.findByRole('table', { name: 'Faturas' })
    expect(within(table).getByText('Vencida')).toBeInTheDocument()
    expect(within(table).getByText('F1000')).toBeInTheDocument()
  })

  it('registra o pagamento com forma e data', async () => {
    const user = userEvent.setup()
    renderWithProviders(<InvoicesPage />, { user: resellerUser(['billing.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Registrar pagamento da fatura F1000' }))
    const dialog = screen.getByRole('dialog', { name: 'Registrar pagamento — F1000' })
    await user.selectOptions(within(dialog).getByLabelText('Forma de pagamento'), 'boleto')
    await user.click(within(dialog).getByRole('button', { name: 'Registrar pagamento' }))

    await waitFor(() => expect(vi.mocked(payInvoice).mock.calls[0]?.[1]).toMatchObject({ method: 'boleto', paid_at: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/) }))
  })

  it('anular exige o motivo', async () => {
    const user = userEvent.setup()
    renderWithProviders(<InvoicesPage />, { user: resellerUser(['billing.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Anular fatura F1000' }))
    const dialog = screen.getByRole('dialog', { name: 'Anular fatura F1000' })
    expect(within(dialog).getByRole('button', { name: 'Anular fatura' })).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Motivo da anulação'), 'Cobrança em duplicidade')
    await user.click(within(dialog).getByRole('button', { name: 'Anular fatura' }))

    await waitFor(() => expect(voidInvoice).toHaveBeenCalledWith('i1', 'Cobrança em duplicidade'))
  })
})
