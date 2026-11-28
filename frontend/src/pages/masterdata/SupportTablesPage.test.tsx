import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listSupport, saveSupport } from '../../features/masterdata/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import SupportTablesPage from './SupportTablesPage'

vi.mock('../../features/masterdata/api', async (original) => ({
  ...(await original<typeof import('../../features/masterdata/api')>()),
  listSupport: vi.fn(), saveSupport: vi.fn(), deleteSupport: vi.fn(),
}))

describe('tabelas de apoio', () => {
  beforeEach(() => {
    vi.mocked(saveSupport).mockReset().mockResolvedValue({} as never)
    vi.mocked(listSupport).mockReset().mockImplementation(async (resource) =>
      ({
        units: [{ id: 'u1', code: 'UN', name: 'Unidade', decimals: 0, active: true }],
        categories: [{ id: 'c1', name: 'Padaria', parent_id: null, active: true }, { id: 'c2', name: 'Pães', parent_id: 'c1', active: true }],
        'payment-methods': [{ id: 'm1', name: 'Pix', type: 'pix', active: true }],
        'payment-terms': [{ id: 't1', name: '30/60', installments: [30, 60], active: false }],
        'finance/categories': [],
      })[resource] as never,
    )
  })

  it('mostra subcategoria com o caminho e condição inativa', async () => {
    renderWithProviders(<SupportTablesPage />, { user: tenantUser(['products.view']) })

    expect(await screen.findByText('Padaria › Pães')).toBeInTheDocument()
    expect(screen.getByText('Inativo')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Adicionar em Unidades de medida' })).not.toBeInTheDocument()
  })

  it('condição de pagamento: "28/56" vira [28, 56]', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SupportTablesPage />, { user: tenantUser(['products.view', 'settings.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Adicionar em Condições de pagamento' }))
    const dialog = screen.getByRole('dialog', { name: 'Adicionar — Condições de pagamento' })
    await user.type(within(dialog).getByLabelText('Nome'), '28/56')
    await user.type(within(dialog).getByLabelText('Parcelas (dias)'), '28/56')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(saveSupport).toHaveBeenCalledWith('payment-terms', { name: '28/56', installments: [28, 56], active: true }, undefined))
  })

  it('unidade: sigla em maiúsculas e casas decimais numéricas', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SupportTablesPage />, { user: tenantUser(['products.view', 'products.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Adicionar em Unidades de medida' }))
    const dialog = screen.getByRole('dialog', { name: 'Adicionar — Unidades de medida' })
    await user.type(within(dialog).getByLabelText('Sigla (maiúsculas)'), 'fd')
    await user.type(within(dialog).getByLabelText('Nome'), 'Fardo')
    await user.type(within(dialog).getByLabelText('Casas decimais (0 a 4)'), '0')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(saveSupport).toHaveBeenCalledWith('units', { code: 'FD', name: 'Fardo', decimals: 0, active: true }, undefined))
  })
})
