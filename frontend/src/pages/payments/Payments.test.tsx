import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchMyBilling } from '../../features/billing/api'
import { listAccounts, listTitles } from '../../features/finance/api'
import { cancelCharge, createCharge, getPaymentAccount, listCharges, savePaymentAccount } from '../../features/payments/api'
import type { Charge, PaymentAccountState } from '../../features/payments/api'
import { tenantUser } from '../../test/fixtures'
import { renderWithProviders } from '../../test/render'
import { essencial, overdueInvoice, subscription } from '../billing/billing.fixtures'
import MyBillingPage from '../billing/MyBillingPage'
import { bank, cash, overdueTitle } from '../finance/finance.fixtures'
import TitlesPage from '../finance/TitlesPage'
import PaymentAccountPage from './PaymentAccountPage'

vi.mock('../../features/payments/api', async (original) => ({
  ...(await original<typeof import('../../features/payments/api')>()),
  getPaymentAccount: vi.fn(), savePaymentAccount: vi.fn(), checkPaymentAccount: vi.fn(), listCharges: vi.fn(), createCharge: vi.fn(), refreshCharge: vi.fn(), cancelCharge: vi.fn(),
}))
vi.mock('../../features/finance/api', async (original) => ({ ...(await original<typeof import('../../features/finance/api')>()), listTitles: vi.fn(), listAccounts: vi.fn() }))
vi.mock('../../features/billing/api', async (original) => ({ ...(await original<typeof import('../../features/billing/api')>()), fetchMyBilling: vi.fn() }))

const pix: Charge = {
  id: 'c1', payable_type: 'title', payable_id: 't1', method: 'pix', method_label: 'Pix', amount_cents: 100000, status: 'pending', status_label: 'Aguardando pagamento',
  provider_id: '1001', pix_code: '00020126580014br.gov.bcb.pix', pix_qr_base64: 'iVBORw0KGgo=', boleto_url: null, boleto_barcode: null, checkout_url: null,
  paid_cents: null, fee_cents: null, error: null, expires_at: '2026-11-30T12:00:00Z', paid_at: null, created_at: '2026-11-29T12:00:00Z',
}
const state: PaymentAccountState = {
  owner: 'tenant', methods: { pix: 'Pix', boleto: 'Boleto', card_link: 'Link de pagamento (cartão)' },
  account: { id: 'a1', provider: 'mercadopago', environment: 'sandbox', public_key: 'TEST-pk', has_access_token: true, has_webhook_secret: true, financial_account_id: 'bank',
    methods: ['pix', 'boleto'], boleto_days: 3, pix_minutes: 1440, active: true, webhook_url: 'https://erp.example/api/v1/webhooks/payments/mercadopago/a1',
    last_check: { status: 'ok', message: 'Conectado à conta LOJA_TESTE (credencial de teste)', at: '2026-11-29T12:00:00Z' } },
}
const payer = { ...tenantUser(['finance.view', 'finance.manage']), modules: ['financeiro', 'pagamentos'] }

describe('HUB de pagamentos', () => {
  beforeEach(() => {
    vi.mocked(getPaymentAccount).mockResolvedValue(state)
    vi.mocked(savePaymentAccount).mockReset().mockResolvedValue(state)
    vi.mocked(listAccounts).mockResolvedValue([cash, bank])
    vi.mocked(listTitles).mockResolvedValue({ rows: [overdueTitle], meta: { open_total_cents: 100000 } })
    vi.mocked(listCharges).mockReset().mockResolvedValue([])
    vi.mocked(createCharge).mockReset().mockResolvedValue(pix)
  })

  it('conta: mostra a conexão e o webhook, salva sem reenviar o token e escolhe os meios', async () => {
    const user = userEvent.setup()
    renderWithProviders(<PaymentAccountPage />, { user: payer })

    expect(await screen.findByText(/Conectado à conta LOJA_TESTE/)).toBeInTheDocument()
    expect(screen.getByTestId('webhook-url')).toHaveTextContent('/webhooks/payments/mercadopago/a1')
    expect(screen.getByLabelText('Access token (vazio = manter o atual)')).toHaveValue('')
    await user.click(screen.getByLabelText('Link de pagamento (cartão)'))
    await user.click(screen.getByRole('button', { name: 'Salvar e testar' }))

    await waitFor(() => expect(savePaymentAccount).toHaveBeenCalled())
    const sent = vi.mocked(savePaymentAccount).mock.calls[0][0]
    expect(sent).toMatchObject({ environment: 'sandbox', financial_account_id: 'bank', methods: ['pix', 'boleto', 'card_link'], pix_minutes: 1440 })
    expect(sent).not.toHaveProperty('access_token')
  })

  it('contas a receber: Cobrar gera o Pix e mostra o QR e o copia e cola', async () => {
    vi.mocked(listCharges).mockResolvedValueOnce([]).mockResolvedValue([pix])
    const user = userEvent.setup()
    renderWithProviders(<TitlesPage kind="receivable" />, { user: payer })

    await user.click(await screen.findByRole('button', { name: 'Cobrar título 12' }))
    const dialog = await screen.findByRole('dialog', { name: 'Cobrança — título 12' })
    await user.click(within(dialog).getByRole('button', { name: 'Gerar Pix' }))

    await waitFor(() => expect(vi.mocked(createCharge).mock.calls[0]).toEqual(['title', 't1', 'pix']))
    expect(await within(dialog).findByRole('img', { name: 'QR Code do Pix' })).toBeInTheDocument()
    expect(within(dialog).getByLabelText('Pix copia e cola')).toHaveValue(pix.pix_code)
    expect(within(dialog).queryByRole('button', { name: 'Gerar Pix' })).not.toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Cancelar cobrança' }))
    await waitFor(() => expect(vi.mocked(cancelCharge).mock.calls[0][0]).toBe('c1'))
  })

  it('sem o módulo de pagamentos, não há botão Cobrar', async () => {
    renderWithProviders(<TitlesPage kind="receivable" />, { user: { ...payer, modules: ['financeiro'] } })
    await screen.findByText('Pedido de venda 7')
    expect(screen.queryByRole('button', { name: 'Cobrar título 12' })).not.toBeInTheDocument()
  })

  it('minha assinatura: a empresa paga a fatura pelo Pix gerado, sem poder gerar ou cancelar', async () => {
    vi.mocked(fetchMyBilling).mockResolvedValue({ subscription: { ...subscription, plan_details: essencial }, invoices: [overdueInvoice], modules: [] })
    vi.mocked(listCharges).mockResolvedValue([{ ...pix, payable_type: 'invoice', payable_id: overdueInvoice.id }])
    const user = userEvent.setup()
    renderWithProviders(<MyBillingPage />, { user: tenantUser(['billing.view']) })

    await user.click(await screen.findByRole('button', { name: `Pagar fatura ${overdueInvoice.number}` }))
    const dialog = await screen.findByRole('dialog')
    expect(await within(dialog).findByLabelText('Pix copia e cola')).toHaveValue(pix.pix_code)
    expect(within(dialog).queryByRole('button', { name: 'Cancelar cobrança' })).not.toBeInTheDocument()
    expect(vi.mocked(listCharges)).toHaveBeenCalledWith('invoice', overdueInvoice.id)
  })
})
