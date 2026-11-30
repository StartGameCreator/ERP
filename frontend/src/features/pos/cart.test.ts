import { describe, expect, it } from 'vitest'
import type { PosLine } from './api'
import { addLine, cartTotal, normalizeQty, paymentSummary, splitMultiplier } from './cart'

const pao: PosLine = { product_id: 'p1', code: 'PAO', name: 'Pão', barcode: null, unit: 'KG', decimals: 3, unit_price_cents: 1590, quantity: '1', discount_cents: 0 }
const bolo: PosLine = { ...pao, product_id: 'p2', code: 'BOLO', name: 'Bolo', unit: 'UN', decimals: 0, unit_price_cents: 3000 }

describe('carrinho do PDV', () => {
  it('multiplicador antes do código', () => {
    expect(splitMultiplier('3*7891234')).toEqual({ quantity: '3', term: '7891234' })
    expect(splitMultiplier('0,5 x PAO')).toEqual({ quantity: '0.5', term: 'PAO' })
    expect(splitMultiplier('BOLO')).toEqual({ quantity: null, term: 'BOLO' })
  })

  it('mesmo produto soma na linha; etiqueta de balança é linha nova', () => {
    let cart = addLine([], bolo)
    cart = addLine(cart, bolo, '2')
    expect(cart).toHaveLength(1)
    expect(cart[0]!.quantity).toBe('3')

    const label = { ...pao, quantity: '0.201', discount_cents: 2, from_scale: true }
    cart = addLine(addLine(cart, label), label)
    expect(cart).toHaveLength(3)
    // 3 × 30,00 + 2 × (0,201 × 15,90 = 3,20 − 0,02)
    expect(cartTotal(cart)).toBe(9000 + 2 * (320 - 2))
  })

  it('quantidade respeita as casas da unidade', () => {
    expect(normalizeQty('1,2345', 3)).toBe('1.235')
    expect(normalizeQty('2.6', 0)).toBe('3')
    expect(normalizeQty('-1', 0)).toBe('0')
  })

  it('falta, troco e troco sem dinheiro', () => {
    expect(paymentSummary(6180, [{ type: 'pix', amount_cents: 4000 }])).toMatchObject({ remaining: 2180, change: 0 })
    expect(paymentSummary(6180, [{ type: 'pix', amount_cents: 4000 }, { type: 'cash', amount_cents: 3000 }])).toMatchObject({ remaining: 0, change: 820, changeWithoutCash: false })
    expect(paymentSummary(6180, [{ type: 'pix', amount_cents: 7000 }])).toMatchObject({ change: 820, changeWithoutCash: true })
  })
})
