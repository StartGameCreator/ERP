import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
  activateContingency, cancelDocument, correctDocument, getEmitter, listDocuments, listNumberGaps, sefazStatus, transmitDocument, voidNumbers,
} from '../../features/fiscal/api'
import type { Emitter, FiscalDocumentRow, NumberGap } from '../../features/fiscal/api'
import { listBranches } from '../../features/tenancy/api'
import type { Branch } from '../../features/tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import EmitterSettingsPage from './EmitterSettingsPage'
import FiscalDocumentsPage from './FiscalDocumentsPage'

vi.mock('../../features/fiscal/api', async (original) => ({
  ...(await original<typeof import('../../features/fiscal/api')>()),
  listDocuments: vi.fn(), transmitDocument: vi.fn(), consultDocument: vi.fn(), cancelDocument: vi.fn(), correctDocument: vi.fn(), listNumberGaps: vi.fn(), voidNumbers: vi.fn(),
  getEmitter: vi.fn(), sefazStatus: vi.fn(), activateContingency: vi.fn(), deactivateContingency: vi.fn(), openDocumentFile: vi.fn(),
}))
vi.mock('../../features/tenancy/api', () => ({ listBranches: vi.fn() }))

const base: FiscalDocumentRow = {
  id: 'd1', model: 55, series: 1, number: 12, access_key: '52261111222333000181550010000000121000000010', environment: 2, status: 'authorized', status_label: 'Autorizada',
  source_type: 'sales_order', source_id: 'o1', recipient_name: 'Mercado Anápolis', total_cents: 6080, protocol: '152260000000001', status_code: 100, status_message: 'Autorizado o uso da NF-e',
  branch: { id: 'b1', name: 'Matriz' }, issued_at: '2026-11-28T10:00:00-03:00', authorized_at: '2026-11-28T10:00:05-03:00', canceled_at: null, emission_type: 1, attempts: 1,
}
const offline: FiscalDocumentRow = { ...base, id: 'd2', model: 65, number: 7, status: 'contingency', status_label: 'Emitida em contingência', emission_type: 9, status_code: null,
  status_message: 'Emitida em contingência off-line: será enviada quando a SEFAZ voltar.', last_error: 'Tempo esgotado', attempts: 1, protocol: null }
const gap: NumberGap = { id: 'g1', branch_id: 'b1', branch_name: 'Matriz', model: 55, series: 1, number_from: 11, number_to: 11, reason: 'Nota rejeitada [778]', status: 'pending', status_message: null, protocol: null, created_at: '2026-11-28T10:00:00' }
const manager = { ...tenantUser(['fiscal.view', 'fiscal.manage', 'fiscal.issue']), modules: ['fiscal'] }
const emitter: Emitter = { branch_id: 'b1', environment: 2, nfe_series: 1, nfe_next_number: 13, nfce_series: 1, nfce_next_number: 1, csc_id: null, has_csc: false, certificate: null, contingency: null, nfce_offline: null }

