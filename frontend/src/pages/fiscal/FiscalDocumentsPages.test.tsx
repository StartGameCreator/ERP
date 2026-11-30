import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createTestCertificate, getEmitter, issueDocument, listDocuments, saveEmitter, uploadCertificate } from '../../features/fiscal/api'
import type { Emitter, FiscalDocumentRow } from '../../features/fiscal/api'
import { OrderDocuments } from '../../features/fiscal/OrderDocuments'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { ApiError } from '../../lib/api'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import EmitterSettingsPage from './EmitterSettingsPage'
import FiscalDocumentsPage from './FiscalDocumentsPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  listDocuments: vi.fn(), issueDocument: vi.fn(), getEmitter: vi.fn(), saveEmitter: vi.fn(), uploadCertificate: vi.fn(), createTestCertificate: vi.fn(), openDocumentFile: vi.fn(),
}))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const nfe: FiscalDocumentRow = {
  id: 'd1', model: 55, series: 1, number: 12, access_key: '52261111222333000181550010000000121000000010', environment: 2, status: 'signed', status_label: 'Assinada (aguardando envio)',
  source_type: 'sales_order', source_id: 'o1', recipient_name: 'Mercado Anápolis', total_cents: 6080, protocol: null, status_code: null, status_message: null,
  branch: { id: 'b1', name: 'Matriz' }, issued_at: '2026-11-28T10:00:00-03:00', authorized_at: null, canceled_at: null,
}
const emitter: Emitter = { branch_id: 'b1', environment: 2, nfe_series: 1, nfe_next_number: 13, nfce_series: 1, nfce_next_number: 1, csc_id: null, has_csc: false, certificate: null, contingency: null, nfce_offline: null }
const manager = { ...tenantUser(['fiscal.view', 'fiscal.manage', 'fiscal.issue']), modules: ['fiscal'] }

describe('notas fiscais', () => {
  beforeEach(() => {
    vi.mocked(listDocuments).mockReset().mockResolvedValue({ rows: [nfe], pagination: undefined })
  })

  it('lista com situação, homologação e arquivos', async () => {
    renderWithProviders(<FiscalDocumentsPage />, { user: manager })

    const row = (await screen.findByText('NF-e 12')).closest('tr')!
    expect(within(row).getByText('Assinada (aguardando envio)')).toBeInTheDocument()
    expect(within(row).getByText('Homologação')).toBeInTheDocument()
    expect(within(row).getByRole('button', { name: 'DANFE da nota 12' })).toBeInTheDocument()
  })

  it('pedido sem nota oferece emitir; com nota, mostra a chave e não oferece de novo', async () => {
    vi.mocked(listDocuments).mockResolvedValueOnce({ rows: [], pagination: undefined })
    vi.mocked(issueDocument).mockResolvedValue(nfe)
    const user = userEvent.setup()
    renderWithProviders(<OrderDocuments orderId="o1" canIssue />, { user: manager })

    await user.click(await screen.findByRole('button', { name: 'Emitir NF-e' }))
    await waitFor(() => expect(issueDocument).toHaveBeenCalledWith('o1', 55))
    expect(await screen.findByText(nfe.access_key)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Emitir NF-e' })).not.toBeInTheDocument()
  })
})

describe('emissor de notas', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(getEmitter).mockReset().mockResolvedValue(emitter)
    vi.mocked(createTestCertificate).mockResolvedValue({ ...emitter, certificate: { subject: 'PADARIA:11222333000181', cnpj: '11222333000181', valid_from: '2026-11-28', valid_until: '2027-11-28', days_left: 365, expiring: false } })
    vi.mocked(uploadCertificate).mockResolvedValue(emitter)
  })

  it('instala o .pfx com a senha e gera certificado de teste em homologação', async () => {
    const user = userEvent.setup()
    renderWithProviders(<EmitterSettingsPage />, { user: manager })

    expect(await screen.findByText('Nenhum certificado A1 instalado nesta filial.')).toBeInTheDocument()
    const file = new File(['pfx'], 'empresa.pfx')
    await user.upload(screen.getByLabelText('Arquivo do certificado A1 (.pfx)'), file)
    await user.type(screen.getByLabelText('Senha do certificado'), 'segredo')
    await user.click(screen.getByRole('button', { name: 'Instalar certificado' }))
    await waitFor(() => expect(uploadCertificate).toHaveBeenCalledWith('b1', file, 'segredo'))

    await user.click(screen.getByRole('button', { name: 'Gerar certificado de teste' }))
    await waitFor(() => expect(createTestCertificate).toHaveBeenCalledWith('b1'))
  })

  it('salva séries e CSC e mostra o erro de numeração no campo', async () => {
    vi.mocked(saveEmitter).mockRejectedValue(new ApiError('Dados inválidos.', 'VALIDATION_ERROR', 422, { nfe_next_number: ['Já existe a nota 12 nesta série: o próximo número deve ser maior.'] }))
    const user = userEvent.setup()
    renderWithProviders(<EmitterSettingsPage />, { user: manager })

    const next = await screen.findByLabelText('Próximo número NF-e')
    await user.clear(next)
    await user.type(next, '5')
    await user.type(screen.getByLabelText('Identificador do CSC (NFC-e)'), '1')
    await user.type(screen.getByLabelText(/^CSC \(código/), 'ABCDEF0123456789')
    await user.click(screen.getByRole('button', { name: 'Salvar' }))

    await waitFor(() => expect(saveEmitter).toHaveBeenCalledWith('b1', { nfe_series: 1, nfe_next_number: 5, nfce_series: 1, nfce_next_number: 1, csc_id: '1', csc_token: 'ABCDEF0123456789', nfse_series: 1, nfse_next_number: 1 }))
    expect(await screen.findByLabelText('Próximo número NF-e')).toHaveAccessibleDescription('Já existe a nota 12 nesta série: o próximo número deve ser maior.')
  })
})
