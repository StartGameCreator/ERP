import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getInbound, listInbound, receiveInbound, updateInbound, uploadInbound } from '../../features/fiscal/api'
import type { InboundDetail } from '../../features/fiscal/api'
import { listProducts } from '../../features/masterdata/api'
import type { Product } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import InboundDetailPage from './InboundDetailPage'
import InboundListPage from './InboundListPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  listInbound: vi.fn(), uploadInbound: vi.fn(), getInbound: vi.fn(), updateInbound: vi.fn(), receiveInbound: vi.fn(), discardInbound: vi.fn(),
}))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listProducts: vi.fn() }))

const buyer = { ...tenantUser(['purchases.view', 'purchases.manage']), modules: ['estoque', 'fiscal'] }
const credits = { icms: 1200, ipi: 0, pis: 162, cofins: 745, icms_ciap: 0, cbs: 0, ibs: 0, pis_cofins_base: 9800, nature: '01', item_type: '00' }
const doc: InboundDetail = {
  id: 'n1', access_key: '5226…', series: 1, number: 1234, supplier_name: 'Moinho Central Ltda', supplier_document: '11444777000161', total_cents: 41000,
  status: 'pending', status_label: 'Aguardando conferência', authorized: true, purchase_order_id: null, issued_at: '2026-11-20T10:00:00-03:00',
  branch: { id: 'b1', name: 'Matriz' }, divergences_count: 0, operation_name: 'VENDA', protocol: '152260000012345', supplier_id: 's1', supplier_uf: 'DF',
  products_cents: 40000, totals: {}, installments: [{ number: '001', due_date: '2026-12-20', amount_cents: 20500 }], divergences: [], received_at: null,
  open_purchase_orders: [{ id: 'po1', number: 77, issue_date: '2026-11-10', total_cents: 8000 }],
  items: [
    { id: 'i1', position: 1, supplier_code: 'FAR-10', description: 'FARINHA', gtin: '7891234567895', ncm: '19059090', cfop: '6102', unit: 'KG', quantity: '10.0000', conversion_factor: '1.000000', gross_cents: 10000, discount_cents: 0, credits, cost_cents: 8893, product: { id: 'p1', code: 'PAO', name: 'Pão francês', unit: 'KG', sped_item_type: '00' } },
    { id: 'i2', position: 2, supplier_code: 'F-200', description: 'BOLO CX C/ 6', gtin: null, ncm: '19059090', cfop: '6102', unit: 'CX', quantity: '2.0000', conversion_factor: '1.000000', gross_cents: 30000, discount_cents: 0, credits: null, cost_cents: null, product: null },
  ],
}
const renderDetail = () => renderWithProviders(<Routes><Route path="/purchases/inbound/:id" element={<InboundDetailPage />} /></Routes>, { user: buyer, route: '/purchases/inbound/n1' })

describe('notas de entrada', () => {
  beforeEach(() => {
    vi.mocked(listInbound).mockResolvedValue({ rows: [], pagination: undefined })
    vi.mocked(getInbound).mockReset().mockResolvedValue(doc)
    vi.mocked(updateInbound).mockReset()
    vi.mocked(receiveInbound).mockReset()
  })

  it('envia vários XML e mostra o resultado de cada um', async () => {
    vi.mocked(uploadInbound).mockResolvedValue({ imported: 1, results: [
      { file: 'a.xml', status: 'imported', id: 'n1', number: 1234, supplier: 'Moinho Central Ltda' },
      { file: 'b.xml', status: 'error', message: 'A nota 99 (chave …) já foi importada.' },
    ] })
    const user = userEvent.setup()
    renderWithProviders(<InboundListPage />, { user: buyer })

    const files = [new File(['<a/>'], 'a.xml'), new File(['<b/>'], 'b.xml')]
    await user.upload(await screen.findByLabelText('Arquivos XML ou ZIP'), files)

    await waitFor(() => expect(vi.mocked(uploadInbound).mock.calls[0]?.[0]).toEqual(files))
    const result = await screen.findByRole('list', { name: 'Resultado da importação' })
    expect(within(result).getByRole('link', { name: 'NF-e 1234 — Moinho Central Ltda' })).toHaveAttribute('href', '/purchases/inbound/n1')
    expect(within(result).getByText('A nota 99 (chave …) já foi importada.')).toBeInTheDocument()
  })

  it('vincula o item com fator de conversão e só libera a entrada depois de salvar', async () => {
    vi.mocked(listProducts).mockResolvedValue({ rows: [{ id: 'p2', code: 'BOLO', name: 'Bolo', unit_code: 'UN', type: 'product', price_cents: 3000, active: true } as Product] })
    vi.mocked(updateInbound).mockResolvedValue({ ...doc, items: [doc.items[0]!, { ...doc.items[1]!, product: { id: 'p2', code: 'BOLO', name: 'Bolo', unit: 'UN', sped_item_type: '00' }, conversion_factor: '6.000000', credits, cost_cents: 26000 }] })
    const user = userEvent.setup()
    renderDetail()

    expect(await screen.findByTestId('cost-1')).toHaveTextContent(/R\$\s88,93/)
    expect(screen.getByRole('button', { name: 'Dar entrada' })).toBeDisabled() // item 2 sem produto
    await user.type(screen.getByLabelText('Produto do item 2'), 'bolo')
    await user.click(within(await screen.findByRole('option', { name: /Bolo/ })).getByRole('button'))
    const factor = screen.getByLabelText('Fator de conversão do item 2')
    await user.clear(factor)
    await user.type(factor, '6')
    expect(screen.getByRole('button', { name: 'Dar entrada' })).toBeDisabled() // alterações não salvas
    await user.click(screen.getByRole('button', { name: 'Salvar e conferir' }))

    await waitFor(() => expect(updateInbound).toHaveBeenCalledWith('n1', { purchase_order_id: null, items: [
      { item_id: 'i1', product_id: 'p1', conversion_factor: '1' }, { item_id: 'i2', product_id: 'p2', conversion_factor: '6' },
    ] }))
    expect(await screen.findByTestId('cost-2')).toHaveTextContent(/R\$\s260,00/)
    expect(screen.getByRole('button', { name: 'Dar entrada' })).toBeEnabled()
  })

  it('divergências com o pedido aparecem e a entrada pede confirmação', async () => {
    const mapped = { ...doc, purchase_order_id: 'po1', divergences: ['Pão francês: pedido 8.000, nota 10.000.'], items: [doc.items[0]!] }
    vi.mocked(getInbound).mockResolvedValue(mapped)
    vi.mocked(receiveInbound).mockResolvedValue({ ...mapped, status: 'received', status_label: 'Recebida' })
    const user = userEvent.setup()
    renderDetail()

    expect(await screen.findByRole('alert')).toHaveTextContent('Pão francês: pedido 8.000, nota 10.000.')
    await user.click(screen.getByRole('button', { name: 'Dar entrada' }))
    const dialog = screen.getByRole('dialog', { name: 'Dar entrada' })
    expect(dialog).toHaveTextContent('A nota tem 1 divergência(s) com o pedido.')
    await user.click(within(dialog).getByRole('button', { name: 'Dar entrada' }))

    await waitFor(() => expect(receiveInbound).toHaveBeenCalledWith('n1', true))
    expect(await screen.findByText('Recebida')).toBeInTheDocument()
  })
})
