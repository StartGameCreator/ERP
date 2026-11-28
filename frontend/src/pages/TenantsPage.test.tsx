import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { bulkTenantStatus, createTenant, listResellers, listTenants, updateTenant } from '../features/tenancy/api'
import type { Tenant } from '../features/tenancy/types'
import { ApiError } from '../lib/api'
import { useToastStore } from '../stores/toastStore'
import { RESELLER_ID, resellerUser, TENANT_ID, tenantUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import TenantsPage from './TenantsPage'

vi.mock('../features/tenancy/api', () => ({ listTenants: vi.fn(), listResellers: vi.fn(), createTenant: vi.fn(), updateTenant: vi.fn(), bulkTenantStatus: vi.fn() }))

const padaria: Tenant = {
  id: TENANT_ID, reseller_id: RESELLER_ID, legal_name: 'Padaria Sol LTDA', trade_name: 'Padaria Sol', tax_id: '12345678000199',
  status: 'active', timezone: 'America/Sao_Paulo', max_users: 5, max_branches: null, created_at: null,
}

describe('tela de empresas', () => {
  beforeEach(() => {
    vi.mocked(listTenants).mockReset().mockResolvedValue({ rows: [padaria] })
    vi.mocked(listResellers).mockReset().mockResolvedValue({ rows: [] })
    vi.mocked(createTenant).mockReset()
    vi.mocked(updateTenant).mockReset().mockResolvedValue(padaria)
    useToastStore.setState({ toasts: [] })
  })

  it('lista com CNPJ formatado e limites', async () => {
    renderWithProviders(<TenantsPage />, { user: resellerUser(['tenants.view']) })

    expect(await screen.findByText('Padaria Sol')).toBeInTheDocument()
    expect(screen.getByText('12.345.678/0001-99')).toBeInTheDocument()
    expect(screen.getByText('5 · Sem limite')).toBeInTheDocument()
  })

  it('revendedor suspende a empresa e altera limites', async () => {
    const user = userEvent.setup()
    renderWithProviders(<TenantsPage />, { user: resellerUser(['tenants.view', 'tenants.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Editar Padaria Sol' }))
    const dialog = screen.getByRole('dialog', { name: 'Editar empresa' })
    await user.type(within(dialog).getByLabelText('Limite de filiais'), '3')
    await user.selectOptions(within(dialog).getByLabelText('Situação'), 'suspended')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(updateTenant).mock.calls[0]?.[1]).toMatchObject({ status: 'suspended', max_branches: 3, max_users: 5 }))
  })

  it('a própria empresa edita só dados cadastrais (sem situação nem limites)', async () => {
    const user = userEvent.setup()
    renderWithProviders(<TenantsPage />, { user: tenantUser(['tenants.view', 'tenants.manage']) })

    expect(await screen.findByRole('heading', { name: 'Minha empresa' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nova empresa' })).not.toBeInTheDocument()
    await user.click(await screen.findByRole('button', { name: 'Editar Padaria Sol' }))
    const dialog = screen.getByRole('dialog', { name: 'Editar empresa' })
    expect(within(dialog).queryByLabelText('Limite de usuários')).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText('Situação')).not.toBeInTheDocument()

    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(updateTenant).mock.calls[0]?.[1]).toEqual({ legal_name: 'Padaria Sol LTDA', trade_name: 'Padaria Sol', timezone: 'America/Sao_Paulo' }))
  })

  it('avisa quando o limite de empresas do revendedor foi atingido', async () => {
    vi.mocked(createTenant).mockRejectedValue(new ApiError('Limite de empresas atingido (1). Fale com o seu revendedor para ampliar.', 'LIMIT_REACHED', 422, { resource: ['empresas'] }))
    const user = userEvent.setup()
    renderWithProviders(<TenantsPage />, { user: resellerUser(['tenants.view', 'tenants.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova empresa' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova empresa' })
    await user.type(within(dialog).getByLabelText('Razão social'), 'Excedente LTDA')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(useToastStore.getState().toasts.at(-1)?.description).toBe('Limite de empresas atingido (1). Fale com o seu revendedor para ampliar.'))
  })

  it('valida o CNPJ/CPF antes de enviar', async () => {
    const user = userEvent.setup()
    renderWithProviders(<TenantsPage />, { user: resellerUser(['tenants.view', 'tenants.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova empresa' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova empresa' })
    await user.type(within(dialog).getByLabelText('Razão social'), 'Nova LTDA')
    await user.type(within(dialog).getByLabelText('CNPJ/CPF'), '12.345.678/0001-99')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    expect(await within(dialog).findByText('Informe só os números do CPF (11) ou CNPJ (14).')).toBeInTheDocument()
    expect(createTenant).not.toHaveBeenCalled()
  })

  it('suspende empresas selecionadas após confirmar', async () => {
    vi.mocked(bulkTenantStatus).mockReset().mockResolvedValue(1)
    const user = userEvent.setup()
    renderWithProviders(<TenantsPage />, { user: resellerUser(['tenants.view', 'tenants.manage']) })

    await user.click(await screen.findByRole('checkbox', { name: 'Selecionar Padaria Sol' }))
    await user.click(screen.getByRole('button', { name: 'Suspender selecionadas' }))
    expect(bulkTenantStatus).not.toHaveBeenCalled()
    await user.click(within(screen.getByRole('dialog', { name: 'Suspender empresas' })).getByRole('button', { name: 'Suspender' }))

    await waitFor(() => expect(bulkTenantStatus).toHaveBeenCalledWith([TENANT_ID], 'suspended'))
  })

  it('a própria empresa não tem seleção em lote', async () => {
    renderWithProviders(<TenantsPage />, { user: tenantUser(['tenants.view', 'tenants.manage']) })

    await screen.findByRole('button', { name: 'Editar Padaria Sol' })
    expect(screen.queryByRole('checkbox', { name: 'Selecionar Padaria Sol' })).not.toBeInTheDocument()
  })
})
