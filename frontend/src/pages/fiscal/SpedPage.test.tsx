import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { generateSped, getSpedSettings, listSpedFiles, saveSpedSettings } from '../../features/fiscal/api'
import type { SpedFile, SpedSettings } from '../../features/fiscal/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import SpedPage from './SpedPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  generateSped: vi.fn(), getSpedSettings: vi.fn(), listSpedFiles: vi.fn(), saveSpedSettings: vi.fn(), downloadSpedFile: vi.fn(),
}))

const settings: SpedSettings = {
  accountant: { name: 'Contadora', cpf: '52998224725', crc: 'GO-1', email: 'c@example.com' }, inventory_account: null,
  codes: { GO: { icms_rec: null, fcp_rec: null, st_rec: null, difal_rec: null, ciap_adjustment: null } },
  establishments: [{ branch_id: 'b1', name: 'Matriz', uf: 'GO', efd_profile: 'A', efd_activity: 1 }],
}
const file: SpedFile = {
  id: 'f1', kind: 'icms_ipi', branch: { id: 'b1', name: 'Matriz' }, period: '2026-10', hash: 'abc', lines: 42, status: 'errors', created_at: '2026-11-28T10:00:00Z',
  report: { errors: ['Informe o código de receita do ICMS (E116) da UF GO nas configurações do SPED.'], warnings: ['O mês ainda não terminou: o arquivo é só uma prévia.'], totals: {} },
}
const manager = { ...tenantUser(['fiscal.view', 'fiscal.manage']), modules: ['fiscal'] }

describe('SPED', () => {
  beforeEach(() => {
    vi.mocked(getSpedSettings).mockResolvedValue(settings)
    vi.mocked(listSpedFiles).mockResolvedValue({ files: [] })
    vi.mocked(generateSped).mockReset().mockResolvedValue(file)
    vi.mocked(saveSpedSettings).mockReset().mockResolvedValue(settings)
  })

  it('gera a EFD ICMS/IPI do estabelecimento e mostra os erros das checagens', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SpedPage />, { user: manager })

    await user.clear(await screen.findByLabelText('Mês'))
    await user.type(screen.getByLabelText('Mês'), '2026-10')
    await user.type(screen.getByLabelText('Inventário (bloco H)'), '2025-12-31')
    await user.click(screen.getByRole('button', { name: 'Gerar arquivo' }))

    await waitFor(() => expect(generateSped).toHaveBeenCalled())
    expect(vi.mocked(generateSped).mock.calls[0][0]).toEqual({ kind: 'icms_ipi', period: '2026-10', branch_id: 'b1', inventory_date: '2025-12-31' })
    expect(await screen.findByRole('list', { name: 'Erros' })).toHaveTextContent('código de receita do ICMS (E116)')
    expect(screen.getByRole('list', { name: 'Avisos' })).toHaveTextContent('prévia')
  })

  it('EFD-Contribuições não pede estabelecimento', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SpedPage />, { user: manager })

    await user.selectOptions(await screen.findByLabelText('Arquivo'), 'contribuicoes')
    expect(screen.queryByLabelText('Estabelecimento')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Gerar arquivo' }))
    await waitFor(() => expect(generateSped).toHaveBeenCalled())
    expect(vi.mocked(generateSped).mock.calls[0][0]).toEqual({ kind: 'contribuicoes', period: expect.any(String) })
  })

  it('salva os códigos da UF e o perfil do estabelecimento', async () => {
    const user = userEvent.setup()
    renderWithProviders(<SpedPage />, { user: manager })

    await user.type(await screen.findByLabelText('Código de receita do ICMS (E116) — GO'), '108')
    await user.selectOptions(screen.getByLabelText('Perfil da EFD — Matriz'), 'B')
    await user.click(screen.getByRole('button', { name: 'Salvar configurações' }))

    await waitFor(() => expect(saveSpedSettings).toHaveBeenCalled())
    const sent = vi.mocked(saveSpedSettings).mock.calls[0][0]
    expect(sent.codes.GO.icms_rec).toBe('108')
    expect(sent.establishments).toEqual([{ branch_id: 'b1', efd_profile: 'B', efd_activity: 1 }])
    expect(sent.accountant.name).toBe('Contadora')
  })
})
