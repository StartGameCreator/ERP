import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineFiscalProfile, getFiscalProfile, getFiscalSettings, saveCreditRate, saveFiscalSettings, type FiscalProfile, type FiscalProfileState } from '../../features/fiscal/api'
import { ApiError } from '../../lib/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import FiscalProfilePage from './FiscalProfilePage'

vi.mock('../../features/fiscal/api', async (original) => ({ ...(await original<typeof import('../../features/fiscal/api')>()), getFiscalProfile: vi.fn(), defineFiscalProfile: vi.fn(), getFiscalSettings: vi.fn(), saveFiscalSettings: vi.fn(), saveCreditRate: vi.fn() }))

const regimes = { mei: 'MEI', simples: 'Simples Nacional (ME/EPP)', presumido: 'Lucro Presumido', real: 'Lucro Real' }
const simples: FiscalProfile = {
  id: 'p1', regime: 'simples', regime_label: 'Simples Nacional (ME/EPP)', crt: 1, pis_cofins_regime: 'simples', irpj_period: 'none', estimate_method: null,
  simples_annexes: ['I'], simples_sublimit_exceeded: false, main_cnae: null, secondary_cnaes: [], notes: null, valid_from: '2025-01-01', valid_until: null,
}
const state = (s: Partial<FiscalProfileState>): FiscalProfileState => ({ current: null, history: [], regimes, ...s })

describe('regime tributário', () => {
  beforeEach(() => {
    vi.mocked(defineFiscalProfile).mockReset().mockResolvedValue(simples)
  })

  it('mostra o regime vigente com CRT e histórico', async () => {
    vi.mocked(getFiscalProfile).mockResolvedValue(state({ current: simples, history: [simples, { ...simples, id: 'p0', regime: 'mei', regime_label: 'MEI', valid_from: '2024-01-01', valid_until: '2024-12-31' }] }))
    renderWithProviders(<FiscalProfilePage />, { user: tenantUser(['fiscal.view']) })

    expect(await screen.findByLabelText('Resumo do regime')).toHaveTextContent('CRT na NF-e1')
    expect(screen.getByLabelText('Histórico de regimes')).toHaveTextContent('01/01/2024 a 31/12/2024')
    expect(screen.queryByRole('button', { name: 'Definir regime' })).not.toBeInTheDocument()
  })

  it('Lucro Real pede a apuração do IRPJ e a base da estimativa', async () => {
    vi.mocked(getFiscalProfile).mockResolvedValue(state({ current: simples, history: [simples] }))
    const user = userEvent.setup()
    renderWithProviders(<FiscalProfilePage />, { user: tenantUser(['fiscal.view', 'fiscal.manage']) })

    await user.selectOptions(await screen.findByLabelText('Regime'), 'real')
    expect(screen.queryByText('Anexos do Simples Nacional das atividades')).not.toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Base da estimativa mensal'), 'balance')
    await user.clear(screen.getByLabelText('Vale a partir de'))
    await user.type(screen.getByLabelText('Vale a partir de'), '2027-01-01')
    await user.click(screen.getByRole('button', { name: 'Definir regime' }))

    await waitFor(() => expect(defineFiscalProfile).toHaveBeenCalledWith({ regime: 'real', valid_from: '2027-01-01', main_cnae: undefined, irpj_period: 'annual_estimate', estimate_method: 'balance' }))
  })

  it('Simples envia os anexos marcados e mostra o erro do servidor no campo', async () => {
    vi.mocked(getFiscalProfile).mockResolvedValue(state({}))
    vi.mocked(defineFiscalProfile).mockRejectedValue(new ApiError('Dados inválidos.', 'VALIDATION_ERROR', 422, { valid_from: ['O regime vale a partir do 1º dia de um mês.'] }))
    const user = userEvent.setup()
    renderWithProviders(<FiscalProfilePage />, { user: tenantUser(['fiscal.view', 'fiscal.manage']) })

    expect(await screen.findByText(/Nenhum regime definido/)).toBeInTheDocument()
    const annexes = screen.getByRole('group', { name: 'Anexos do Simples Nacional das atividades' })
    await user.click(within(annexes).getByLabelText('Anexo III'))
    await user.click(screen.getByRole('button', { name: 'Definir regime' }))

    await waitFor(() => expect(defineFiscalProfile).toHaveBeenCalledWith(expect.objectContaining({ regime: 'simples', simples_annexes: ['I', 'III'], simples_sublimit_exceeded: false })))
    await waitFor(() => expect(screen.getByLabelText('Vale a partir de')).toHaveAttribute('aria-invalid', 'true'))
    expect(screen.getByLabelText('Vale a partir de')).toHaveAccessibleDescription('O regime vale a partir do 1º dia de um mês.')
  })

  it('parâmetros de cálculo: Tema 69 e alíquota mensal de crédito do Simples', async () => {
    vi.mocked(getFiscalProfile).mockResolvedValue(state({ current: simples, history: [simples] }))
    const settings = { exclude_icms_from_pis_cofins: true, presumption: { goods_irpj: '8.00', goods_csll: '12.00', services_irpj: '32.00', services_csll: '32.00' }, presumption_customized: false, simples_credit_rates: [{ period: '2026-10', rate: '2.5000' }] }
    vi.mocked(getFiscalSettings).mockResolvedValue(settings)
    vi.mocked(saveFiscalSettings).mockResolvedValue({ ...settings, exclude_icms_from_pis_cofins: false })
    vi.mocked(saveCreditRate).mockResolvedValue(settings)
    const user = userEvent.setup()
    renderWithProviders(<FiscalProfilePage />, { user: { ...tenantUser(['fiscal.view', 'fiscal.manage']), modules: ['fiscal'] } })

    expect(await screen.findByLabelText('Alíquotas de crédito por mês')).toHaveTextContent('10/2026: 2,5%')
    await user.click(screen.getByLabelText(/Tema 69/))
    await waitFor(() => expect(saveFiscalSettings).toHaveBeenCalledWith({ exclude_icms_from_pis_cofins: false }))
    await user.clear(screen.getByLabelText('Mês'))
    await user.type(screen.getByLabelText('Mês'), '2026-11')
    await user.type(screen.getByLabelText('Alíquota de crédito (%)'), '2,75')
    await user.click(screen.getByRole('button', { name: 'Salvar alíquota' }))
    await waitFor(() => expect(saveCreditRate).toHaveBeenCalledWith({ period: '2026-11', rate: '2.75' }))
  })

  it('sem o módulo fiscal não mostra os parâmetros de cálculo', async () => {
    vi.mocked(getFiscalProfile).mockResolvedValue(state({ current: simples, history: [simples] }))
    renderWithProviders(<FiscalProfilePage />, { user: tenantUser(['fiscal.view', 'fiscal.manage']) })

    expect(await screen.findByLabelText('Resumo do regime')).toBeInTheDocument()
    expect(screen.queryByRole('region', { name: 'Parâmetros de cálculo' })).not.toBeInTheDocument()
    expect(getFiscalSettings).not.toHaveBeenCalled()
  })
})
