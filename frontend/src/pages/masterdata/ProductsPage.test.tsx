import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listProducts, listSupport, runImport, saveProduct } from '../../features/masterdata/api'
import type { Product } from '../../features/masterdata/api'
import { searchNcm } from '../../features/fiscal/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import ProductsPage from './ProductsPage'

vi.mock('../../features/masterdata/api', async (original) => ({
  ...(await original<typeof import('../../features/masterdata/api')>()),
  listProducts: vi.fn(), saveProduct: vi.fn(), deleteProduct: vi.fn(), listSupport: vi.fn(), runImport: vi.fn(), downloadTemplate: vi.fn(),
}))

vi.mock('../../features/fiscal/api', () => ({ searchNcm: vi.fn() }))

const pao = { id: 'x1', type: 'product', code: 'PAO-001', name: 'Pão francês', unit_id: 'u-kg', unit_code: 'KG', category_name: 'Padaria', price_cents: 1590, active: true } as Product

describe('tela de produtos', () => {
  beforeEach(() => {
    vi.mocked(listProducts).mockReset().mockResolvedValue({ rows: [pao] })
    vi.mocked(saveProduct).mockReset().mockResolvedValue(pao)
    vi.mocked(runImport).mockReset()
    vi.mocked(listSupport).mockReset().mockImplementation(async (resource) =>
      (resource === 'units'
        ? [{ id: 'u-un', code: 'UN', name: 'Unidade', decimals: 0, active: true }, { id: 'u-kg', code: 'KG', name: 'Quilograma', decimals: 3, active: true }]
        : [{ id: 'c1', name: 'Padaria', parent_id: null, active: true }]) as never,
    )
  })

  it('lista preço em reais, unidade e categoria', async () => {
    renderWithProviders(<ProductsPage />, { user: tenantUser(['products.view']) })

    const table = await screen.findByRole('table', { name: 'Produtos e serviços' })
    expect(within(table).getByText(/R\$\s15,90/)).toBeInTheDocument()
    expect(within(table).getByText('KG')).toBeInTheDocument()
  })

  it('cadastra produto com preços em centavos e unidade padrão UN', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ProductsPage />, { user: tenantUser(['products.view', 'products.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo item' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo produto ou serviço' })
    await user.type(within(dialog).getByLabelText('Código'), 'BOLO-1')
    await user.type(within(dialog).getByLabelText('Nome'), 'Bolo de fubá')
    await user.type(within(dialog).getByLabelText('Preço de venda (R$)'), '1.234,50')
    await user.type(within(dialog).getByLabelText('Custo (R$)'), '600')
    await user.selectOptions(await within(dialog).findByLabelText('Categoria'), 'c1')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(saveProduct).mock.calls[0]?.[0]).toMatchObject({ code: 'BOLO-1', price_cents: 123450, cost_cents: 60000, unit_id: 'u-un', category_id: 'c1', origin: 0 }))
  })

  it('sugere o NCM da tabela oficial e envia os dados fiscais do item', async () => {
    vi.mocked(searchNcm).mockResolvedValue([{ code: '19059090', description: 'Outros produtos de padaria' }])
    const user = userEvent.setup()
    renderWithProviders(<ProductsPage />, { user: tenantUser(['products.view', 'products.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo item' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo produto ou serviço' })
    await user.type(within(dialog).getByLabelText('Código'), 'PAO-2')
    await user.type(within(dialog).getByLabelText('Nome'), 'Pão de queijo')
    await user.type(within(dialog).getByLabelText('Preço de venda (R$)'), '10')
    await user.type(within(dialog).getByLabelText('NCM'), '19059090')
    expect(await within(dialog).findByText('Outros produtos de padaria', { selector: 'p, span, div' })).toBeInTheDocument()
    await user.selectOptions(within(dialog).getByLabelText('Tipo do item (SPED)'), '04')
    await user.type(within(dialog).getByLabelText('cClassTrib (CBS/IBS)'), '000001')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(saveProduct).mock.calls[0]?.[0]).toMatchObject({ ncm: '19059090', sped_item_type: '04', class_trib: '000001', ex_tipi: null }))
    expect(searchNcm).toHaveBeenCalledWith('19059090')
  })

  it('serviço não mostra os dados fiscais de mercadoria', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ProductsPage />, { user: tenantUser(['products.view', 'products.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo item' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo produto ou serviço' })
    await user.selectOptions(within(dialog).getByLabelText('Tipo'), 'service')

    expect(within(dialog).queryByLabelText('NCM')).not.toBeInTheDocument()
  })

  it('importação: prévia com erros bloqueia; arquivo válido importa', async () => {
    vi.mocked(runImport)
      .mockResolvedValueOnce({ total: 2, valid: 1, imported: 0, errors: [{ line: 3, column: 'unidade', message: 'Unidade "TONEL" não cadastrada.' }] })
      .mockResolvedValueOnce({ total: 1, valid: 1, imported: 0, errors: [] })
      .mockResolvedValueOnce({ total: 1, valid: 1, imported: 1, errors: [] })
    const user = userEvent.setup()
    renderWithProviders(<ProductsPage />, { user: tenantUser(['products.view', 'products.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Importar CSV' }))
    const dialog = screen.getByRole('dialog', { name: 'Importar produtos e serviços' })
    const input = within(dialog).getByLabelText(/Escolha o arquivo/)
    await user.upload(input, new File(['x'], 'ruim.csv', { type: 'text/csv' }))

    expect(await within(dialog).findByText('Unidade "TONEL" não cadastrada.')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Importar' })).toBeDisabled()

    const good = new File(['y'], 'bom.csv', { type: 'text/csv' })
    await user.upload(input, good)
    await user.click(await within(dialog).findByRole('button', { name: 'Importar 1 registro(s)' }))

    await waitFor(() => expect(runImport).toHaveBeenLastCalledWith('products', good, true))
  })
})
