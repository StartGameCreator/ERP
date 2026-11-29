import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { posBootstrap, posLookup, posSell } from '../../features/pos/api'
import { printHtml } from '../../lib/print'
import type { PosBootstrap, PosLine } from '../../features/pos/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import PosPage from './PosPage'

vi.mock('../../features/pos/api', () => ({ posBootstrap: vi.fn(), posLookup: vi.fn(), posSell: vi.fn() }))
vi.mock('../../lib/print', async (original) => ({ ...(await original<typeof import('../../lib/print')>()), printHtml: vi.fn() }))
vi.mock('../../features/fiscal/api', async (original) => ({ ...(await original<typeof import('../../features/fiscal/api')>()), openDocumentFile: vi.fn() }))

const pao: PosLine = { product_id: 'p1', code: 'PAO', name: 'Pão francês', barcode: null, unit: 'KG', decimals: 3, unit_price_cents: 1590, quantity: '1', discount_cents: 0 }
const bolo: PosLine = { ...pao, product_id: 'p2', code: 'BOLO', name: 'Bolo', unit: 'UN', decimals: 0, unit_price_cents: 3000 }
const boot = (extra: Partial<PosBootstrap> = {}): PosBootstrap => ({
  branches: [{ id: 'b1', name: 'Matriz', uf: 'GO', nfce_ready: true }],
  payment_methods: [{ id: 'm-cash', name: 'Dinheiro', type: 'cash' }, { id: 'm-pix', name: 'Pix', type: 'pix' }],
  cash_sessions: [{ id: 's1', account_id: 'a1', account: { name: 'Caixa', branch_id: null }, opened_at: null }],
  requires_cash_session: true, fiscal: true, quick_products: [bolo], ...extra,
})
const seller = { ...tenantUser(['pos.sell']), modules: ['pdv', 'fiscal'] }

describe('PDV', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.mocked(posBootstrap).mockResolvedValue(boot())
    vi.mocked(posLookup).mockReset()
    vi.mocked(posSell).mockReset()
  })

  it('leitor digita o código e Enter: produto entra no carrinho; multiplicador e atalho somam', async () => {
    vi.mocked(posLookup).mockImplementation(async (q) => (q === 'BOLO' ? [bolo] : [pao]))
    const user = userEvent.setup()
    renderWithProviders(<PosPage />, { user: seller })

    const search = await screen.findByLabelText('Código, código de barras ou nome (F2)')
    await user.type(search, '3*BOLO{Enter}')
    await waitFor(() => expect(posLookup).toHaveBeenCalledWith('BOLO'))
    const cart = screen.getByRole('region', { name: 'Carrinho' })
    expect(await within(cart).findByLabelText('Quantidade de Bolo')).toHaveTextContent('3')

    await user.click(screen.getByRole('button', { name: 'Adicionar Bolo' }))
    expect(within(cart).getByLabelText('Quantidade de Bolo')).toHaveTextContent('4')
    expect(screen.getByTestId('pos-total')).toHaveTextContent(/R\$\s120,00/)
    expect(search).toHaveValue('')
  })

  it('paga com Pix e dinheiro, mostra o troco e finaliza com NFC-e', async () => {
    vi.mocked(posLookup).mockResolvedValue([bolo])
    vi.mocked(posSell).mockResolvedValue({
      id: 'o1', number: 41, invoiced_at: null, customer: { name: 'CONSUMIDOR FINAL', document: null }, items: [], subtotal_cents: 6000, discount_cents: 0, taxes_added_cents: 0, total_cents: 6000,
      payments: [], change_cents: 1000, document: { id: 'd1', model: 65, number: 9, status: 'contingency', status_label: 'Emitida em contingência' } as never, document_error: null,
    })
    const user = userEvent.setup()
    renderWithProviders(<PosPage />, { user: seller })

    await user.type(await screen.findByLabelText('Código, código de barras ou nome (F2)'), '2*BOLO{Enter}')
    await user.click(await screen.findByRole('button', { name: 'Pagar (F4)' }))
    const pay = screen.getByRole('dialog', { name: 'Pagamento' })
    await user.click(within(pay).getByRole('button', { name: 'Pix' }))
    await user.clear(within(pay).getByLabelText('Pix'))
    await user.type(within(pay).getByLabelText('Pix'), '20')
    expect(within(pay).getByTestId('pay-remaining')).toHaveTextContent(/R\$\s40,00/)
    await user.click(within(pay).getByRole('button', { name: /\+ R\$\s50,00/ }))
    expect(within(pay).getByTestId('pay-change')).toHaveTextContent(/R\$\s10,00/)
    await user.type(within(pay).getByLabelText('CPF ou CNPJ'), '529.982.247-25')
    await user.click(within(pay).getByRole('button', { name: 'Finalizar venda' }))

    await waitFor(() => expect(vi.mocked(posSell).mock.calls[0]?.[0]).toEqual({
      branch_id: 'b1', cash_session_id: 's1', document: 'nfce', customer_document: '52998224725',
      items: [{ product_id: 'p2', quantity: '2', discount_cents: 0 }],
      payments: [{ payment_method_id: 'm-pix', amount_cents: 2000 }, { payment_method_id: 'm-cash', amount_cents: 5000 }],
    }))
    const done = await screen.findByRole('dialog', { name: 'Venda concluída' })
    expect(within(done).getByTestId('pos-change')).toHaveTextContent(/R\$\s10,00/)
    expect(within(done).getByRole('button', { name: 'Imprimir DANFCE' })).toBeInTheDocument()
    expect(within(done).getByText(/saiu em contingência off-line/)).toBeInTheDocument()
    await user.selectOptions(within(done).getByLabelText('Bobina'), '58')
    await user.click(within(done).getByRole('button', { name: 'Cupom resumido' }))
    expect(vi.mocked(printHtml).mock.calls[0][0]).toContain('size: 58mm auto')
    expect(localStorage.getItem('pdv.paper')).toBe('58')
    await user.click(within(done).getByRole('button', { name: 'Nova venda' }))
    expect(screen.getByTestId('pos-total')).toHaveTextContent(/R\$\s0,00/)
  })

  it('troco no Pix é bloqueado', async () => {
    vi.mocked(posLookup).mockResolvedValue([bolo])
    const user = userEvent.setup()
    renderWithProviders(<PosPage />, { user: seller })

    await user.type(await screen.findByLabelText('Código, código de barras ou nome (F2)'), 'BOLO{Enter}')
    await user.click(await screen.findByRole('button', { name: 'Pagar (F4)' }))
    const pay = screen.getByRole('dialog', { name: 'Pagamento' })
    await user.click(within(pay).getByRole('button', { name: 'Pix' }))
    await user.clear(within(pay).getByLabelText('Pix'))
    await user.type(within(pay).getByLabelText('Pix'), '50')

    expect(within(pay).getByRole('alert')).toHaveTextContent('Troco só em dinheiro')
    expect(within(pay).getByRole('button', { name: 'Finalizar venda' })).toBeDisabled()
  })

  it('sem caixa aberto avisa e não deixa pagar', async () => {
    vi.mocked(posBootstrap).mockResolvedValue(boot({ cash_sessions: [] }))
    renderWithProviders(<PosPage />, { user: seller })

    expect(await screen.findByRole('alert')).toHaveTextContent('Nenhum caixa aberto')
    expect(screen.getByRole('button', { name: 'Pagar (F4)' })).toBeDisabled()
  })
})
