import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { addLalur, assessmentHistory, closeAssessment, getAssessment, getMonthlyInputs, listLalur, reopenAssessment, saveMonthlyInputs } from '../../features/fiscal/api'
import type { AssessmentItem, AssessmentPreview } from '../../features/fiscal/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import AssessmentsPage from './AssessmentsPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  getAssessment: vi.fn(), closeAssessment: vi.fn(), reopenAssessment: vi.fn(), assessmentHistory: vi.fn(), getMonthlyInputs: vi.fn(), saveMonthlyInputs: vi.fn(),
  listLalur: vi.fn(), addLalur: vi.fn(), deleteLalur: vi.fn(),
}))

const base = { errors: [], warnings: [], closed: null, legal_act: 'Lei', due_date: '2026-11-20' }
const simples: AssessmentItem = {
  ...base, kind: 'simples', label: 'DAS — Simples Nacional', amount_cents: 409, guides: [{ code: 'DAS', label: 'DAS Simples Nacional', amount_cents: 409, due_date: '2026-11-20' }],
  details: { rbt12_cents: 48_000_000, rbt12_method: 'sum', revenue_cents: 6180, returns_cents: 0, r_factor: null,
    annexes: [{ annex: 'I', annex_name: 'Comércio', bracket: 3, nominal_rate: '9.50', deduction_cents: 1_386_000, effective_rate: '6.612500', revenue_cents: 6180, st_substituted_cents: 0, das_cents: 409 }] },
}
const icms: AssessmentItem = {
  ...base, kind: 'icms', label: 'ICMS — Matriz (GO)', branch: { id: 'b1', name: 'Matriz', uf: 'GO' }, amount_cents: 1174, due_date: '2026-11-10',
  guides: [{ code: 'ICMS-GO', label: 'ICMS próprio (GO)', amount_cents: 1174, due_date: '2026-11-10' }],
  details: { debits_cents: 1174, inbound_credits_cents: 0, returns_credits_cents: 0, previous_balance_cents: 0, own_due_cents: 1174, credit_balance_next_cents: 0, fcp_cents: 0 },
}
const pisCofins: AssessmentItem = {
  ...base, kind: 'pis_cofins', label: 'PIS/COFINS (cumulativo)', amount_cents: 183, due_date: '2026-11-25',
  guides: [{ code: 'DARF 8109', label: 'PIS', amount_cents: 33, due_date: '2026-11-25' }, { code: 'DARF 2172', label: 'COFINS', amount_cents: 150, due_date: '2026-11-25' }],
  details: { revenue_cents: 6180, base_cents: 5006, pis_cents: 33, cofins_cents: 150 },
}
const preview = (items: AssessmentItem[], regime = 'simples'): AssessmentPreview => ({ regime, period: '2026-10', assessments: items })
const manager = { ...tenantUser(['fiscal.view', 'fiscal.manage']), modules: ['fiscal'] }

