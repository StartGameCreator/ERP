import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listOperations, simulate } from '../../features/fiscal/api'
import type { Determination, FiscalOperation, RuleInfo } from '../../features/fiscal/api'
import { listPeople, listProducts } from '../../features/masterdata/api'
import type { Person, Product } from '../../features/masterdata/api'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import FiscalSimulatorPage from './FiscalSimulatorPage'

vi.mock('../../features/fiscal/api', async (original) => ({ ...(await original<typeof import('../../features/fiscal/api')>()), listOperations: vi.fn(), simulate: vi.fn() }))
vi.mock('../../features/masterdata/api', async (original) => ({ ...(await original<typeof import('../../features/masterdata/api')>()), listPeople: vi.fn(), listProducts: vi.fn() }))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const op = (id: string, kind: string, name: string) => ({ id, kind, name, kind_label: name, direction: 'out', purpose: 1, is_revenue: true, cfops: {}, active: true, source: 'platform' }) as FiscalOperation
const branch = (id: string, name: string, uf: string) => ({ id, tenant_id: TENANT_ID, name, code: id, is_headquarters: false, address: null, status: 'active', uf }) as Branch
const rule: RuleInfo = { id: 'r1', name: 'Venda tributada (GO)', source: 'platform', legal_act: 'LC 87/1996', validated: false, valid_from: '2024-01-01', score: 272, candidates: 1, matched: ['operation_kind', 'uf_origin'] }
const result: Determination = {
  context: { date: '2026-11-28', operation: { name: 'Venda de mercadoria' }, regime: 'real', crt: 3, uf_origin: 'GO', uf_destination: 'DF', scope: 'interstate', recipient_type: 'non_contributor', final_consumer: true, ncm: '19059090', item_nature: 'resale' },
  icms: { code_type: 'cst', code: '00', description: 'Tributada integralmente', taxed: true, rate: '12.0000', rate_source: 'Res. Senado 22/1989', rule },
  icms_st: null,
  difal: { payer: 'sender', interstate_rate: '12.0000', destination_rate: '20.0000', legal_act: 'EC 87/2015' },
  cfop: { code: '6108', description: 'Venda a não contribuinte', reason: 'Natureza da operação', rule: null },
  ipi: null,
  pis_cofins: { cst: '01', pis_rate: '1.65', cofins_rate: '7.60', rule: { ...rule, name: 'Real: venda' } },
  ibs_cbs: null,
  errors: [],
  warnings: ['Alíquota interna de DF (20%) ainda não foi conferida pelo contador.'],
}

