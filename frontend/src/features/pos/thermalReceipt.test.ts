import { describe, expect, it } from 'vitest'
import type { PosReceipt } from './api'
import { thermalReceiptHtml } from './thermalReceipt'

const receipt: PosReceipt = {
  id: 'o1', number: 41, invoiced_at: '2026-12-07T13:00:00Z', customer: { name: 'Ana <b>', document: '52998224725' },
  items: [{ description: 'Pão <script>', quantity: '0.350', unit_price_cents: 1590, total_cents: 557 }, { description: 'Bolo', quantity: '2.000', unit_price_cents: 3000, total_cents: 6000 }],
  subtotal_cents: 6557, discount_cents: 57, taxes_added_cents: 0, total_cents: 6500, payments: [{ method: 'Dinheiro', type: 'cash', amount_cents: 7000, change_cents: 500 }],
  change_cents: 500, document: null, document_error: null,
}
const boot = { company: { name: 'Padaria Sol', legal_name: 'Sol Panificadora LTDA', document: '11222333000181' },
  branches: [{ id: 'b1', name: 'Matriz', uf: 'GO', nfce_ready: false, cnpj: '11222333000181', address: { street: 'Rua A', number: '10', district: 'Centro', city: 'Goiânia', state: 'GO' } }] }

describe('cupom térmico', () => {
  it('monta o cupom sem valor fiscal com itens, totais, troco e dados escapados', () => {
    const html = thermalReceiptHtml(receipt, boot, 'b1', 58, 'Caixa 1')
    expect(html).toContain('size: 58mm auto')
    expect(html).toContain('DOCUMENTO SEM VALOR FISCAL')
    expect(html).toContain('CNPJ 11.222.333/0001-81')
    expect(html).toContain('Rua A, 10 - Centro - Goiânia/GO')
    expect(html).toContain('1 Pão &lt;script&gt;')
    expect(html).toContain('0,35 x 15,90')
    expect(html).toContain('-0,57')
    expect(html).toMatch(/TOTAL R\$<\/td><td class="r">65,00/)
    expect(html).toMatch(/Troco<\/td><td class="r">5,00/)
    expect(html).toContain('Ana &lt;b&gt; · 529.982.247-25')
    expect(html).not.toContain('<script>')
  })

  it('com NFC-e mostra o número e a situação da nota', () => {
    const html = thermalReceiptHtml({ ...receipt, document: { id: 'd', model: 65, number: 9, status: 'authorized', status_label: 'Autorizada' } as never }, boot, 'b1', 80)
    expect(html).toContain('NFC-e nº 9 — Autorizada')
    expect(html).toContain('size: 80mm auto')
  })
})
