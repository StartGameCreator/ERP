import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { agroProducts, cancelOperation, getSeason, listFarms, recordOperation } from '../../features/agro/api'
import type { Farm, SeasonDetail } from '../../features/agro/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import SeasonPage from './SeasonPage'

vi.mock('../../features/agro/api', async (original) => ({
  ...(await original<typeof import('../../features/agro/api')>()),
  listFarms: vi.fn(), getSeason: vi.fn(), agroProducts: vi.fn(), recordOperation: vi.fn(), cancelOperation: vi.fn(), addPlanting: vi.fn(), updateSeason: vi.fn(),
}))

const farmer = { ...tenantUser(['agro.manage']), modules: ['agro', 'estoque'] }
const farm: Farm = { id: 'f1', branch_id: 'b1', name: 'Fazenda Boa Vista', area_ha: '500.0000', city: null, uf: 'GO', car_code: null, state_registration: null, active: true,
  fields: [{ id: 't1', name: 'T1', area_ha: '100.0000', active: true }] }
const season: SeasonDetail = {
  id: 's1', farm_id: 'f1', product_id: 'soy', name: 'Soja 2026/27', crop: 'soja', status: 'active', starts_on: '2026-10-01', ends_on: null, target_yield: '60.00',
  product: { id: 'soy', name: 'Soja em grão', unit: 'SC' },
  plantings: [{ id: 'pl1', field_id: 't1', field: 'T1', area_ha: '100.0000', variety: null, planted_on: null }],
  operations: [{ id: 'o1', planting_id: 'pl1', kind: 'spraying', kind_label: 'Pulverização', performed_on: '2026-11-20', area_ha: '100.0000', service_cost_cents: 50000, safety_interval_days: 30,
    safe_from: '2026-12-20', harvested_quantity: null, operator: null, agronomist: 'Eng. Lúcia', notes: null, canceled_at: null, cancel_reason: null,
    inputs: [{ product_id: 'h', product: 'Herbicida', unit: 'L', quantity: '50.000', unit_cost_cents: 4000 }] }],
  summary: { area_ha: '100.0000', inputs_cost_cents: 800000, services_cost_cents: 150000, total_cost_cents: 950000, cost_per_ha_cents: 9500, harvested_quantity: '6000.000',
    yield_per_ha: '60.00', target_yield: '60.00', cost_per_unit_cents: 158, by_kind: {},
    plantings: [{ planting_id: 'pl1', field: 'T1', area_ha: '100.0000', total_cost_cents: 950000, harvested_quantity: '6000.000', yield_per_ha: '60.00' }] },
}

describe('Agro', () => {
  beforeEach(() => {
    vi.mocked(listFarms).mockResolvedValue([farm])
    vi.mocked(getSeason).mockResolvedValue(season)
    vi.mocked(agroProducts).mockResolvedValue([{ id: 'npk', code: 'NPK', name: 'Adubo NPK', unit: 'KG', cost_cents: 300, stock: '5000.000' }])
    vi.mocked(recordOperation).mockReset().mockResolvedValue(season)
  })

  it('mostra o resultado e lança adubação com insumo do estoque', async () => {
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/agro/seasons/:id" element={<SeasonPage />} /></Routes>, { user: farmer, route: '/agro/seasons/s1' })

    const result = await screen.findByRole('region', { name: 'Resultado da safra' })
    expect(within(result).getByText(/R\$\s9\.500,00/)).toBeInTheDocument()
    expect(within(result).getByText('meta 60')).toBeInTheDocument()
    expect(screen.getByText(/Carência até 20\/12\/2026/)).toBeInTheDocument()

    await user.selectOptions(screen.getByLabelText('Operação'), 'fertilizing')
    await user.type(screen.getByLabelText('Custo de serviço (R$)'), '1.000,00')
    await user.click(screen.getByRole('button', { name: '+ Insumo (baixa do estoque)' }))
    await user.selectOptions(await screen.findByLabelText('Insumo 1'), 'npk')
    await user.type(screen.getByLabelText('Quantidade'), '2000')
    await user.click(screen.getByRole('button', { name: 'Lançar' }))
    await waitFor(() => expect(vi.mocked(recordOperation).mock.calls[0]).toEqual(['pl1', expect.objectContaining({ kind: 'fertilizing', service_cost_cents: 100000, inputs: [{ product_id: 'npk', quantity: 2000 }] })]))
  })

  it('colheita pede quantidade e aceita justificativa; estorno pede motivo', async () => {
    vi.mocked(cancelOperation).mockResolvedValue(season)
    vi.spyOn(window, 'prompt').mockReturnValue('Talhão errado')
    const user = userEvent.setup()
    renderWithProviders(<Routes><Route path="/agro/seasons/:id" element={<SeasonPage />} /></Routes>, { user: farmer, route: '/agro/seasons/s1' })

    await user.selectOptions(await screen.findByLabelText('Operação'), 'harvest')
    expect(screen.queryByRole('button', { name: '+ Insumo (baixa do estoque)' })).not.toBeInTheDocument()
    await user.type(screen.getByLabelText('Colhido (SC)'), '6000')
    await user.type(screen.getByLabelText('Justificativa (se dentro da carência)'), 'Bula sem carência')
    await user.click(screen.getByRole('button', { name: 'Lançar' }))
    await waitFor(() => expect(vi.mocked(recordOperation).mock.calls[0][1]).toMatchObject({ kind: 'harvest', harvested_quantity: 6000, override_reason: 'Bula sem carência' }))

    await user.click(within(screen.getByRole('list', { name: 'Caderno de campo' })).getByRole('button', { name: 'Estornar' }))
    await waitFor(() => expect(vi.mocked(cancelOperation)).toHaveBeenCalledWith('o1', 'Talhão errado'))
  })
})
