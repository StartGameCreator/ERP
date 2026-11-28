import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createBranch, deleteBranch, listBranches, listTenants } from '../features/tenancy/api'
import type { Branch } from '../features/tenancy/types'
import { RESELLER_ID, resellerUser, TENANT_ID, tenantUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import BranchesPage from './BranchesPage'

vi.mock('../features/tenancy/api', () => ({ listBranches: vi.fn(), listTenants: vi.fn(), createBranch: vi.fn(), updateBranch: vi.fn(), deleteBranch: vi.fn() }))

const sede: Branch = { id: 'b1', tenant_id: TENANT_ID, name: 'Sede', code: 'F01', is_headquarters: true, address: { city: 'Campinas', state: 'SP' }, status: 'active' }

describe('tela de filiais', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockReset().mockResolvedValue({ rows: [sede] })
    vi.mocked(listTenants).mockReset().mockResolvedValue({
      rows: [{ id: TENANT_ID, reseller_id: RESELLER_ID, legal_name: 'Padaria Sol LTDA', trade_name: 'Padaria Sol', tax_id: null, status: 'active', timezone: 'America/Sao_Paulo', max_users: null, max_branches: null, created_at: null }],
    })
    vi.mocked(createBranch).mockReset().mockResolvedValue(sede)
    vi.mocked(deleteBranch).mockReset().mockResolvedValue(undefined)
  })

  it('lista a matriz com cidade/UF', async () => {
    renderWithProviders(<BranchesPage />, { user: tenantUser(['branches.view']) })

    expect(await screen.findByText('Sede')).toBeInTheDocument()
    expect(screen.getByText('Matriz')).toBeInTheDocument()
    expect(screen.getByText('Campinas / SP')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nova filial' })).not.toBeInTheDocument()
  })

  it('usuário de empresa cria filial na própria empresa (sem escolher empresa)', async () => {
    const user = userEvent.setup()
    renderWithProviders(<BranchesPage />, { user: tenantUser(['branches.view', 'branches.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova filial' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova filial' })
    expect(within(dialog).queryByLabelText('Empresa')).not.toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('Nome'), 'Centro')
    await user.type(within(dialog).getByLabelText('Código'), 'F02')
    await user.type(within(dialog).getByLabelText('UF'), 'sp')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() =>
      expect(vi.mocked(createBranch).mock.calls[0]?.[0]).toEqual({ name: 'Centro', code: 'F02', is_headquarters: false, address: { city: null, state: 'SP' } }),
    )
  })

  it('revendedor escolhe a empresa da nova filial', async () => {
    const user = userEvent.setup()
    renderWithProviders(<BranchesPage />, { user: resellerUser(['branches.view', 'branches.manage', 'tenants.view']) })

    await user.click(await screen.findByRole('button', { name: 'Nova filial' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova filial' })
    await user.selectOptions(within(dialog).getByLabelText('Empresa'), TENANT_ID)
    await user.type(within(dialog).getByLabelText('Nome'), 'Centro')
    await user.type(within(dialog).getByLabelText('Código'), 'F02')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(createBranch).mock.calls[0]?.[0]).toMatchObject({ tenant_id: TENANT_ID }))
  })

  it('exclui somente após confirmar', async () => {
    const user = userEvent.setup()
    renderWithProviders(<BranchesPage />, { user: tenantUser(['branches.view', 'branches.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Excluir Sede' }))
    expect(deleteBranch).not.toHaveBeenCalled()
    await user.click(within(screen.getByRole('dialog', { name: 'Excluir filial' })).getByRole('button', { name: 'Excluir' }))

    await waitFor(() => expect(deleteBranch).toHaveBeenCalledWith('b1'))
  })
})
