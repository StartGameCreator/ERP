import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createReseller, listResellers, updateReseller } from '../features/tenancy/api'
import type { Reseller } from '../features/tenancy/types'
import { ApiError } from '../lib/api'
import { platformUser, RESELLER_ID, resellerUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import ResellersPage from './ResellersPage'

vi.mock('../features/tenancy/api', () => ({ listResellers: vi.fn(), createReseller: vi.fn(), updateReseller: vi.fn() }))

const azul: Reseller = { id: RESELLER_ID, name: 'Loja Azul', slug: 'loja-azul', status: 'active', contact_email: null, max_tenants: 10, created_at: null }

describe('tela de revendedores', () => {
  beforeEach(() => {
    vi.mocked(listResellers).mockReset().mockResolvedValue({ rows: [azul] })
    vi.mocked(createReseller).mockReset()
    vi.mocked(updateReseller).mockReset()
  })

  it('administração da plataforma cria revendedor; limite vazio vira "sem limite"', async () => {
    vi.mocked(createReseller).mockResolvedValue(azul)
    const user = userEvent.setup()
    renderWithProviders(<ResellersPage />, { user: platformUser })

    await user.click(await screen.findByRole('button', { name: 'Novo revendedor' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo revendedor' })
    await user.type(within(dialog).getByLabelText('Nome'), 'Loja Verde')
    await user.type(within(dialog).getByLabelText('Identificador'), 'loja-verde')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(createReseller).mock.calls[0]?.[0]).toEqual({ name: 'Loja Verde', slug: 'loja-verde', contact_email: null, max_tenants: null, uf: null, city_ibge: null }))
  })

  it('mostra no campo o erro devolvido pela API', async () => {
    vi.mocked(createReseller).mockRejectedValue(new ApiError('Dados inválidos.', 'VALIDATION_ERROR', 422, { slug: ['O valor informado em identificador já está em uso.'] }))
    const user = userEvent.setup()
    renderWithProviders(<ResellersPage />, { user: platformUser })

    await user.click(await screen.findByRole('button', { name: 'Novo revendedor' }))
    const dialog = screen.getByRole('dialog', { name: 'Novo revendedor' })
    await user.type(within(dialog).getByLabelText('Nome'), 'Loja Azul')
    await user.type(within(dialog).getByLabelText('Identificador'), 'loja-azul')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    expect(await within(dialog).findByText('O valor informado em identificador já está em uso.')).toBeInTheDocument()
  })

  it('edita limite e situação do revendedor', async () => {
    vi.mocked(updateReseller).mockResolvedValue(azul)
    const user = userEvent.setup()
    renderWithProviders(<ResellersPage />, { user: platformUser })

    await user.click(await screen.findByRole('button', { name: 'Editar Loja Azul' }))
    const dialog = screen.getByRole('dialog', { name: 'Editar revendedor' })
    await user.clear(within(dialog).getByLabelText('Limite de empresas'))
    await user.type(within(dialog).getByLabelText('Limite de empresas'), '25')
    await user.selectOptions(within(dialog).getByLabelText('Situação'), 'suspended')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(updateReseller).mock.calls[0]).toEqual([RESELLER_ID, expect.objectContaining({ max_tenants: 25, status: 'suspended' })]))
  })

  it('revendedor vê o próprio cadastro sem criar nem editar', async () => {
    renderWithProviders(<ResellersPage />, { user: resellerUser(['resellers.view', 'brand.manage']) })

    expect(await screen.findByText('Loja Azul')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Novo revendedor' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Editar Loja Azul' })).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Marca e domínios' })).toHaveAttribute('href', `/resellers/${RESELLER_ID}/brand`)
  })
})
