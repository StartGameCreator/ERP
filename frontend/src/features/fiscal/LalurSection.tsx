import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Section } from '../../components/ui/Section'
import { toApiError } from '../../lib/api'
import { formatCents, parseMoney } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { addLalur, deleteLalur, listLalur } from './api'
import type { LalurEntry, LalurKind } from './api'

const APPLIES = [{ value: 'both', label: 'IRPJ e CSLL' }, { value: 'irpj', label: 'Só IRPJ (LALUR)' }, { value: 'csll', label: 'Só CSLL (LACS)' }]

/** Lançamentos do LALUR/LACS do ano do mês escolhido: lucro contábil, adições, exclusões e saldo inicial da parte B. */
export function LalurSection({ period, canManage }: { period: string; canManage: boolean }) {
  const client = useQueryClient()
  const year = period.slice(0, 4)
  const entries = useQuery({ queryKey: ['assessments', 'lalur', year], queryFn: () => listLalur(`${year}-01`, `${year}-12`) })
  const [d, setD] = useState({ period, kind: 'accounting_profit' as LalurKind, applies_to: 'both' as LalurEntry['applies_to'], description: '', amount: '', legal_basis: '' })
  const refresh = () => void client.invalidateQueries({ queryKey: ['assessments'] })
  const fail = (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
  const add = useMutation({
    mutationFn: () => {
      const negative = d.kind === 'accounting_profit' && d.amount.trim().startsWith('-')
      const cents = parseMoney(d.amount.replace('-', '')) ?? 0
      return addLalur({ period: d.period, kind: d.kind, applies_to: d.applies_to, description: d.description.trim(), amount_cents: negative ? -cents : cents, legal_basis: d.legal_basis.trim() || null })
    },
    onSuccess: () => { setD((s) => ({ ...s, description: '', amount: '', legal_basis: '' })); refresh(); toast.success('Lançamento incluído') },
    onError: fail,
  })
  const remove = useMutation({ mutationFn: deleteLalur, onSuccess: () => { refresh(); toast.success('Lançamento excluído') }, onError: fail })
  const kinds = entries.data?.kinds
  return (
    <Section title={`LALUR / LACS — ${year}`} description="Lucro contábil antes do IR/CSLL (negativo = prejuízo), adições e exclusões por mês, e o saldo de prejuízo fiscal / base negativa de anos anteriores. Lançado pelo contador.">
      <table className="mb-4 w-full text-left text-sm">
        <caption className="sr-only">Lançamentos do LALUR/LACS</caption>
        <thead className="text-xs text-muted"><tr><th scope="col">Mês</th><th scope="col">Tipo</th><th scope="col">Tributo</th><th scope="col">Descrição</th><th scope="col" className="text-right">Valor</th><th scope="col"><span className="sr-only">Excluir</span></th></tr></thead>
        <tbody>
          {(entries.data?.entries ?? []).map((e) => (
            <tr key={e.id} className="border-t border-line">
              <td>{e.period.split('-').reverse().join('/')}</td><td>{kinds?.[e.kind] ?? e.kind}</td><td>{APPLIES.find((a) => a.value === e.applies_to)?.label}</td>
              <td>{e.description}{e.legal_basis ? <span className="block text-xs text-muted">{e.legal_basis}</span> : null}</td>
              <td className="text-right">{formatCents(e.amount_cents)}</td>
              <td>{canManage && <Button size="sm" variant="ghost" aria-label={`Excluir ${e.description}`} onClick={() => remove.mutate(e.id)}><Trash2 className="size-4" aria-hidden="true" /></Button>}</td>
            </tr>
          ))}
          {entries.data?.entries.length === 0 && <tr><td colSpan={6} className="py-3 text-muted">Nenhum lançamento neste ano.</td></tr>}
        </tbody>
      </table>
      {canManage && kinds && (
        <form noValidate className="grid gap-3 sm:grid-cols-3 sm:items-end" onSubmit={(e) => { e.preventDefault(); add.mutate() }}>
          <TextField label="Mês" type="month" value={d.period} onChange={(e) => setD({ ...d, period: e.target.value })} />
          <SelectField label="Tipo" value={d.kind} onChange={(e) => setD({ ...d, kind: e.target.value as LalurKind })} options={Object.entries(kinds).map(([value, label]) => ({ value, label }))} />
          <SelectField label="Tributo" value={d.applies_to} onChange={(e) => setD({ ...d, applies_to: e.target.value as LalurEntry['applies_to'] })} options={APPLIES} />
          <TextField label="Descrição" value={d.description} onChange={(e) => setD({ ...d, description: e.target.value })} />
          <TextField label="Valor (R$)" inputMode="decimal" hint={d.kind === 'accounting_profit' ? 'Prejuízo: use sinal de menos' : undefined} value={d.amount} onChange={(e) => setD({ ...d, amount: e.target.value })} />
          <TextField label="Base legal (opcional)" value={d.legal_basis} onChange={(e) => setD({ ...d, legal_basis: e.target.value })} />
          <div><Button type="submit" variant="primary" disabled={!d.description.trim() || !d.amount.trim()} loading={add.isPending}>Lançar</Button></div>
        </form>
      )}
    </Section>
  )
}
