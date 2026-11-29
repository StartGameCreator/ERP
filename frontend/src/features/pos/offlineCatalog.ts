import { posBootstrap, posCatalog } from './api'
import type { OfflineSale, PosBootstrap, PosLine, PosSaleInput } from './api'
import type { CartLine } from './cart'
import { offlineStore } from './offlineStore'

const fold = (s: string) => s.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()

/** Busca no catálogo guardado: código de barras/código exato primeiro; senão, parte do nome (até 20). */
export function searchCatalog(catalog: PosLine[], term: string): PosLine[] {
  const t = term.trim()
  if (!t) return []
  const exact = catalog.filter((p) => p.barcode === t || p.code.toLowerCase() === t.toLowerCase())
  if (exact.length) return exact
  const f = fold(t)
  return catalog.filter((p) => fold(p.name).includes(f)).slice(0, 20)
}

export interface OfflineData { boot: PosBootstrap | null; catalog: PosLine[]; catalogAt: string | null; fromCache: boolean }

/** Dados do caixa: do servidor (e guardados no aparelho) ou, sem rede, os guardados da última vez. */
export async function loadOfflineData(): Promise<OfflineData> {
  const store = offlineStore()
  try {
    const [boot, c] = await Promise.all([posBootstrap(), posCatalog()])
    await Promise.all([store.set('boot', boot), store.set('catalog', c.products), store.set('catalogAt', c.generated_at)])
    return { boot, catalog: c.products, catalogAt: c.generated_at, fromCache: false }
  } catch {
    const [boot, catalog, catalogAt] = await Promise.all([store.get<PosBootstrap>('boot'), store.get<PosLine[]>('catalog'), store.get<string>('catalogAt')])
    return { boot: boot ?? null, catalog: catalog ?? [], catalogAt: catalogAt ?? null, fromCache: true }
  }
}

const newRef = () => (typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2, 12)}`)

/** Monta a venda com o código do aparelho (client_ref) e a hora em que aconteceu. */
export function buildSale(branchId: string, sessionId: string | null, cart: CartLine[], p: Pick<PosSaleInput, 'payments' | 'customer_document' | 'customer_name'>): OfflineSale {
  return {
    client_ref: newRef(), sold_at: new Date().toISOString(), branch_id: branchId, cash_session_id: sessionId,
    customer_document: p.customer_document, customer_name: p.customer_name,
    items: cart.map((l) => ({ product_id: l.product_id, quantity: l.quantity, discount_cents: l.discount_cents })),
    payments: p.payments.map(({ payment_method_id, amount_cents }) => ({ payment_method_id, amount_cents })),
  }
}
