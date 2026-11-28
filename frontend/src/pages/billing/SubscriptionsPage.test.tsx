import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { cancelSubscription, createSubscription, listPlans, listSubscriptions } from '../../features/billing/api'
import { listTenants } from '../../features/tenancy/api'
import { RESELLER_ID, resellerUser, TENANT_ID } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { essencial, subscription } from './billing.fixtures'
import SubscriptionsPage from './SubscriptionsPage'

vi.mock('../../features/billing/api', async (original) => ({
  ...(await original<typeof import('../../features/billing/api')>()),
  listSubscriptions: vi.fn(), listPlans: vi.fn(), createSubscription: vi.fn(), changeSubscription: vi.fn(), cancelSubscription: vi.fn(),
}))
vi.mock('../../features/tenancy/api', () => ({ listTenants: vi.fn(), listResellers: vi.fn() }))

describe('tela de assinaturas', () => {
  beforeEach(() => {
    vi.mocked(listSubscriptions).mockReset().mockResolvedValue({ rows: [subscription] })
    vi.mocked(listPlans).mockReset().mockResolvedValue([essencial])
    vi.mocked(listTenants).mockReset().mockResolvedValue({
      rows: [{ id: TENANT_ID, reseller_id: RESELLER_ID, legal_name: 'Padaria Sol LTDA', trade_name: 'Padaria Sol', tax_id: null, status: 'active', timezone: 'America/Sao_Paulo', max_users: null, max_branches: null, created_at: null }],
    })
    vi.mocked(createSubscription).mockReset().mockResolvedValue(subscription)
    vi.mocked(cancelSubscription).mockReset().mockResolvedValue(subscription)
  })

  it('mostra cliente, plano, valor e situação', async () => {
    renderWithProviders(<SubscriptionsPage />, { user: resellerUser(['billing.manage']) })

    const table = await screen.findByRole('table', { name: 'Assinaturas' })
    expect(within(table).getByText('Padaria Sol')).toBeInTheDocument()
    expect(within(table).getByText('Essencial · Mensal')).toBeInTheDocument()
    expect(within(table).getByText('Em atraso')).toBeInTheDocument()
  })

  it('assina um plano para a empresa no ciclo escolhido', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SubscriptionsPage />, { user: resellerUser(['billing.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova assinatura' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova assinatura' })
    await waitFor(() => expect(within(dialog).getByRole('option', { name: 'Padaria Sol' })).toBeInTheDocument())
    await user.selectOptions(within(dialog).getByLabelText('Empresa'), TENANT_ID)
    await user.selectOptions(await within(dialog).findByLabelText('Plano'), 'p1')
    await user.selectOptions(within(dialog).getByLabelText('Ciclo de cobrança'), 'yearly')
    await user.click(within(dialog).getByRole('button', { name: 'Assinar' }))

    await waitFor(() => expect(createSubscription).toHaveBeenCalledWith({ customer_id: TENANT_ID, plan_id: 'p1', cycle: 'yearly' }))
  })

  it('cancela só após confirmar', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SubscriptionsPage />, { user: resellerUser(['billing.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Cancelar assinatura de Padaria Sol' }))
    expect(cancelSubscription).not.toHaveBeenCalled()
    await user.click(within(screen.getByRole('dialog', { name: 'Cancelar assinatura' })).getByRole('button', { name: 'Cancelar assinatura' }))

    await waitFor(() => expect(cancelSubscription).toHaveBeenCalledWith('s1'))
  })
})
