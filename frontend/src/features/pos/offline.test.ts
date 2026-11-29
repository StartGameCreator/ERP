import { AxiosError } from 'axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { posSync } from './api'
import type { OfflineSale, PosLine } from './api'
import { searchCatalog } from './offlineCatalog'
import { enqueue, pendingSales, rejectedSales, retryRejected, syncNow } from './offlineQueue'
import { memoryStore, setOfflineStore } from './offlineStore'

vi.mock('./api', async (original) => ({ ...(await original<typeof import('./api')>()), posSync: vi.fn() }))

const sale = (ref: string): OfflineSale => ({ client_ref: ref, sold_at: '2026-12-07T13:00:00Z', branch_id: 'b1', cash_session_id: 's1',
  items: [{ product_id: 'p', quantity: '1', discount_cents: 0 }], payments: [{ payment_method_id: 'cash', amount_cents: 1000 }] })
const line = (over: Partial<PosLine>): PosLine => ({ product_id: 'p', code: 'X', name: 'X', barcode: null, unit: 'UN', decimals: 0, unit_price_cents: 100, quantity: '1', discount_cents: 0, ...over })

describe('SEUPDV off-line', () => {
  beforeEach(() => { setOfflineStore(memoryStore()); vi.mocked(posSync).mockReset() })

  it('envia a fila: criadas e já existentes saem, recusadas vão para conferência e podem voltar', async () => {
    await enqueue({ sale: sale('aaaaaaaa-1'), total_cents: 1000 })
    await enqueue({ sale: sale('aaaaaaaa-2'), total_cents: 1000 })
    await enqueue({ sale: sale('aaaaaaaa-3'), total_cents: 1000 })
    await enqueue({ sale: sale('aaaaaaaa-1'), total_cents: 1000 }) // a mesma venda não entra duas vezes
    expect(await pendingSales()).toHaveLength(3)
    vi.mocked(posSync).mockResolvedValueOnce({ results: [
      { client_ref: 'aaaaaaaa-1', status: 'created', order_id: 'o1', number: 1 },
      { client_ref: 'aaaaaaaa-2', status: 'duplicate', order_id: 'o2', number: 2 },
      { client_ref: 'aaaaaaaa-3', status: 'rejected', error: 'Abra o caixa antes de vender.' },
    ] })
    expect(await syncNow()).toEqual({ sent: 2, rejected: 1 })
    expect(await pendingSales()).toEqual([])
    expect((await rejectedSales()).map((r) => r.error)).toEqual(['Abra o caixa antes de vender.'])

    await retryRejected('aaaaaaaa-3')
    expect((await pendingSales()).map((q) => q.sale.client_ref)).toEqual(['aaaaaaaa-3'])
    expect(await rejectedSales()).toEqual([])
  })

  it('sem rede, a fila fica intacta para a próxima tentativa', async () => {
    await enqueue({ sale: sale('bbbbbbbb-1'), total_cents: 500 })
    vi.mocked(posSync).mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
    expect(await syncNow()).toEqual({ sent: 0, rejected: 0 })
    expect(await pendingSales()).toHaveLength(1)
  })

  it('busca no catálogo guardado por código de barras, código ou nome sem acento', () => {
    const catalog = [line({ product_id: 'a', code: 'PAO', name: 'Pão francês', barcode: '7891000' }), line({ product_id: 'b', code: 'CAFE', name: 'Café torrado' }), line({ product_id: 'c', code: 'PAOQ', name: 'Pão de queijo' })]
    expect(searchCatalog(catalog, '7891000').map((p) => p.product_id)).toEqual(['a'])
    expect(searchCatalog(catalog, 'cafe').map((p) => p.product_id)).toEqual(['b'])
    expect(searchCatalog(catalog, 'pao').map((p) => p.product_id)).toEqual(['a'])
    expect(searchCatalog(catalog, 'pão d').map((p) => p.product_id)).toEqual(['c'])
  })
})
