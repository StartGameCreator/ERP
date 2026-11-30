/** Valores em centavos ↔ texto em reais (pt-BR). */
const brl = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' })

export const formatCents = (cents: number): string => brl.format(cents / 100)

/** "99,90" | "1.299,00" | "99" → centavos; vazio → null; inválido → NaN. */
export function parseMoney(value: string): number | null {
  const clean = value.trim().replace(/^R\$\s*/, '')
  if (clean === '') return null
  if (!/^\d{1,3}(\.\d{3})*(,\d{1,2})?$|^\d+(,\d{1,2})?$/.test(clean)) return Number.NaN
  return Math.round(Number(clean.replace(/\./g, '').replace(',', '.')) * 100)
}

export const centsToField = (cents: number | null | undefined): string =>
  cents === null || cents === undefined ? '' : (cents / 100).toFixed(2).replace('.', ',')