describe('simulador fiscal', () => {
  beforeEach(() => {
    vi.mocked(listOperations).mockResolvedValue({ operations: [op('o1', 'sale', 'Venda de mercadoria'), op('o2', 'transfer', 'Transferência entre filiais')], kinds: {} })
    vi.mocked(listBranches).mockResolvedValue({ rows: [branch('b1', 'Matriz', 'GO'), branch('b2', 'Brasília', 'DF')] })
    vi.mocked(listProducts).mockResolvedValue({ rows: [{ id: 'p1', code: 'PAO', name: 'Pão', ncm: '19059090' } as Product] })
    vi.mocked(listPeople).mockResolvedValue({ rows: [{ id: 'c1', name: 'Consumidora', state: 'DF' } as Person] })
    vi.mocked(simulate).mockReset().mockResolvedValue(result)
  })

  it('simula a venda e mostra a tributação com a regra e os avisos', async () => {
    const user = userEvent.setup()
    renderWithProviders(<FiscalSimulatorPage />, { user: { ...tenantUser(['fiscal.view']), modules: ['fiscal'] } })

    await user.selectOptions(await screen.findByLabelText('Natureza da operação'), await screen.findByRole('option', { name: 'Venda de mercadoria' }))
    await user.selectOptions(screen.getByLabelText('Filial emitente'), await screen.findByRole('option', { name: 'Matriz (GO)' }))
    await user.selectOptions(screen.getByLabelText('Produto'), await screen.findByRole('option', { name: /PAO – Pão/ }))
    await user.selectOptions(screen.getByLabelText('Destinatário'), await screen.findByRole('option', { name: 'Consumidora (DF)' }))
    await user.click(screen.getByRole('button', { name: 'Simular' }))

    await waitFor(() => expect(simulate).toHaveBeenCalledWith(expect.objectContaining({ operation_id: 'o1', branch_id: 'b1', product_id: 'p1', person_id: 'c1' })))
    expect(await screen.findByRole('region', { name: 'CFOP' })).toHaveTextContent('6108')
    expect(screen.getByRole('region', { name: 'ICMS' })).toHaveTextContent(/CST 00.*Alíquota 12%/)
    expect(screen.getByRole('region', { name: 'ICMS' })).toHaveTextContent('condições: tipo de operação, UF de origem')
    expect(screen.getByRole('region', { name: 'DIFAL' })).toHaveTextContent('recolhe o remetente')
    expect(screen.getByRole('status')).toHaveTextContent('Alíquota interna de DF (20%) ainda não foi conferida pelo contador.')
  })

  it('transferência pede a filial de destino em vez do destinatário', async () => {
    const user = userEvent.setup()
    renderWithProviders(<FiscalSimulatorPage />, { user: { ...tenantUser(['fiscal.view']), modules: ['fiscal'] } })

    await user.selectOptions(await screen.findByLabelText('Filial emitente'), await screen.findByRole('option', { name: 'Matriz (GO)' }))
    await user.selectOptions(screen.getByLabelText('Natureza da operação'), await screen.findByRole('option', { name: 'Transferência entre filiais' }))

    expect(screen.queryByLabelText('Destinatário')).not.toBeInTheDocument()
    const destination = screen.getByLabelText('Filial de destino')
    expect(within(destination).getByRole('option', { name: 'Brasília (DF)' })).toBeInTheDocument()
    expect(within(destination).queryByRole('option', { name: 'Matriz (GO)' })).not.toBeInTheDocument()
  })

  it('com quantidade e preço mostra os valores calculados', async () => {
    vi.mocked(simulate).mockResolvedValue({ ...result, calculation: { gross_cents: 3180, rows: [{ tax: 'icms', code: '00', base_cents: 3180, rate: '12.0000', amount_cents: 382 }], added_cents: 0, memory: ['ICMS: base R$ 31,80 × 12% = R$ 3,82'], errors: [] } })
    const user = userEvent.setup()
    renderWithProviders(<FiscalSimulatorPage />, { user: { ...tenantUser(['fiscal.view']), modules: ['fiscal'] } })

    await user.selectOptions(await screen.findByLabelText('Natureza da operação'), await screen.findByRole('option', { name: 'Venda de mercadoria' }))
    await user.selectOptions(screen.getByLabelText('Filial emitente'), await screen.findByRole('option', { name: 'Matriz (GO)' }))
    await user.selectOptions(screen.getByLabelText('Produto'), await screen.findByRole('option', { name: /PAO – Pão/ }))
    await user.selectOptions(screen.getByLabelText('Destinatário'), await screen.findByRole('option', { name: 'Consumidora (DF)' }))
    await user.type(screen.getByLabelText('Quantidade (opcional)'), '2')
    await user.type(screen.getByLabelText('Preço unitário em R$ (opcional)'), '15,90')
    await user.click(screen.getByRole('button', { name: 'Simular' }))

    await waitFor(() => expect(simulate).toHaveBeenCalledWith(expect.objectContaining({ quantity: '2', unit_price_cents: 1590 })))
    expect(await screen.findByRole('table', { name: 'Valores calculados' })).toHaveTextContent(/ICMS.*00.*R\$\s31,80.*12%.*R\$\s3,82/)
  })
})
