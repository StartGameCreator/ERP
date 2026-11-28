import { screen, within } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchMyBilling } from '../../features/billing/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { essencial, overdueInvoice, subscription } from './billing.fixtures'
import MyBillingPage from './MyBillingPage'

vi.mock('../../features/billing/api', async (original) => ({ ...(await original<typeof import('../../features/billing/api')>()), fetchMyBilling: vi.fn() }))

describe('minha assinatura', () => {
  beforeEach(() => vi.mocked(fetchMyBilling).mockReset())

  it('mostra plano, limites, módulos e o alerta de atraso', async () => {
    vi.mocked(fetchMyBilling).mockResolvedValue({
      subscription: { ...subscription, plan_details: essencial },
      invoices: [overdueInvoice],
      modules: [{ code: 'estoque', name: 'Estoque, compras e vendas' }],
    })
    renderWithProviders(<MyBillingPage />, { user: tenantUser(['billing.view']) })

    expect(await screen.findByRole('alert')).toHaveTextContent(/Há 1 fatura vencida somando R\$\s99,00\. Regularize/)
    const plan = screen.getByRole('region', { name: 'Plano' })
    expect(within(plan).getByText('Essencial')).toBeInTheDocument()
    expect(within(plan).getByText('Usuários')).toBeInTheDocument()
    expect(screen.getByText('Estoque, compras e vendas')).toBeInTheDocument()
  })

  it('avisa que o acesso está suspenso', async () => {
    vi.mocked(fetchMyBilling).mockResolvedValue({ subscription: { ...subscription, status: 'suspended', plan_details: essencial }, invoices: [overdueInvoice], modules: [] })
    renderWithProviders(<MyBillingPage />, { user: tenantUser(['billing.view']) })

    expect(await screen.findByRole('alert')).toHaveTextContent('O acesso está suspenso até a regularização.')
  })

  it('sem assinatura orienta a contratar', async () => {
    vi.mocked(fetchMyBilling).mockResolvedValue({ subscription: null, invoices: [], modules: [] })
    renderWithProviders(<MyBillingPage />, { user: tenantUser(['billing.view']) })

    expect(await screen.findByText('Sem assinatura')).toBeInTheDocument()
  })
})
