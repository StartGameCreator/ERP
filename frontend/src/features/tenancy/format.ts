/** Limite contratado: vazio = sem limite. */
export const limitLabel = (limit: number | null): string => (limit === null ? 'Sem limite' : String(limit))

/** Converte o campo de limite do formulário ("" = sem limite). */
export const parseLimit = (value: string): number | null => (value.trim() === '' ? null : Number(value))

export const limitField = (value: number | null): string => (value === null ? '' : String(value))

/** Campo de limite: vazio ou inteiro >= 0. */
export const LIMIT_PATTERN = /^\d*$/
