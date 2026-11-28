import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { assessmentHistory, closeAssessment, getAssessment, getMonthlyInputs, reopenAssessment, saveMonthlyInputs } from '../../features/fiscal/api'
import type { Assessment } from '../../features/fiscal/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import AssessmentsPage from './AssessmentsPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  getAssessment: vi.fn(), closeAssessment: vi.fn(), reopenAssessment: vi.fn(), assessmentHistory: vi.fn(), getMonthlyInputs: vi.fn(), saveMonthlyInputs: vi.fn(),
}))

const simples: Assessment = {
  kind: 'simples', period: '2026-10', due_date: '2026-11-20', amount_cents: 409, revenue_cents: 6180, returns_cents: 0, warnings: [], errors: [], closed: null,
  rbt12_cents: 48_000_000, rbt12_method: 'sum', r_factor: null,
  annexes: [{ annex: 'I', annex_name: 'Comércio', bracket: 3, nominal_rate: '9.50', deduction_cents: 1_386_000, effective_rate: '6.612500', revenue_cents: 6180, st_substituted_cents: 0, das_cents: 409 }],
}
const manager = { ...tenantUser(['fiscal.view', 'fiscal.manage']), modules: ['fiscal'] }

describe('apurações', () => {
  beforeEach(() => {
    vi.mocked(getAssessment).mockReset().mockResolvedValue(simples)
    vi.mocked(assessmentHistory).mockResolvedValue([])
    vi.mocked(getMonthlyInputs).mockResolvedValue([{ period: '2026-10', external_revenue_cents: 0, payroll_cents: 0 }])
    vi.mocked(closeAssessment).mockReset().mockResolvedValue({ ...simples, closed: { id: 'a1', closed_at: '', amount_cents: 409, title_id: 't1' } })
  })

  it('mostra o DAS por anexo e fecha com confirmação', async () => {
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    expect(await screen.findByTestId('amount')).toHaveTextContent(/R\$\s4,09/)
    expect(screen.getByRole('table', { name: 'DAS por anexo' })).toHaveTextContent(/I — Comércio.*3ª.*9,50%.*6,6125%/)
    expect(screen.getByText('soma dos 12 meses anteriores')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Fechar apuração' }))
    await user.click(within(screen.getByRole('dialog', { name: 'Fechar apuração' })).getByRole('button', { name: 'Fechar apuração' }))

    await waitFor(() => expect(vi.mocked(closeAssessment).mock.calls[0]?.[0]).toMatch(/^\d{4}-\d{2}$/))
  })

  it('com erro (salário mínimo não cadastrado) não deixa fechar', async () => {
    vi.mocked(getAssessment).mockResolvedValue({ ...simples, kind: 'mei', annexes: undefined, amount_cents: 0, errors: ['Salário mínimo de 2026 não cadastrado (base do DAS-MEI).'],
      components: { inss_cents: 0, icms_cents: 100, iss_cents: 0 }, year_revenue_cents: 1000, limit_cents: 8_100_000, limit_usage_pct: 0, limit_status: 'ok' })
    renderWithProviders(<AssessmentsPage />, { user: manager })

    expect(await screen.findByRole('alert')).toHaveTextContent('Salário mínimo de 2026 não cadastrado')
    expect(screen.getByRole('button', { name: 'Fechar apuração' })).toBeDisabled()
    expect(screen.getByRole('progressbar', { name: 'Uso do limite do MEI' })).toBeInTheDocument()
  })

  it('reabrir exige motivo', async () => {
    vi.mocked(getAssessment).mockResolvedValue({ ...simples, closed: { id: 'a1', closed_at: '', amount_cents: 409, title_id: 't1' } })
    vi.mocked(reopenAssessment).mockResolvedValue(null)
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Reabrir' }))
    const dialog = screen.getByRole('dialog', { name: 'Reabrir apuração' })
    expect(within(dialog).getByRole('button', { name: 'Reabrir' })).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Motivo'), 'Venda lançada no mês errado')
    await user.click(within(dialog).getByRole('button', { name: 'Reabrir' }))

    await waitFor(() => expect(reopenAssessment).toHaveBeenCalledWith('a1', 'Venda lançada no mês errado'))
  })

  it('salva receita anterior e folha em centavos', async () => {
    vi.mocked(saveMonthlyInputs).mockResolvedValue([])
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    await user.type(await screen.findByLabelText('Receita de 10/2026'), '40.000,00')
    await user.type(screen.getByLabelText('Folha de 10/2026'), '12.500,50')
    await user.click(screen.getByRole('button', { name: 'Salvar valores' }))

    await waitFor(() => expect(vi.mocked(saveMonthlyInputs).mock.calls[0]?.[0]).toEqual([{ period: '2026-10', external_revenue_cents: 4_000_000, payroll_cents: 1_250_050 }]))
  })
})
