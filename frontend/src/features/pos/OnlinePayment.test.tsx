import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Charge } from '../payments/api'
import { addTerminal, listTerminals } from '../payments/api'
import { TerminalsSection } from '../payments/TerminalsSection'
import { listBranches } from '../tenancy/api'
import type { Branch } from '../tenancy/types'
import { TENANT_ID, tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { cancelPosCharge, createPosCharge, refreshPosCharge } from './api'
import { PaymentDialog } from './PaymentDialog'

vi.mock('./api', async (original) => ({ ...(await original<typeof import('./api')>()), createPosCharge: vi.fn(), refreshPosCharge: vi.fn(), cancelPosCharge: vi.fn() }))
vi.mock('../payments/api', async (original) => ({ ...(await original<typeof import('../payments/api')>()), listTerminals: vi.fn(), addTerminal: vi.fn(), updateTerminal: vi.fn() }))
vi.mock('../tenancy/api', () => ({ listBranches: vi.fn() }))

const methods = [{ id: 'm-cash', name: 'Dinheiro', type: 'cash' }, { id: 'm-pix', name: 'Pix', type: 'pix' }, { id: 'm-credit', name: 'Cartão de crédito', type: 'credit_card' }]
const charge = (over: Partial<Charge>): Charge => ({
  id: 'c1', payable_type: 'title', payable_id: 'x', method: 'pix', method_label: 'Pix', amount_cents: 6180, status: 'pending', status_label: 'Aguardando pagamento',
  provider_id: '1', pix_code: '000201pix', pix_qr_base64: 'iVBORw0KGgo=', boleto_url: null, boleto_barcode: null, checkout_url: null, paid_cents: null, fee_cents: null,
  error: null, expires_at: null, paid_at: null, created_at: null, ...over,
})
const online = { pix: true, terminals: [{ id: 't1', name: 'Caixa 1', branch_id: 'b1' }] }

describe('pagamento online no PDV', () => {
  beforeEach(() => {
    vi.mocked(createPosCharge).mockReset()
    vi.mocked(refreshPosCharge).mockReset()
    vi.mocked(cancelPosCharge).mockReset()
  })

  it('Pix com QR: gera, mostra o QR, trava até pagar e finaliza com o charge_id', async () => {
    vi.mocked(createPosCharge).mockResolvedValue(charge({}))
    vi.mocked(refreshPosCharge).mockResolvedValueOnce(charge({})).mockResolvedValue(charge({ status: 'paid', status_label: 'Paga' }))
    const onConfirm = vi.fn()
    const user = userEvent.setup()
    renderWithProviders(<PaymentDialog total={6180} methods={methods} fiscal={false} loading={false} branchId="b1" online={online} onConfirm={onConfirm} onClose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Pix' }))
    await user.click(screen.getByRole('button', { name: 'Gerar QR Pix' }))
    expect(vi.mocked(createPosCharge).mock.calls[0][0]).toEqual({ branch_id: 'b1', method: 'pix', amount_cents: 6180 })
    expect(await screen.findByRole('img', { name: 'QR Code do Pix' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Finalizar venda' })).toBeDisabled()

    expect(await screen.findByText('Pix recebido', {}, { timeout: 8000 })).toBeInTheDocument()
    expect(screen.getByLabelText('Pix')).toBeDisabled()
    await user.click(screen.getByRole('button', { name: 'Finalizar venda' }))
    expect(onConfirm.mock.calls[0][0].payments).toEqual([{ payment_method_id: 'm-pix', amount_cents: 6180, charge_id: 'c1' }])
  }, 15000)

  it('cartão na maquininha da filial: escolhe parcelas e cancela se o cliente desistir', async () => {
    vi.mocked(createPosCharge).mockResolvedValue(charge({ method: 'point', pix_code: null, pix_qr_base64: null }))
    vi.mocked(cancelPosCharge).mockResolvedValue(charge({ method: 'point', status: 'canceled', status_label: 'Cancelada' }))
    const user = userEvent.setup()
    renderWithProviders(<PaymentDialog total={6180} methods={methods} fiscal={false} loading={false} branchId="b1" online={online} onConfirm={() => {}} onClose={() => {}} />)

    await user.click(screen.getByRole('button', { name: 'Cartão de crédito' }))
    await user.selectOptions(screen.getByLabelText('Parcelas'), '3')
    await user.click(screen.getByRole('button', { name: 'Cobrar na maquininha' }))
    expect(vi.mocked(createPosCharge).mock.calls[0][0]).toEqual({ branch_id: 'b1', method: 'point', amount_cents: 6180, terminal_id: 't1', card_type: 'credit_card', installments: 3 })
    expect(await screen.findByText(/aguardando o cartão/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Cancelar cobrança' }))
    await waitFor(() => expect(cancelPosCharge).toHaveBeenCalledWith('c1'))
    expect(await screen.findByRole('button', { name: 'Cobrar na maquininha' })).toBeInTheDocument()
  })

  it('sem maquininha na filial, cartão fica só manual', () => {
    renderWithProviders(<PaymentDialog total={6180} methods={methods} fiscal={false} loading={false} branchId="b2" online={online} onConfirm={() => {}} onClose={() => {}} />)
    expect(screen.queryByRole('button', { name: 'Cobrar na maquininha' })).not.toBeInTheDocument()
  })
})

describe('maquininhas', () => {
  it('vincula a maquininha do Mercado Pago a uma filial', async () => {
    vi.mocked(listBranches).mockResolvedValue({ rows: [{ id: 'b1', tenant_id: TENANT_ID, name: 'Matriz', code: 'F01', is_headquarters: true, address: null, status: 'active' } as Branch] })
    vi.mocked(listTerminals).mockResolvedValue({ terminals: [], devices: [{ id: 'PAX_A910__1', operating_mode: 'PDV', linked: false }], devices_error: null })
    vi.mocked(addTerminal).mockResolvedValue({ id: 't1', branch_id: 'b1', device_id: 'PAX_A910__1', name: 'Caixa 1', active: true })
    const user = userEvent.setup()
    renderWithProviders(<TerminalsSection />, { user: tenantUser(['finance.manage']) })

    await user.type(await screen.findByLabelText('Nome — PAX_A910__1'), 'Caixa 1')
    await waitFor(() => expect(screen.getByLabelText('Filial — PAX_A910__1')).toHaveValue('b1'))
    await user.click(within(screen.getByText('PAX_A910__1').closest('div')!.parentElement!).getByRole('button', { name: 'Vincular' }))
    await waitFor(() => expect(vi.mocked(addTerminal).mock.calls[0][0]).toEqual({ device_id: 'PAX_A910__1', branch_id: 'b1', name: 'Caixa 1' }))
  })
})
