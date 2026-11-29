import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { issueDocument, issueServiceDocuments, listCsts, listDocuments, listOperations, listRules, saveRule } from '../../features/fiscal/api'
import type { FiscalDocumentRow, FiscalRule } from '../../features/fiscal/api'
import { OrderDocuments } from '../../features/fiscal/OrderDocuments'
import { listProducts, listSupport, saveProduct } from '../../features/masterdata/api'
import type { Product } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import ProductsPage from '../masterdata/ProductsPage'
import FiscalRulesPage from './FiscalRulesPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  listRules: vi.fn(), listOperations: vi.fn(), saveRule: vi.fn(), deleteRule: vi.fn(), listCsts: vi.fn(), searchNcm: vi.fn(),
  listDocuments: vi.fn(), issueDocument: vi.fn(), issueServiceDocuments: vi.fn(), openDocumentFile: vi.fn(),
}))
vi.mock('../../features/masterdata/api', async (original) => ({
  ...(await original<typeof import('../../features/masterdata/api')>()),
  listProducts: vi.fn(), saveProduct: vi.fn(), deleteProduct: vi.fn(), listSupport: vi.fn(), runImport: vi.fn(), downloadTemplate: vi.fn(),
}))

const nfse: FiscalDocumentRow = {
  id: 'n1', model: 99, series: 1, number: 1, access_key: '52087072211222333000181000000000000126110123456787', environment: 2, status: 'authorized', status_label: 'Autorizada',
  source_type: 'sales_order', source_id: 'o1', recipient_name: 'Indústria', total_cents: 100000, protocol: '1', status_code: 100, status_message: 'NFS-e gerada',
  branch: { id: 'b1', name: 'Matriz' }, issued_at: '2026-11-28T10:00:00-03:00', authorized_at: null, canceled_at: null,
}

describe('serviços, ISS e NFS-e', () => {
  beforeEach(() => {
    vi.mocked(listSupport).mockImplementation(async (resource) => (resource === 'units' ? [{ id: 'u-un', code: 'UN', name: 'Unidade', decimals: 0, active: true }] : []) as never)
    vi.mocked(listProducts).mockResolvedValue({ rows: [] })
    vi.mocked(saveProduct).mockReset().mockResolvedValue({} as Product)
    vi.mocked(listRules).mockResolvedValue([])
    vi.mocked(listOperations).mockResolvedValue({ operations: [], kinds: { sale: 'Venda' } })
    vi.mocked(listCsts).mockResolvedValue([])
    vi.mocked(saveRule).mockReset().mockResolvedValue({} as FiscalRule)
  })

  it('cadastra serviço com item da LC 116, cTribNac e retenções (uma alíquota de IRRF só)', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ProductsPage />, { user: tenantUser(['products.view', 'products.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo item' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo produto ou serviço' })
    await user.selectOptions(within(dialog).getByLabelText('Tipo'), 'service')
    expect(within(dialog).queryByLabelText('NCM')).not.toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('Código'), 'CONS')
    await user.type(within(dialog).getByLabelText('Nome'), 'Consultoria')
    await user.type(within(dialog).getByLabelText('Preço de venda (R$)'), '1.000,00')
    await user.type(within(dialog).getByLabelText('Item da lista de serviços (LC 116)'), '17.01')
    await user.type(within(dialog).getByLabelText('Código de tributação nacional'), '170101')
    await user.click(within(dialog).getByLabelText(/^PIS\/COFINS\/CSLL/))
    await user.click(within(dialog).getByLabelText(/^IRRF 1% /))
    await user.click(within(dialog).getByLabelText(/^IRRF 1,5%/)) // troca a alíquota do IRRF
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(saveProduct).mock.calls[0]?.[0]).toMatchObject({
      type: 'service', service_code: '17.01', national_tax_code: '170101', federal_retentions: ['pis_cofins_csll', 'irrf_1_5'],
    }))
  })

  it('regra de ISS por município e item, com retenção para tomador PJ', async () => {
    const user = userEvent.setup()
    renderWithProviders(<FiscalRulesPage />, { user: { ...tenantUser(['fiscal.view', 'fiscal.manage']), modules: ['fiscal'] } })

    await user.selectOptions(await screen.findByLabelText('Tributo'), 'iss')
    await user.click(screen.getByRole('button', { name: 'Nova regra' }))
    const form = screen.getByRole('dialog', { name: 'Nova regra de ISS' })
    expect(within(form).queryByLabelText('NCM (ou início do NCM)')).not.toBeInTheDocument()
    await user.type(within(form).getByLabelText('Nome da regra'), 'ISS consultoria Goiânia')
    await user.type(within(form).getByLabelText('Município de incidência (IBGE)'), '5208707')
    await user.type(within(form).getByLabelText('Item da LC 116'), '17.01')
    await user.type(within(form).getByLabelText('Alíquota do ISS (%)'), '3,00')
    await user.selectOptions(within(form).getByLabelText('Retenção pelo tomador'), 'company_customer')
    await user.click(within(form).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(saveRule).mock.calls[0]?.[0]).toMatchObject({
      tax: 'iss', municipality: '5208707', service_code: '17.01', result: { rate: '3.00', taxation: '1', withholding: 'company_customer' },
    }))
  })

  it('pedido com mercadoria e serviço oferece NF-e e NFS-e; depois da NFS-e, só a NF-e', async () => {
    vi.mocked(listDocuments).mockResolvedValueOnce({ rows: [], pagination: undefined }).mockResolvedValue({ rows: [nfse], pagination: undefined })
    vi.mocked(issueServiceDocuments).mockResolvedValue([nfse])
    const user = userEvent.setup()
    renderWithProviders(<OrderDocuments orderId="o1" canIssue hasGoods hasServices />, { user: tenantUser(['fiscal.issue']) })

    await user.click(await screen.findByRole('button', { name: 'Emitir NFS-e' }))
    await waitFor(() => expect(issueServiceDocuments).toHaveBeenCalledWith('o1'))
    expect(await screen.findByText('NFS-e DPS 1')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Emitir NFS-e' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Emitir NF-e' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'DANFSe' })).toBeInTheDocument()
    expect(issueDocument).not.toHaveBeenCalled()
  })
})