describe('notas na SEFAZ', () => {
  beforeEach(() => {
    vi.mocked(listDocuments).mockReset().mockResolvedValue({ rows: [base, offline], pagination: undefined })
    vi.mocked(listNumberGaps).mockResolvedValue([gap])
    vi.mocked(transmitDocument).mockResolvedValue({ ...offline, status: 'authorized', status_label: 'Autorizada' })
    vi.mocked(cancelDocument).mockResolvedValue({ ...base, status: 'canceled', status_label: 'Cancelada' })
    vi.mocked(correctDocument).mockResolvedValue({ id: 'e1', sequence: 1, protocol: '1' })
    vi.mocked(voidNumbers).mockResolvedValue({ ...gap, status: 'voided' })
  })

  it('NFC-e em contingência: aviso e enviar agora; NF-e autorizada: cancelar com justificativa e CC-e', async () => {
    const user = userEvent.setup()
    renderWithProviders(<FiscalDocumentsPage />, { user: manager })

    const row = (await screen.findByText('NFC-e 7')).closest('tr')!
    expect(within(row).getByText('Off-line')).toBeInTheDocument()
    expect(within(row).getByText(/Sem resposta da SEFAZ \(1 tentativa/)).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: 'Cancelar a nota 7' })).not.toBeInTheDocument()
    await user.click(within(row).getByRole('button', { name: 'Enviar agora a nota 7' }))
    await waitFor(() => expect(vi.mocked(transmitDocument).mock.calls[0][0]).toBe('d2'))

    await user.click(screen.getByRole('button', { name: 'Cancelar a nota 12' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByRole('button', { name: 'Cancelar nota' })).toBeDisabled()
    await user.type(within(dialog).getByLabelText('Justificativa'), 'Cliente desistiu da compra')
    await user.click(within(dialog).getByRole('button', { name: 'Cancelar nota' }))
    await waitFor(() => expect(vi.mocked(cancelDocument).mock.calls[0]).toEqual(['d1', 'Cliente desistiu da compra']))

    await user.click(screen.getByRole('button', { name: 'Carta de correção da nota 12' }))
    await user.type(await screen.findByLabelText(/^Correção/), 'Corrige o endereco de entrega')
    await user.click(screen.getByRole('button', { name: 'Registrar correção' }))
    await waitFor(() => expect(vi.mocked(correctDocument).mock.calls[0]).toEqual(['d1', 'Corrige o endereco de entrega']))
  })

  it('número de nota rejeitada fica pendente e é inutilizado com justificativa', async () => {
    const user = userEvent.setup()
    renderWithProviders(<FiscalDocumentsPage />, { user: manager })

    const table = await screen.findByRole('table', { name: 'Números a inutilizar' })
    expect(table).toHaveTextContent(/Matriz.*NF-e.*1.*11.*Pendente/)
    await user.click(within(table).getByRole('button', { name: 'Inutilizar 11 a 11' }))
    await user.type(await screen.findByLabelText('Justificativa'), 'Nota rejeitada e refeita com outro numero')
    await user.click(screen.getByRole('button', { name: 'Inutilizar' }))
    await waitFor(() => expect(vi.mocked(voidNumbers).mock.calls[0][0]).toEqual({ branch_id: 'b1', model: 55, series: 1, number_from: 11, number_to: 11, justification: 'Nota rejeitada e refeita com outro numero' }))
  })
})

describe('contingência no emissor', () => {
  beforeEach(() => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(getEmitter).mockResolvedValue(emitter)
    vi.mocked(sefazStatus).mockResolvedValue({ online: false, code: '', message: 'Falha', suggestion: 'A SEFAZ não está respondendo: ative a contingência (SVC ou EPEC) para continuar emitindo NF-e.' })
    vi.mocked(activateContingency).mockResolvedValue({ ...emitter, contingency: { type: 4, mode: 'epec', reason: 'SEFAZ GO fora do ar', started_at: null } })
  })

  it('verifica a SEFAZ e ativa o EPEC na NF-e com justificativa', async () => {
    const user = userEvent.setup()
    renderWithProviders(<EmitterSettingsPage />, { user: manager })

    await user.click((await screen.findAllByRole('button', { name: 'Verificar SEFAZ' }))[0])
    expect(await screen.findByText('SEFAZ sem resposta')).toBeInTheDocument()
    expect(screen.getByText(/ative a contingência \(SVC ou EPEC\)/)).toBeInTheDocument()

    expect(screen.getByRole('button', { name: 'Ativar na NF-e' })).toBeDisabled()
    await user.type(screen.getByLabelText('Justificativa da contingência'), 'SEFAZ GO fora do ar')
    await user.selectOptions(screen.getByLabelText('Contingência da NF-e'), 'epec')
    await user.click(screen.getByRole('button', { name: 'Ativar na NF-e' }))
    await waitFor(() => expect(vi.mocked(activateContingency).mock.calls[0]).toEqual(['b1', { model: 55, mode: 'epec', reason: 'SEFAZ GO fora do ar' }]))
  })
})
