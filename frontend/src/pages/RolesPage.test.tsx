import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createRole, listPermissions, listRoles } from '../features/users/api'
import type { Role } from '../features/users/api'
import { tenantUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import RolesPage from './RolesPage'

vi.mock('../features/users/api', () => ({ listRoles: vi.fn(), listPermissions: vi.fn(), createRole: vi.fn(), updateRole: vi.fn(), deleteRole: vi.fn() }))

const system: Role = { id: 'r1', name: 'Gerente', description: null, scope: 'tenant', is_system: true, permissions: ['branches.view'], users_count: 2 }
const custom: Role = { id: 'r2', name: 'Caixa', description: 'Frente de loja', scope: 'tenant', is_system: false, permissions: [], users_count: 0 }

describe('tela de papéis', () => {
  beforeEach(() => {
    vi.mocked(listRoles).mockReset().mockResolvedValue([system, custom])
    vi.mocked(listPermissions).mockReset().mockResolvedValue([
      { code: 'branches.view', module: 'branches', description: 'Ver filiais' },
      { code: 'branches.manage', module: 'branches', description: 'Gerenciar filiais' },
    ])
    vi.mocked(createRole).mockReset().mockResolvedValue(custom)
  })

  it('papel de sistema é somente leitura; o próprio pode ser editado', async () => {
    renderWithProviders(<RolesPage />, { user: tenantUser(['roles.manage']) })

    const table = await screen.findByRole('table', { name: 'Papéis' })
    expect(within(table).getByText('Somente leitura')).toBeInTheDocument()
    expect(within(table).queryByRole('button', { name: 'Editar Gerente' })).not.toBeInTheDocument()
    expect(within(table).getByRole('button', { name: 'Editar Caixa' })).toBeInTheDocument()
  })

  it('cria papel com as permissões marcadas', async () => {
    const user = userEvent.setup()
    renderWithProviders(<RolesPage />, { user: tenantUser(['roles.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Novo papel' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo papel' })
    await user.type(within(dialog).getByLabelText('Nome do papel'), 'Estoquista')
    await user.click(await within(dialog).findByLabelText('Ver filiais'))
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(createRole).toHaveBeenCalledWith({ name: 'Estoquista', description: null, permissions: ['branches.view'] }))
  })
})
