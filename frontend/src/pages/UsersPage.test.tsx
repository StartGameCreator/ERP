import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listTenants } from '../features/tenancy/api'
import { inviteUser, listRoles, listUsers, resendInvitation, updateUser } from '../features/users/api'
import type { ManagedUser, Role } from '../features/users/api'
import { ApiError } from '../lib/api'
import { fakeUser, RESELLER_ID, resellerUser, TENANT_ID, tenantUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import UsersPage from './UsersPage'

vi.mock('../features/users/api', () => ({ listUsers: vi.fn(), listRoles: vi.fn(), inviteUser: vi.fn(), updateUser: vi.fn(), resendInvitation: vi.fn() }))
vi.mock('../features/tenancy/api', () => ({ listTenants: vi.fn() }))

const role = (id: string, name: string, scope: Role['scope']): Role => ({ id, name, scope, description: null, is_system: true, permissions: [], users_count: 0 })
const bruno: ManagedUser = { id: 'u2', name: 'Bruno Lima', email: 'bruno@example.com', status: 'invited', tenant_id: TENANT_ID, reseller_id: RESELLER_ID, mfa_enabled: false, last_login_at: null, roles: [{ id: 'r-emp', name: 'Funcionário' }] }

describe('tela de usuários', () => {
  beforeEach(() => {
    vi.mocked(listUsers).mockReset().mockResolvedValue({ rows: [bruno] })
    vi.mocked(listRoles).mockReset().mockResolvedValue([role('r-emp', 'Funcionário', 'tenant'), role('r-ger', 'Gerente', 'tenant'), role('r-rev', 'Administrador do revendedor', 'reseller')])
    vi.mocked(listTenants).mockReset().mockResolvedValue({ rows: [] })
    vi.mocked(inviteUser).mockReset().mockResolvedValue(bruno)
    vi.mocked(updateUser).mockReset().mockResolvedValue(bruno)
    vi.mocked(resendInvitation).mockReset().mockResolvedValue(undefined)
  })

  it('lista o convite pendente com papéis', async () => {
    renderWithProviders(<UsersPage />, { user: tenantUser(['users.view']) })

    const table = await screen.findByRole('table', { name: 'Usuários' })
    expect(within(table).getByText('Bruno Lima')).toBeInTheDocument()
    expect(within(table).getByText('Convite pendente')).toBeInTheDocument()
    expect(within(table).getByText('Funcionário')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Convidar usuário' })).not.toBeInTheDocument()
  })

  it('empresa convida usuário só com papéis de empresa', async () => {
    const user = userEvent.setup()
    renderWithProviders(<UsersPage />, { user: tenantUser(['users.view', 'users.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Convidar usuário' }))
    const dialog = screen.getByRole('dialog', { name: 'Convidar usuário' })
    expect(within(dialog).queryByLabelText('Administrador do revendedor')).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText('Empresa')).not.toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('Nome'), 'Carla')
    await user.type(within(dialog).getByLabelText('E-mail'), 'carla@example.com')
    await user.click(await within(dialog).findByLabelText('Gerente'))
    await user.click(within(dialog).getByRole('button', { name: 'Enviar convite' }))

    await waitFor(() => expect(inviteUser).toHaveBeenCalledWith({ name: 'Carla', email: 'carla@example.com', role_ids: ['r-ger'] }))
  })

  it('revendedor sem empresa escolhida convida usuário do revendedor com papéis de revendedor', async () => {
    const user = userEvent.setup()
    renderWithProviders(<UsersPage />, { user: resellerUser(['users.view', 'users.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Convidar usuário' }))
    const dialog = screen.getByRole('dialog', { name: 'Convidar usuário' })

    expect(await within(dialog).findByLabelText('Administrador do revendedor')).toBeInTheDocument()
    expect(within(dialog).queryByLabelText('Gerente')).not.toBeInTheDocument()
  })

  it('mostra o motivo quando o papel não pode ser concedido', async () => {
    vi.mocked(inviteUser).mockRejectedValue(new ApiError('Dados inválidos.', 'VALIDATION_ERROR', 422, { role_ids: ['Você não pode conceder permissões que não possui: tenants.manage.'] }))
    const user = userEvent.setup()
    renderWithProviders(<UsersPage />, { user: tenantUser(['users.view', 'users.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Convidar usuário' }))
    const dialog = screen.getByRole('dialog', { name: 'Convidar usuário' })
    await user.type(within(dialog).getByLabelText('Nome'), 'Carla')
    await user.type(within(dialog).getByLabelText('E-mail'), 'carla@example.com')
    await user.click(within(dialog).getByRole('button', { name: 'Enviar convite' }))

    expect(await within(dialog).findByText('Você não pode conceder permissões que não possui: tenants.manage.')).toBeInTheDocument()
  })

  it('reenvia o convite pendente', async () => {
    const user = userEvent.setup()
    renderWithProviders(<UsersPage />, { user: tenantUser(['users.view', 'users.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Editar Bruno Lima' }))
    await user.click(within(screen.getByRole('dialog', { name: 'Editar usuário' })).getByRole('button', { name: 'Reenviar convite' }))

    await waitFor(() => expect(resendInvitation).toHaveBeenCalledWith('u2'))
  })

  it('não oferece alterar a própria situação nem os próprios papéis', async () => {
    const me = tenantUser(['users.view', 'users.manage'])
    vi.mocked(listUsers).mockResolvedValue({ rows: [{ ...bruno, id: me.id, name: fakeUser.name, status: 'active' }] })
    const user = userEvent.setup()
    renderWithProviders(<UsersPage />, { user: me })

    await user.click(await screen.findByRole('button', { name: `Editar ${fakeUser.name}` }))
    const dialog = screen.getByRole('dialog', { name: 'Editar usuário' })

    expect(within(dialog).queryByLabelText('Situação')).not.toBeInTheDocument()
    expect(within(dialog).queryByText('Papéis')).not.toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))
    await waitFor(() => expect(updateUser).toHaveBeenCalledWith(me.id, { name: fakeUser.name }))
  })
})
