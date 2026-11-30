import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { listServices } from '../../features/agenda/api'
import { createBatch, getBatch, listBatches, listClaims, listInsurers, saveInsurerPrices, settleBatch } from '../../features/clinic/api'
import type { Claim, ClaimBatch, Insurer } from '../../features/clinic/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import InsurancePage from './InsurancePage'

vi.mock('../../features/clinic/api', async (original) => ({
  ...(await original<typeof import('../../features/clinic/api')>()),
  listInsurers: vi.fn(), createInsurer: vi.fn(), updateInsurer: vi.fn(), createPlan: vi.fn(), updatePlan: vi.fn(), saveInsurerPrices: vi.fn(),
  listClaims: vi.fn(), listBatches: vi.fn(), createBatch: vi.fn(), getBatch: vi.fn(), settleBatch: vi.fn(), downloadBatch: vi.fn(),
}))
vi.mock('../../features/agenda/api', async (original) => ({ ...(await original<typeof import('../../features/agenda/api')>()), listServices: vi.fn() }))

const billing = { ...tenantUser(['clinic.billing', 'clinic.patients']), modules: ['clinicas', 'agenda'] }
const insurer: Insurer = { id: 'i1', person_id: 'pe', name: 'Saúde Total', ans_code: '123456', payment_days: 30, active: true, plans: [{ id: 'pl', name: 'Ouro', active: true }], prices: [] }
const claim = (over: Partial<Claim>): Claim => ({ id: 'c1', insurer_id: 'i1', appointment_id: 'a', batch_id: null, tuss_code: '10101012', authorization: null, amount_cents: 12000, paid_cents: 0,
  status: 'pending', status_label: 'A enviar', denial_reason: null, service_date: '2026-12-07', patient: 'Maria', procedure: 'Consulta', card_number: '1', ...over })

describe('Convênios', () => {
  beforeEach(() => {
    vi.mocked(listInsurers).mockResolvedValue([insurer])
    vi.mocked(listServices).mockResolvedValue([{ id: 's1', code: 'C', name: 'Consulta', duration_minutes: 30, price_cents: 20000 }])
  })

  it('tabela da operadora com valor, coparticipação e TUSS', async () => {
    vi.mocked(saveInsurerPrices).mockResolvedValue(insurer)
    const user = userEvent.setup()
    renderWithProviders(<InsurancePage />, { user: billing })

    await user.type(await screen.findByLabelText('Consulta: valor do convênio'), '120,00')
    await user.type(screen.getByLabelText('Consulta: coparticipação'), '10,00')
    await user.type(screen.getByLabelText('Consulta: código TUSS'), '10101012')
    await user.click(screen.getByRole('button', { name: 'Salvar tabela' }))
    await waitFor(() => expect(vi.mocked(saveInsurerPrices)).toHaveBeenCalledWith('i1', [{ product_id: 's1', price_cents: 12000, copay_cents: 1000, tuss_code: '10101012' }]))
  })

  it('faturamento: fecha o lote e registra o retorno com glosa', async () => {
    const batch: ClaimBatch = { id: 'b1', insurer_id: 'i1', insurer: 'Saúde Total', number: 1, status: 'sent', total_cents: 12000, paid_cents: 0, denied_cents: 0, title_id: 't',
      sent_at: '2026-12-07T12:00:00Z', settled_at: null, claims: [claim({ status: 'batched', batch_id: 'b1' })] }
    vi.mocked(listClaims).mockResolvedValue([claim({})])
    vi.mocked(listBatches).mockResolvedValue([])
    vi.mocked(createBatch).mockResolvedValue(batch)
    vi.mocked(getBatch).mockResolvedValue(batch)
    vi.mocked(settleBatch).mockResolvedValue({ ...batch, status: 'settled' })
    const user = userEvent.setup()
    renderWithProviders(<InsurancePage />, { user: billing })

    await user.click(await screen.findByRole('tab', { name: 'Faturamento' }))
    expect(await screen.findByText(/1 guia\(s\) · R\$\s120,00/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Fechar lote' }))
    await waitFor(() => expect(vi.mocked(createBatch)).toHaveBeenCalledWith('i1'))

    const pago = await screen.findByLabelText('Pago: Maria Consulta')
    await user.clear(pago)
    await user.type(pago, '90,00')
    await user.type(screen.getByLabelText('Motivo: Maria Consulta'), 'Valor acima da tabela')
    await user.click(screen.getByRole('button', { name: 'Registrar retorno' }))
    await waitFor(() => expect(vi.mocked(settleBatch)).toHaveBeenCalledWith('b1', [{ id: 'c1', paid_cents: 9000, denial_reason: 'Valor acima da tabela' }]))
    expect(within(screen.getByRole('table')).getByText('Maria')).toBeInTheDocument()
  })
})
