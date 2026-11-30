import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { anonymizePerson, listPeople, lookupCep, lookupCnpj, savePerson } from '../../features/masterdata/api'
import type { Person } from '../../features/masterdata/api'
import { ApiError } from '../../lib/api'
import { useToastStore } from '../../stores/toastStore'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import PeoplePage from './PeoplePage'

vi.mock('../../features/masterdata/api', async (original) => ({
  ...(await original<typeof import('../../features/masterdata/api')>()),
  listPeople: vi.fn(), savePerson: vi.fn(), deletePerson: vi.fn(), lookupCnpj: vi.fn(), lookupCep: vi.fn(), anonymizePerson: vi.fn(), downloadPrivacyReport: vi.fn(),
}))

const sol = { id: 'p1', kind: 'company', name: 'Padaria Sol LTDA', trade_name: 'Padaria Sol', document: '11222333000181', roles: ['customer', 'supplier'], city: 'São Paulo', state: 'SP', phone: '1133334444', active: true } as Person

describe('tela de pessoas', () => {
  beforeEach(() => {
    vi.mocked(listPeople).mockReset().mockResolvedValue({ rows: [sol] })
    vi.mocked(savePerson).mockReset().mockResolvedValue(sol)
    vi.mocked(lookupCnpj).mockReset()
    vi.mocked(lookupCep).mockReset()
  })

  it('lista com CNPJ formatado e papéis', async () => {
    renderWithProviders(<PeoplePage />, { user: tenantUser(['people.view']) })

    const table = await screen.findByRole('table', { name: 'Pessoas' })
    expect(within(table).getByText('11.222.333/0001-81')).toBeInTheDocument()
    expect(within(table).getByText('Cliente')).toBeInTheDocument()
    expect(within(table).getByText('Fornecedor')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Nova pessoa' })).not.toBeInTheDocument()
  })

  it('busca o CNPJ, preenche o formulário e salva', async () => {
    vi.mocked(lookupCnpj).mockResolvedValue({ kind: 'company', document: '11222333000181', name: 'PADARIA SOL LTDA', trade_name: 'PADARIA SOL', city: 'SAO PAULO', state: 'SP', zip: '01310100', situation: 'ATIVA' })
    const user = userEvent.setup()
    renderWithProviders(<PeoplePage />, { user: tenantUser(['people.view', 'people.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova pessoa' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova pessoa' })
    await user.type(within(dialog).getByLabelText('CNPJ'), '11222333000181')
    await user.click(within(dialog).getByRole('button', { name: 'Buscar CNPJ' }))

    await waitFor(() => expect(within(dialog).getByLabelText('Razão social')).toHaveValue('PADARIA SOL LTDA'))
    expect(lookupCnpj).toHaveBeenCalledWith('11222333000181')
    expect(within(dialog).getByLabelText('CEP')).toHaveValue('01310-100')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(savePerson).mock.calls[0]?.[0]).toMatchObject({ kind: 'company', name: 'PADARIA SOL LTDA', document: '11.222.333/0001-81', state: 'SP', roles: ['customer'] }))
  })

  it('envia o indicador da IE e os dados fiscais e avisa IE que não confere', async () => {
    vi.mocked(savePerson).mockResolvedValue({ ...sol, fiscal_warnings: ['A inscrição estadual não confere com o dígito verificador de DF. Confira o número.'] })
    const user = userEvent.setup()
    renderWithProviders(<PeoplePage />, { user: tenantUser(['people.view', 'people.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova pessoa' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova pessoa' })
    await user.type(within(dialog).getByLabelText('Razão social'), 'Mercado Brasília')
    await user.type(within(dialog).getByLabelText('Inscrição estadual'), '0730000100108')
    await user.selectOptions(within(dialog).getByLabelText('Indicador da IE'), '1')
    await user.click(within(dialog).getByLabelText('Optante pelo Simples Nacional (como fornecedor)'))
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(vi.mocked(savePerson).mock.calls[0]?.[0]).toMatchObject({ state_registration: '0730000100108', ie_indicator: 1, simples_optant: true, final_consumer: false, suframa: null }))
    await waitFor(() => expect(useToastStore.getState().toasts.at(-1)).toMatchObject({ kind: 'info', description: 'A inscrição estadual não confere com o dígito verificador de DF. Confira o número.' }))
  })

  it('busca o endereço pelo CEP', async () => {
    vi.mocked(lookupCep).mockResolvedValue({ zip: '01310100', street: 'Avenida Paulista', district: 'Bela Vista', city: 'São Paulo', state: 'SP' })
    const user = userEvent.setup()
    renderWithProviders(<PeoplePage />, { user: tenantUser(['people.view', 'people.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova pessoa' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova pessoa' })
    await user.type(within(dialog).getByLabelText('CEP'), '01310-100')
    await user.click(within(dialog).getByRole('button', { name: 'Buscar' }))

    await waitFor(() => expect(within(dialog).getByLabelText('Logradouro')).toHaveValue('Avenida Paulista'))
    expect(within(dialog).getByLabelText('UF')).toHaveValue('SP')
  })

  it('mostra no campo o erro de documento devolvido pela API', async () => {
    vi.mocked(savePerson).mockRejectedValue(new ApiError('Dados inválidos.', 'VALIDATION_ERROR', 422, { document: ['CNPJ inválido.'] }))
    const user = userEvent.setup()
    renderWithProviders(<PeoplePage />, { user: tenantUser(['people.view', 'people.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Nova pessoa' }))
    const dialog = screen.getByRole('dialog', { name: 'Nova pessoa' })
    await user.type(within(dialog).getByLabelText('CNPJ'), '11222333000182')
    await user.click(within(dialog).getByRole('button', { name: 'Salvar' }))

    expect(await within(dialog).findByText('CNPJ inválido.')).toBeInTheDocument()
  })

  it('LGPD: anonimizar pessoa física exige motivo e confirmação', async () => {
    const ana = { ...sol, id: 'pf1', kind: 'individual' as const, name: 'Ana Lima', document: '52998224725' }
    vi.mocked(listPeople).mockResolvedValue({ rows: [ana] })
    vi.mocked(anonymizePerson).mockResolvedValue({ id: 'pf1', name: 'Titular anonimizado', active: false })
    const user = userEvent.setup()
    renderWithProviders(<PeoplePage />, { user: tenantUser(['people.view', 'people.manage']) })

    await user.click(await screen.findByRole('button', { name: 'Anonimizar Ana Lima' }))
    const dialog = await screen.findByRole('dialog', { name: 'Anonimizar titular (LGPD)' })
    const confirm = within(dialog).getByRole('button', { name: 'Anonimizar' })
    expect(confirm).toBeDisabled()
    await user.type(within(dialog).getByLabelText(/Motivo/), 'Pedido da titular')
    await user.click(confirm)
    await waitFor(() => expect(vi.mocked(anonymizePerson)).toHaveBeenCalledWith('pf1', 'Pedido da titular'))
  })
})
