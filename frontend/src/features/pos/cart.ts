import type { PosLine } from './api'

/** Linha do carrinho: produto + quantidade (texto, aceita vírgula) + desconto em centavos. */
export interface CartLine extends PosLine {
  key: string
}

let seq = 0
const nextKey = () => `l${++seq}`

/** "3*789…" ou "0,5*PAO": multiplicador antes do código, como nos PDVs tradicionais. */
export function splitMultiplier(input: string): { quantity: string | null; term: string } {
  const match = /^\s*(\d+(?:[.,]\d+)?)\s*[*xX]\s*(.+)$/.exec(input)
  return match ? { quantity: match[1]!.replace(',', '.'), term: match[2]!.trim() } : { quantity: null, term: input.trim() }
}

export const parseQty = (value: string) => Number(value.replace(',', '.'))

/** Normaliza a quantidade às casas da unidade (UN inteira, KG com 3). */
export function normalizeQty(value: string, decimals: number): string {
  const n = parseQty(value)
  if (!Number.isFinite(n) || n <= 0) return '0'
  // Arredonda pela notação decimal ("1.2345e3"), evitando o erro binário de toFixed (1.2345 → 1.234).
  const rounded = Number(`${Math.round(Number(`${n}e${decimals}`))}e-${decimals}`)
  return decimals === 0 ? String(rounded) : rounded.toFixed(decimals)
}

export function lineGross(l: Pick<PosLine, 'quantity' | 'unit_price_cents'>): number {
  return Math.round(parseQty(l.quantity) * l.unit_price_cents)
}

export const lineTotal = (l: Pick<PosLine, 'quantity' | 'unit_price_cents' | 'discount_cents'>) => Math.max(0, lineGross(l) - l.discount_cents)

/**
 * Adiciona ao carrinho. O mesmo produto (lido de novo) soma na linha existente; etiqueta de balança é sempre uma
 * linha nova (cada etiqueta tem o seu peso e preço).
 */
export function addLine(cart: CartLine[], line: PosLine, quantity?: string | null): CartLine[] {
  const qty = normalizeQty(quantity ?? line.quantity, line.decimals)
  if (!line.from_scale && line.discount_cents === 0) {
    const existing = cart.find((l) => l.product_id === line.product_id && !l.from_scale && l.discount_cents === 0)
    if (existing) {
      return cart.map((l) => (l === existing ? { ...l, quantity: normalizeQty(String(parseQty(l.quantity) + parseQty(qty)), l.decimals) } : l))
    }
  }
  return [...cart, { ...line, quantity: line.from_scale ? line.quantity : qty, key: nextKey() }]
}

export const cartTotal = (cart: CartLine[]) => cart.reduce((sum, l) => sum + lineTotal(l), 0)

/** Pagamentos lançados: quanto falta e quanto de troco (troco só sai do dinheiro). */
export function paymentSummary(total: number, payments: Array<{ type: string; amount_cents: number }>) {
  const paid = payments.reduce((s, p) => s + p.amount_cents, 0)
  const cash = payments.filter((p) => p.type === 'cash').reduce((s, p) => s + p.amount_cents, 0)
  const change = Math.max(0, paid - total)
  return { paid, remaining: Math.max(0, total - paid), change, changeWithoutCash: change > cash }
}
