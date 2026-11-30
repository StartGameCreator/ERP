import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getClientMap } from '../features/tenancy/api'
import type { ClientMap } from '../features/tenancy/api'
import { platformUser, resellerUser } from '../test/fixtures'
import { renderWithProviders } from '../test/render'
import ClientMapPage from './ClientMapPage'

vi.mock('../features/tenancy/api', async (original) => ({ ...(await original<typeof import('../features/tenancy/api')>()), getClientMap: vi.fn() }))

const resellers: ClientMap = {
  kind: 'resellers', total: 4, located: 3, without_location: 1,
  by_uf: [{ uf: 'GO', count: 2 }, { uf: 'DF', count: 1 }],
  by_city: [{ uf: 'GO', city_ibge: '5208707', city: 'Goiânia', count: 2 }, { uf: 'DF', city_ibge: '5300108', city: 'Brasília', count: 1 }],
  items: [
    { id: 'r1', name: 'Revenda Goiânia', status: 'active', uf: 'GO', city_ibge: '5208707', city: 'Goiânia', detail: '5 empresa(s)' },
    { id: 'r2', name: 'Revenda Centro', status: 'active', uf: 'GO', city_ibge: '5208707', city: 'Goiânia', detail: '1 empresa(s)' },
    { id: 'r3', name: 'Revenda Brasília', status: 'suspended', uf: 'DF', city_ibge: '5300108', city: 'Brasília', detail: '0 empresa(s)' },
    { id: 'r4', name: 'Revenda Nova', status: 'active', uf: null, city_ibge: null, city: null, detail: null },
  ],
}
const tenants: ClientMap = { ...resellers, kind: 'tenants', total: 1, located: 1, without_location: 0, by_uf: [{ uf: 'GO', count: 1 }],
  by_city: [{ uf: 'GO', city_ibge: '5201108', city: 'Anápolis', count: 1 }], items: [{ id: 't1', name: 'Padaria Sol', status: 'active', uf: 'GO', city_ibge: '5201108', city: 'Anápolis', detail: 'Revendedor: Revenda Goiânia' }] }

/** Malha mínima no formato do arquivo do IBGE (contornos em SVG + sedes municipais). */
const geography = {
  states: [
    { uf: 'GO', outline: 'M300,300 L360,300 L360,360 Z', bounds: [300, 300, 360, 360] },
    { uf: 'DF', outline: 'M370,310 L380,310 L380,320 Z', bounds: [370, 310, 380, 320] },
    { uf: 'SP', outline: 'M300,400 L360,400 L360,460 Z', bounds: [300, 400, 360, 460] },
  ],
  cities: [['GO', 'Goiânia', -16.68, -49.25], ['GO', 'Anápolis', -16.33, -48.95], ['DF', 'Brasília', -15.79, -47.88]],
}

describe('mapa de clientes', () => {
  beforeEach(() => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify(geography), { status: 200 })))
    vi.mocked(getClientMap).mockReset().mockImplementation(async (kind) => (kind === 'resellers' ? resellers : tenants))
  })

  it('plataforma: revendedores por estado, filtro por estado e aba de empresas', async () => {
    const user = userEvent.setup()
    renderWithProviders(<ClientMapPage />, { user: platformUser })

    const summary = await screen.findByRole('list', { hidden: true, name: 'Legenda' })
    expect(summary).toHaveTextContent('nenhum')
    expect(screen.getByLabelText('Resumo')).toHaveTextContent(/Total de revendedores\s*4.*Sem localização\s*1/)
    expect(screen.getByRole('button', { name: 'Goiás: 2 revendedores' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'São Paulo: 0 revendedores' })).toBeInTheDocument()
    expect(screen.getByText('Sem localização', { selector: 'span' })).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Distrito Federal: 1 revendedor' }))
    expect(screen.getByRole('heading', { name: 'Cidades — Distrito Federal' })).toBeInTheDocument()
    const list = screen.getByRole('table', { name: 'Lista de revendedores' })
    expect(within(list).getAllByRole('row')).toHaveLength(2)
    expect(within(list).getByText('Revenda Brasília')).toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: 'Empresas (lojistas)' }))
    expect(await screen.findByText('Padaria Sol')).toBeInTheDocument()
    expect(screen.getByRole('table', { name: 'empresas por cidade' })).toHaveTextContent('Anápolis')
  })

  it('revendedor só vê a aba das empresas', async () => {
    renderWithProviders(<ClientMapPage />, { user: resellerUser(['tenants.view']) })

    expect(await screen.findByText('Padaria Sol')).toBeInTheDocument()
    expect(screen.queryByRole('tab', { name: 'Revendedores' })).not.toBeInTheDocument()
    expect(getClientMap).not.toHaveBeenCalledWith('resellers')
  })
})
