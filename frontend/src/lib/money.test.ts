import { describe, expect, it } from 'vitest'
import { centsToField, formatCents, parseMoney } from './money'

describe('dinheiro em reais', () => {
  it('converte o que a pessoa digita em centavos', () => {
    expect(parseMoney('99,90')).toBe(9990)
    expect(parseMoney('1.299,00')).toBe(129900)
    expect(parseMoney('R$ 49')).toBe(4900)
    expect(parseMoney('')).toBeNull()
    expect(parseMoney('9,999')).toBeNaN()
    expect(parseMoney('abc')).toBeNaN()
  })

  it('formata centavos para exibição e para o campo', () => {
    expect(formatCents(129900).replace(/\s/g, ' ')).toBe('R$ 1.299,00')
    expect(centsToField(9990)).toBe('99,90')
    expect(centsToField(null)).toBe('')
  })
})
