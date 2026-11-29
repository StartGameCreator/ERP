import { toApiError } from '../../lib/api'
import { posSync } from './api'
import type { OfflineSale } from './api'
import { offlineStore } from './offlineStore'

/** Venda guardada no aparelho, aguardando envio; recusadas ficam com o motivo para conferência. */
export interface QueuedSale { sale: OfflineSale; total_cents: number; error?: string; rejected_at?: string }

const QUEUE = 'queue'
const REJECTED = 'rejected'

export const pendingSales = async (): Promise<QueuedSale[]> => (await offlineStore().get<QueuedSale[]>(QUEUE)) ?? []
export const rejectedSales = async (): Promise<QueuedSale[]> => (await offlineStore().get<QueuedSale[]>(REJECTED)) ?? []

export async function enqueue(item: QueuedSale): Promise<void> {
  const list = await pendingSales()
  await offlineStore().set(QUEUE, [...list.filter((q) => q.sale.client_ref !== item.sale.client_ref), item])
}

/** Tira uma recusada da lista (depois de conferida e resolvida no sistema). */
export async function discardRejected(clientRef: string): Promise<void> {
  await offlineStore().set(REJECTED, (await rejectedSales()).filter((r) => r.sale.client_ref !== clientRef))
}

/** Devolve uma recusada à fila (ex.: depois de abrir o caixa ou acertar o estoque). */
export async function retryRejected(clientRef: string): Promise<void> {
  const rejected = await rejectedSales()
  const item = rejected.find((r) => r.sale.client_ref === clientRef)
  if (!item) return
  await offlineStore().set(REJECTED, rejected.filter((r) => r.sale.client_ref !== clientRef))
  await enqueue({ sale: item.sale, total_cents: item.total_cents })
}

let running: Promise<{ sent: number; rejected: number }> | null = null

/**
 * Envia a fila em lotes de 50. Criadas e já existentes saem da fila; recusadas vão para a conferência. Sem rede, nada
 * muda (tenta de novo depois). Duas chamadas ao mesmo tempo compartilham o mesmo envio.
 */
export function syncNow(): Promise<{ sent: number; rejected: number }> {
  running ??= (async () => {
    let sent = 0
    let rejected = 0
    try {
      for (;;) {
        const queue = await pendingSales()
        if (queue.length === 0) break
        const batch = queue.slice(0, 50)
        let results
        try {
          results = (await posSync(batch.map((q) => q.sale))).results
        } catch (e) {
          if (toApiError(e).code === 'NETWORK_ERROR' || toApiError(e).status >= 500) break
          throw e
        }
        const byRef = new Map(results.map((r) => [r.client_ref, r]))
        const done = new Set<string>()
        const newlyRejected: QueuedSale[] = []
        for (const q of batch) {
          const r = byRef.get(q.sale.client_ref)
          if (!r) continue
          done.add(q.sale.client_ref)
          if (r.status === 'rejected') {
            newlyRejected.push({ ...q, error: r.error, rejected_at: new Date().toISOString() })
            rejected++
          } else sent++
        }
        if (newlyRejected.length) await offlineStore().set(REJECTED, [...(await rejectedSales()), ...newlyRejected])
        await offlineStore().set(QUEUE, (await pendingSales()).filter((q) => !done.has(q.sale.client_ref)))
        if (done.size === 0) break
      }
    } finally {
      running = null
    }
    return { sent, rejected }
  })()
  return running
}
