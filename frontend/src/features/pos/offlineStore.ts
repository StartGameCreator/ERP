/**
 * Armazenamento do caixa off-line (SEUPDV) no próprio aparelho: IndexedDB (sobrevive a fechar o navegador e cabe o
 * catálogo inteiro). Sem IndexedDB (ex.: testes), usa a memória. Sem bibliotecas: a API do navegador, embrulhada.
 */
export interface OfflineStore {
  get<T>(key: string): Promise<T | undefined>
  set<T>(key: string, value: T): Promise<void>
  remove(key: string): Promise<void>
}

const DB = 'erp-seupdv'
const STORE = 'kv'

function idbStore(): OfflineStore {
  let opening: Promise<IDBDatabase> | null = null
  const db = () => (opening ??= new Promise((resolve, reject) => {
    const req = indexedDB.open(DB, 1)
    req.onupgradeneeded = () => req.result.createObjectStore(STORE)
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => reject(req.error)
  }))
  const run = <T>(mode: IDBTransactionMode, op: (s: IDBObjectStore) => IDBRequest): Promise<T> =>
    db().then((d) => new Promise<T>((resolve, reject) => {
      const req = op(d.transaction(STORE, mode).objectStore(STORE))
      req.onsuccess = () => resolve(req.result as T)
      req.onerror = () => reject(req.error)
    }))
  return {
    get: (key) => run('readonly', (s) => s.get(key)),
    set: async (key, value) => { await run('readwrite', (s) => s.put(value, key)) },
    remove: async (key) => { await run('readwrite', (s) => s.delete(key)) },
  }
}

export function memoryStore(): OfflineStore {
  const map = new Map<string, unknown>()
  return {
    get: async <T>(key: string) => map.get(key) as T | undefined,
    set: async (key, value) => { map.set(key, structuredClone(value)) },
    remove: async (key) => { map.delete(key) },
  }
}

let current: OfflineStore | null = null
export const offlineStore = (): OfflineStore => (current ??= typeof indexedDB === 'undefined' ? memoryStore() : idbStore())
/** Troca o armazenamento (testes). */
export const setOfflineStore = (store: OfflineStore) => { current = store }
