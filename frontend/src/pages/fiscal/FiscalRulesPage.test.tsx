import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listCsts, listOperations, listRules, saveRule } from '../../features/fiscal/api'
import type { FiscalRule } from '../../features/fiscal/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import FiscalRulesPage from './FiscalRulesPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  listRules: vi.fn(), listOperations: vi.fn(), saveRule: vi.fn(), deleteRule: vi.fn(), listCsts: vi.fn(),
}))

const platformRule: FiscalRule = {
  id: 'r1', tax: 'icms', name: 'Venda tributada (GO)', operation_kind: 'sale', operation_id: null, issuer_regime: null, uf_origin: 'GO', uf_destination: null,
  scope: null, recipient_type: null, final_consumer: null, ncm_prefix: null, cest: null, product_origin: null, item_nature: null, product_id: null,
  result: { cst: '00', csosn: '102', rate: 'auto' }, legal_act: 'LC 87/1996', validated: false, active: true, notes: null,
  valid_from: '2024-01-01', valid_until: null, source: 'platform', operation_name: null, specificity: 272,
}
const manager = { ...tenantUser(['fiscal.view', 'fiscal.manage']), modules: ['fiscal'] }

describe('regras fiscais', () => {
  beforeEach(() => {
    vi.mocked(listRules).mockReset().mockResolvedValue([platformRule])
    vi.mocked(listOperations).mockResolvedValue({ operations: [], kinds: { sale: 'Venda', transfer: 'Transferência entre filiais' } })
    vi.mocked(listCsts).mockImplementation(async (tax) => (tax === 'icms' ? [{ code: '00', description: 'Tributada integralmente' }, { code: '20', description: 'Com redução de base de cálculo' }] : [{ code: '102', description: 'Sem permissão de crédito' }]))
    vi.mocked(saveRule).mockReset().mockResolvedValue(platformRule)
  })

  it('regra da plataforma: empresa só vê e pode criar uma exceção a partir dela', async () => {
    const user = userEvent.setup()
    renderWithProviders(<FiscalRulesPage />, { user: manager })

    const row = (await screen.findByText('Venda tributada (GO)')).closest('tr')!
    expect(within(row).getByText('operação sale · de GO')).toBeInTheDocument()
    expect(within(row).getByText('A conferir')).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: /Excluir/ })).not.toBeInTheDocument()
    await user.click(within(row).getByRole('button', { name: 'Abrir Venda tributada (GO)' }))
    const view = screen.getByRole('dialog', { name: 'Regra da plataforma — ICMS' })
    expect(within(view).getByLabelText('Nome da regra')).toBeDisabled()
    await user.click(within(view).getByRole('button', { name: 'Criar exceção da empresa' }))

    const form = await screen.findByRole('dialog', { name: 'Nova regra de ICMS' })
    await user.type(within(form).getByLabelText('NCM (ou início do NCM)'), '1905')
    await user.selectOptions(await within(form).findByLabelText('CST (regime normal)'), '20')
    await user.type(within(form).getByLabelText('Redução da base (%)'), '30,5')
    await user.click(within(form).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(saveRule).toHaveBeenCalledWith(expect.objectContaining({
      tax: 'icms', name: 'Venda tributada (GO) (empresa)', operation_kind: 'sale', uf_origin: 'GO', ncm_prefix: '1905', final_consumer: null, validated: false,
      result: { cst: '20', csosn: '102', rate: 'auto', base_reduction_pct: '30.5' },
    }), undefined))
  })

  it('mostra no campo o erro de validação do resultado', async () => {
    vi.mocked(saveRule).mockRejectedValue(new (await import('../../lib/api')).ApiError('Dados inválidos.', 'VALIDATION_ERROR', 422, { 'result.rate': ['Alíquota: informe um percentual entre 0 e 100 ou "auto" (tabela oficial).'] }))
    const user = userEvent.setup()
    renderWithProviders(<FiscalRulesPage />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Nova regra' }))
    const form = screen.getByRole('dialog', { name: 'Nova regra de ICMS' })
    await user.type(within(form).getByLabelText('Nome da regra'), 'Teste')
    await user.click(within(form).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(within(form).getByLabelText(/^Alíquota \(%\)/)).toHaveAccessibleDescription('Alíquota: informe um percentual entre 0 e 100 ou "auto" (tabela oficial).'))
  })

  it('sem permissão de gestão não há botão de nova regra', async () => {
    renderWithProviders(<FiscalRulesPage />, { user: { ...tenantUser(['fiscal.view']), modules: ['fiscal'] } })

    expect(await screen.findByText('Venda tributada (GO)')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nova regra' })).not.toBeInTheDocument()
  })
})
