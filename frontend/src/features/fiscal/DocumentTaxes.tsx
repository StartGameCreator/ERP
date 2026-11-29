import { Badge } from '../../components/ui/Badge'
import { Section } from '../../components/ui/Section'
import { formatCents } from '../../lib/money'
import type { SalesItem, SalesFiscal } from '../trade/api'
import { TAX_NAMES } from './api'

const pct = (v: string) => `${Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 4 })}%`

/** Tributos do documento: situação, totais por tributo e, por item, CFOP, tributos e memória de cálculo. */
export function DocumentTaxes({ fiscal, items, subtotal, discount, total }: { fiscal: SalesFiscal; items: SalesItem[]; subtotal: number; discount: number; total: number }) {
  if (fiscal.status === 'none') return null
  const totals = Object.entries(fiscal.totals ?? {}).filter(([, v]) => v > 0)
  return (
    <Section title="Tributos" description={fiscal.frozen_at ? 'Congelados no faturamento: mudanças de regra não alteram este documento.' : 'Calculados ao salvar, pelas regras fiscais vigentes.'}>
      <div className="flex flex-col gap-4">
        <div className="flex flex-wrap items-center gap-2">
          <Badge tone={fiscal.status === 'ok' ? 'success' : 'danger'}>{fiscal.status === 'ok' ? 'Tributação completa' : 'Tributação incompleta'}</Badge>
          {fiscal.frozen_at && <Badge tone="neutral">Congelado</Badge>}
        </div>
        {(fiscal.messages?.errors.length ?? 0) > 0 && (
          <div role="alert" className="rounded-lg bg-danger-soft p-3 text-sm">
            <p className="mb-1 font-medium">Corrija antes de confirmar ou faturar</p>
            <ul className="list-disc pl-5">{fiscal.messages!.errors.map((e) => <li key={e}>{e}</li>)}</ul>
          </div>
        )}
        {(fiscal.messages?.warnings.length ?? 0) > 0 && (
          <div role="status" className="rounded-lg bg-warning-soft p-3 text-sm">
            <ul className="list-disc pl-5">{fiscal.messages!.warnings.map((w) => <li key={w}>{w}</li>)}</ul>
          </div>
        )}
        {totals.length > 0 && (
          <dl aria-label="Totais dos tributos" className="grid gap-3 sm:grid-cols-4">
            {totals.map(([tax, cents]) => (
              <div key={tax}><dt className="text-xs text-muted">{TAX_NAMES[tax] ?? tax}</dt><dd className="font-medium">{formatCents(cents)}</dd></div>
            ))}
          </dl>
        )}
        {fiscal.status === 'ok' && (
          <p className="text-sm">
            Produtos {formatCents(subtotal)} − desconto {formatCents(discount)} + ST/FCP-ST/IPI {formatCents(fiscal.taxes_added_cents)} = <strong data-testid="invoice-total">{formatCents(total)}</strong>
          </p>
        )}
        {fiscal.status === 'ok' && (fiscal.withheld_cents ?? 0) > 0 && (
          <p className="text-sm" data-testid="withheld">
            Retido pelo tomador (ISS e tributos federais) {formatCents(fiscal.withheld_cents!)} · <strong>a receber {formatCents(total - fiscal.withheld_cents!)}</strong>
          </p>
        )}
        <ul className="flex flex-col gap-3">
          {items.map((item, i) => (
            <li key={`${item.product_id}-${i}`} className="rounded-lg border border-line p-3 text-sm">
              <p className="font-medium">{item.description}{item.cfop && <span className="ml-2 text-muted">CFOP {item.cfop}</span>}</p>
              {(item.taxes?.length ?? 0) > 0 && (
                <table className="mt-2 w-full text-left text-xs">
                  <caption className="sr-only">Tributos de {item.description}</caption>
                  <thead className="text-muted"><tr><th scope="col">Tributo</th><th scope="col">CST</th><th scope="col">Base</th><th scope="col">Alíquota</th><th scope="col" className="text-right">Valor</th></tr></thead>
                  <tbody>
                    {item.taxes!.map((t) => (
                      <tr key={t.tax}><td>{TAX_NAMES[t.tax] ?? t.tax}</td><td>{t.code ?? '—'}</td><td>{formatCents(t.base_cents)}</td><td>{pct(t.rate)}</td><td className="text-right">{formatCents(t.amount_cents)}</td></tr>
                    ))}
                  </tbody>
                </table>
              )}
              {(item.tax_steps?.length ?? 0) > 0 && (
                <details className="mt-2">
                  <summary className="cursor-pointer text-xs text-muted">Memória de cálculo</summary>
                  <ol className="mt-1 list-decimal pl-5 text-xs">{item.tax_steps!.map((s) => <li key={s}>{s}</li>)}</ol>
                </details>
              )}
            </li>
          ))}
        </ul>
      </div>
    </Section>
  )
}
