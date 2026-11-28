import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPlan, listModules, listPlans } from '../../features/billing/api'
import { platformUser, resellerUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { essencial } from './billing.fixtures'
import PlansPage from './PlansPage'

vi.mock('../../features/billing/api', async (original) => ({
  ...(await original<typeof import('../../features/billing/api')>()),
  listPlans: vi.fn(), listModules: vi.fn(), createPlan: vi.fn(), updatePlan: vi.fn(),
}))

describe('tela de planos', () => {
  beforeEach(() => {
    vi.mocked(listPlans).mockReset().mockResolvedValue([essencial])
    vi.mocked(listModules).mockReset().mockResolvedValue([{ code: 'estoque', name: 'Estoque, compras e vendas' }])
    vi.mocked(createPlan).mockReset().mockResolvedValue(essencial)
  })

  it('lista preços por ciclo, teste grátis e limites', async () => {
    renderWithProviders(<PlansPage />, { user: resellerUser(['billing.manage']) })

    const table = await screen.findByRole('table', { name: 'Planos' })
    expect(within(table).getByText('7 dias grátis')).toBeInTheDocument()
    expect(within(table).getByText(/Mensal: R\$\s99,00 · Anual: R\$\s990,00/)).toBeInTheDocument()
    expect(within(table).getByText(/usuários: 5 · filiais: Sem limite/)).toBeInTheDocument()
  })

  it('revendedor cria plano: preços em centavos, limites da empresa e módulos', async () => {
    const user = userEvent.setup()
    renderWithProviders(<PlansPage />, { user: resellerUser(['billing.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo plano' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo plano' })
    await user.type(within(dialog).getByLabelText('Nome do plano'), 'Pro')
    await user.type(within(dialog).getByLabelText('Mensal (R$)'), '149,90')
    await user.type(within(dialog).getByLabelText('Limite de filiais'), '3')
    await user.click(await within(dialog).findByLabelText('Estoque, compras e vendas'))
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() =>
      expect(vi.mocked(createPlan).mock.calls[0]?.[0]).toEqual({
        name: 'Pro', description: null, status: 'active', trial_days: 0,
        prices: { monthly: 14990, quarterly: null, yearly: null },
        limits: { max_users: null, max_branches: 3 }, modules: ['estoque'],
      }),
    )
  })

  it('preço em formato inválido bloqueia o envio', async () => {
    const user = userEvent.setup()
    renderWithProviders(<PlansPage />, { user: resellerUser(['billing.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo plano' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo plano' })
    await user.type(within(dialog).getByLabelText('Nome do plano'), 'Pro')
    await user.type(within(dialog).getByLabelText('Mensal (R$)'), '14,999')

    expect(within(dialog).getByText('Use o formato 99,90.')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: 'Salvar' })).toBeDisabled()
  })

  it('na plataforma o limite do plano é de empresas (o cliente é o revendedor)', async () => {
    const user = userEvent.setup()
    renderWithProviders(<PlansPage />, { user: platformUser })

    await user.click(await screen.findByRole('button', { name: 'Novo plano' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo plano' })

    expect(within(dialog).getByLabelText('Limite de empresas')).toBeInTheDocument()
    expect(within(dialog).queryByLabelText('Limite de usuários')).not.toBeInTheDocument()
  })
})