describe('apurações', () => {
  beforeEach(() => {
    vi.mocked(getAssessment).mockReset().mockResolvedValue(preview([simples]))
    vi.mocked(assessmentHistory).mockResolvedValue([])
    vi.mocked(getMonthlyInputs).mockResolvedValue([{ period: '2026-10', external_revenue_cents: 0, payroll_cents: 0, other_revenue_cents: 0 }])
    vi.mocked(closeAssessment).mockReset().mockResolvedValue(preview([simples]))
  })

  it('Simples: DAS por anexo, guia e fechamento com confirmação', async () => {
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    expect(await screen.findByTestId('amount-simples')).toHaveTextContent(/R\$\s4,09/)
    expect(screen.getByRole('table', { name: 'DAS por anexo' })).toHaveTextContent(/I — Comércio.*3ª.*9,50%.*6,6125%/)
    expect(screen.getByRole('table', { name: 'Guias de DAS — Simples Nacional' })).toHaveTextContent('DAS Simples Nacional')
    await user.click(screen.getByRole('button', { name: 'Fechar DAS — Simples Nacional' }))
    await user.click(within(screen.getByRole('dialog', { name: 'Fechar DAS — Simples Nacional' })).getByRole('button', { name: 'Fechar apuração' }))

    await waitFor(() => expect(vi.mocked(closeAssessment).mock.calls[0]?.[0]).toMatchObject({ kind: 'simples', branch_id: null }))
  })

  it('Presumido: um cartão por apuração e fechamento do ICMS por filial', async () => {
    vi.mocked(getAssessment).mockResolvedValue(preview([icms, pisCofins], 'presumido'))
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    expect(await screen.findByTestId('amount-icms')).toHaveTextContent(/R\$\s11,74/)
    expect(screen.getByRole('table', { name: 'Guias de PIS/COFINS (cumulativo)' })).toHaveTextContent(/DARF 8109.*DARF 2172/)
    await user.click(screen.getByRole('button', { name: 'Fechar ICMS — Matriz (GO)' }))
    await user.click(within(screen.getByRole('dialog', { name: 'Fechar ICMS — Matriz (GO)' })).getByRole('button', { name: 'Fechar apuração' }))

    await waitFor(() => expect(vi.mocked(closeAssessment).mock.calls[0]?.[0]).toMatchObject({ kind: 'icms', branch_id: 'b1' }))
  })

  it('com erro (salário mínimo não cadastrado) não deixa fechar', async () => {
    vi.mocked(getAssessment).mockResolvedValue(preview([{ ...simples, kind: 'mei', label: 'DAS-MEI', amount_cents: 0, guides: [], errors: ['Salário mínimo de 2026 não cadastrado (base do DAS-MEI).'],
      details: { components: { inss_cents: 0, icms_cents: 100, iss_cents: 0 }, year_revenue_cents: 1000, limit_cents: 8_100_000, limit_usage_pct: 0, limit_status: 'ok', revenue_cents: 1000 } }], 'mei'))
    renderWithProviders(<AssessmentsPage />, { user: manager })

    expect(await screen.findByRole('alert')).toHaveTextContent('Salário mínimo de 2026 não cadastrado')
    expect(screen.getByRole('button', { name: 'Fechar DAS-MEI' })).toBeDisabled()
    expect(screen.getByRole('progressbar', { name: 'Uso do limite do MEI' })).toBeInTheDocument()
  })

  it('reabrir exige motivo', async () => {
    vi.mocked(getAssessment).mockResolvedValue(preview([{ ...simples, closed: { id: 'a1', closed_at: '', amount_cents: 409, title_id: 't1' } }]))
    vi.mocked(reopenAssessment).mockResolvedValue(null)
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Reabrir DAS — Simples Nacional' }))
    const dialog = screen.getByRole('dialog', { name: 'Reabrir apuração' })
    expect(within(dialog).getByRole('button', { name: 'Reabrir' })).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Motivo'), 'Venda lançada no mês errado')
    await user.click(within(dialog).getByRole('button', { name: 'Reabrir' }))

    await waitFor(() => expect(reopenAssessment).toHaveBeenCalledWith('a1', 'Venda lançada no mês errado'))
  })

  it('salva receita anterior, folha e outras receitas em centavos', async () => {
    vi.mocked(saveMonthlyInputs).mockResolvedValue([])
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    await user.type(await screen.findByLabelText('Receita de 10/2026'), '40.000,00')
    await user.type(screen.getByLabelText('Folha de 10/2026'), '12.500,50')
    await user.type(screen.getByLabelText('Outras receitas de 10/2026'), '1.000,00')
    await user.click(screen.getByRole('button', { name: 'Salvar valores' }))

    await waitFor(() => expect(vi.mocked(saveMonthlyInputs).mock.calls[0]?.[0]).toEqual([{ period: '2026-10', external_revenue_cents: 4_000_000, payroll_cents: 1_250_050, other_revenue_cents: 100_000 }]))
  })

  it('Lucro Real: LALUR/LACS do trimestre e lançamento de prejuízo', async () => {
    const quarterly: AssessmentItem = {
      ...base, kind: 'irpj_csll', label: 'IRPJ/CSLL (Lucro Real) — 3º trimestre de 2026', amount_cents: 2_011_000, due_date: '2026-10-30', guides: [],
      details: { method: 'quarterly', irpj_result: { adjusted_cents: 11_500_000, compensated_cents: 3_450_000, taxable_cents: 8_050_000 }, csll_result: { adjusted_cents: 9_500_000, compensated_cents: 2_850_000, taxable_cents: 6_650_000 },
        part_b_before: { irpj: 5_000_000, csll: 3_000_000 }, part_b_next: { irpj: 1_550_000, csll: 150_000 }, irpj_cents: 1_207_500, irpj_additional_cents: 205_000, csll_cents: 598_500 },
    }
    vi.mocked(getAssessment).mockResolvedValue(preview([quarterly], 'real'))
    vi.mocked(listLalur).mockResolvedValue({ entries: [], kinds: { accounting_profit: 'Lucro (ou prejuízo) contábil antes do IR/CSLL', addition: 'Adição', exclusion: 'Exclusão', part_b_opening: 'Saldo inicial da parte B' } })
    vi.mocked(addLalur).mockResolvedValue({ id: 'l1' })
    const user = userEvent.setup()
    renderWithProviders(<AssessmentsPage />, { user: manager })

    expect(await screen.findByRole('table', { name: 'LALUR e LACS do trimestre' })).toHaveTextContent(/IRPJ \(LALUR\).*R\$\s115\.000,00.*R\$\s34\.500,00.*R\$\s80\.500,00/)
    await user.type(await screen.findByLabelText('Descrição'), 'Prejuízo do mês')
    await user.type(screen.getByLabelText('Valor (R$)'), '-10.000,00')
    await user.click(screen.getByRole('button', { name: 'Lançar' }))

    await waitFor(() => expect(vi.mocked(addLalur).mock.calls[0]?.[0]).toMatchObject({ kind: 'accounting_profit', applies_to: 'both', amount_cents: -1_000_000, description: 'Prejuízo do mês' }))
  })
})
