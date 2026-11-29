import { escapeHtml } from '../../lib/print'
import type { PosBootstrap, PosReceipt } from './api'

export type Paper = 58 | 80

const money = (cents: number) => (cents / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const qty = (q: string) => Number(q).toLocaleString('pt-BR', { maximumFractionDigits: 3 })
const doc = (d: string | null | undefined) => {
  const n = (d ?? '').replace(/\D/g, '')
  if (n.length === 14) return `${n.slice(0, 2)}.${n.slice(2, 5)}.${n.slice(5, 8)}/${n.slice(8, 12)}-${n.slice(12)}`
  if (n.length === 11) return `${n.slice(0, 3)}.${n.slice(3, 6)}.${n.slice(6, 9)}-${n.slice(9)}`
  return n
}

/**
 * Cupom para impressora térmica (58 ou 80 mm): cabeçalho da empresa/filial, itens, totais, pagamentos e troco.
 * Sem nota fiscal emitida, sai como "documento sem valor fiscal"; com NFC-e, o DANFCE oficial é o da SEFAZ.
 */
export function thermalReceiptHtml(receipt: PosReceipt, boot: Pick<PosBootstrap, 'company' | 'branches'>, branchId: string, paper: Paper, operator?: string): string {
  const branch = boot.branches.find((b) => b.id === branchId)
  const a = branch?.address
  const address = [a?.street && `${a.street}${a?.number ? `, ${a.number}` : ''}`, a?.district, a?.city && `${a.city}${a?.state ? `/${a.state}` : ''}`].filter(Boolean).join(' - ')
  const when = new Date(receipt.invoiced_at ?? Date.now()).toLocaleString('pt-BR')
  const fiscal = receipt.document
  const items = receipt.items.map((i, n) => `
    <tr><td colspan="3">${n + 1} ${escapeHtml(i.description)}</td></tr>
    <tr><td class="r">${escapeHtml(qty(i.quantity))} x ${money(i.unit_price_cents)}</td><td></td><td class="r">${money(i.total_cents)}</td></tr>`).join('')
  const payments = receipt.payments.map((p) => `<tr><td colspan="2">${escapeHtml(p.method ?? p.type)}</td><td class="r">${money(p.amount_cents)}</td></tr>`).join('')

  return `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>Cupom ${receipt.number}</title><style>
    @page { size: ${paper}mm auto; margin: 2mm; }
    * { box-sizing: border-box; }
    body { margin: 0; width: ${paper - 4}mm; font: ${paper === 58 ? 10 : 12}px/1.35 'Courier New', monospace; color: #000; }
    h1 { font-size: 1.2em; margin: 0; text-align: center; }
    p { margin: 0; text-align: center; }
    hr { border: 0; border-top: 1px dashed #000; margin: 4px 0; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 0; }
    .r { text-align: right; white-space: nowrap; }
    .b { font-weight: bold; font-size: 1.15em; }
  </style></head><body>
    <h1>${escapeHtml(boot.company?.name ?? '')}</h1>
    ${boot.company?.legal_name && boot.company.legal_name !== boot.company.name ? `<p>${escapeHtml(boot.company.legal_name)}</p>` : ''}
    ${branch?.cnpj || boot.company?.document ? `<p>CNPJ ${escapeHtml(doc(branch?.cnpj ?? boot.company?.document))}</p>` : ''}
    ${address ? `<p>${escapeHtml(address)}</p>` : ''}
    <hr>
    <p>${fiscal ? `${fiscal.model === 55 ? 'NF-e' : 'NFC-e'} nº ${escapeHtml(fiscal.number)} — ${escapeHtml(fiscal.status_label)}` : 'DOCUMENTO SEM VALOR FISCAL'}</p>
    <p>Venda ${escapeHtml(receipt.number)} · ${escapeHtml(when)}</p>
    ${receipt.customer.document ? `<p>Cliente: ${escapeHtml(receipt.customer.name ?? '')} · ${escapeHtml(doc(receipt.customer.document))}</p>` : ''}
    <hr>
    <table>${items}</table>
    <hr>
    <table>
      ${receipt.discount_cents > 0 ? `<tr><td colspan="2">Desconto</td><td class="r">-${money(receipt.discount_cents)}</td></tr>` : ''}
      <tr class="b"><td colspan="2">TOTAL R$</td><td class="r">${money(receipt.total_cents)}</td></tr>
      ${payments}
      ${receipt.change_cents > 0 ? `<tr><td colspan="2">Troco</td><td class="r">${money(receipt.change_cents)}</td></tr>` : ''}
    </table>
    <hr>
    ${operator ? `<p>Operador: ${escapeHtml(operator)}</p>` : ''}
    <p>Obrigado pela preferência!</p>
  </body></html>`
}
