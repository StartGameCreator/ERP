import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Landmark, Wallet } from 'lucide-react'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { AccountFormModal, CloseCashModal, EntryModal, TransferModal } from '../../features/finance/AccountModals'
import { ACCOUNT_TYPES, getStatement, listAccounts, openCash, today } from '../../features/finance/api'
import type { Account, Entry } from '../../features/finance/api'
import { toApiError } from '../../lib/api'
import { cn } from '../../lib/cn'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const firstOfMonth = () => `${today().slice(0, 8)}01`
const entryColumns: Column<Entry>[] = [
  { key: 'date', header: 'Data', render: (e) => new Date(`${e.entry_date}T12:00:00`).toLocaleDateString('pt-BR') },
  { key: 'description', header: 'Descrição', render: (e) => <span>{e.description}{e.category && <span className="ml-1 text-xs text-muted">· {e.category}</span>}</span> },
  { key: 'value', header: 'Valor', render: (e) => <span className={e.direction === 'in' ? 'text-success' : 'text-danger'}>{e.direction === 'in' ? '+' : '−'}{formatCents(e.amount_cents)}</span> },
  { key: 'rec', header: 'Conciliado', render: (e) => (e.reconciled ? <Badge tone="success">Sim</Badge> : '—') },
]

/** Contas financeiras, caixa (abrir/fechar), transferências, lançamentos e extrato. */
export default function AccountsPage() {
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'finance.manage')
  const canOperate = canManage || can(user, 'cash.operate')
  const canView = can(user, 'finance.view')
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: listAccounts })
  const [selected, setSelected] = useState<string | null>(null)
  const [from, setFrom] = useState(firstOfMonth())
  const [to, setTo] = useState(today())
  const [editing, setEditing] = useState<Account | null | 'new'>(null)
  const [entryFor, setEntryFor] = useState<Account | null>(null)
  const [transferring, setTransferring] = useState(false)
  const [closing, setClosing] = useState<string | null>(null)
  const list = (accounts.data ?? []).filter((a) => canView || a.type === 'cash')
  const current = list.find((a) => a.id === selected) ?? null
  const statement = useQuery({ queryKey: ['finance', 'statement', current?.id, from, to], queryFn: () => getStatement(current!.id, from, to), enabled: canView && current !== null })

  const open = useMutation({
    mutationFn: openCash,
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      toast.success('Caixa aberto')
    },
    onError: (e: unknown) => toast.error('Não foi possível abrir', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })
  const total = list.filter((a) => a.active).reduce((s, a) => s + a.balance_cents, 0)

  return (
    <>
      <PageHeader
        title={canView ? 'Contas e caixa' : 'Caixa'}
        description="Saldo de cada conta = saldo inicial + lançamentos. Contas do tipo caixa só movimentam com o caixa aberto."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Financeiro' }, { label: canView ? 'Contas e caixa' : 'Caixa' }]}
        actions={canManage && (
          <div className="flex gap-2">
            <Button onClick={() => setTransferring(true)}>Transferência</Button>
            <Button variant="primary" onClick={() => setEditing('new')}>Nova conta</Button>
          </div>
        )}
      />
      {canView && accounts.data && <p className="mb-4 text-sm">Saldo total das contas ativas: <strong data-testid="accounts-total">{formatCents(total)}</strong></p>}
      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-label="Contas">
        {list.map((a) => (
          <section key={a.id} aria-label={a.name} className={cn('flex flex-col gap-3 rounded-card border bg-surface p-4 shadow-card', current?.id === a.id ? 'border-accent' : 'border-line', !a.active && 'opacity-60')}>
            <div className="flex items-start justify-between gap-2">
              <div className="flex items-center gap-2">
                {a.type === 'cash' ? <Wallet className="size-5 text-muted" aria-hidden="true" /> : <Landmark className="size-5 text-muted" aria-hidden="true" />}
                <div><div className="font-medium">{a.name}</div><div className="text-xs text-muted">{ACCOUNT_TYPES[a.type]}{a.agency && ` · ag. ${a.agency} c/c ${a.number}`}</div></div>
              </div>
              {a.type === 'cash' && <Badge tone={a.open_session_id ? 'success' : 'neutral'}>{a.open_session_id ? 'Aberto' : 'Fechado'}</Badge>}
            </div>
            {canView && <div className={cn('text-2xl font-semibold', a.balance_cents < 0 && 'text-danger')}>{formatCents(a.balance_cents)}</div>}
            <div className="flex flex-wrap gap-2">
              {a.type === 'cash' && canOperate && (a.open_session_id
                ? <Button size="sm" onClick={() => setClosing(a.open_session_id)} aria-label={`Fechar caixa ${a.name}`}>Fechar caixa</Button>
                : <Button size="sm" variant="primary" loading={open.isPending} onClick={() => open.mutate(a.id)} aria-label={`Abrir caixa ${a.name}`}>Abrir caixa</Button>)}
              {canView && <Button size="sm" variant="ghost" onClick={() => setSelected(a.id)} aria-label={`Extrato de ${a.name}`}>Extrato</Button>}
              {canManage && <Button size="sm" variant="ghost" onClick={() => setEntryFor(a)} aria-label={`Lançar em ${a.name}`}>Lançar</Button>}
              {canManage && <Button size="sm" variant="ghost" onClick={() => setEditing(a)} aria-label={`Editar ${a.name}`}>Editar</Button>}
            </div>
          </section>
        ))}
      </div>
      {canView && current && (
        <Section title={`Extrato — ${current.name}`}>
          <div className="mb-4 flex flex-wrap items-end gap-3">
            <div className="w-44"><TextField label="De" type="date" value={from} onChange={(e) => setFrom(e.target.value)} /></div>
            <div className="w-44"><TextField label="Até" type="date" value={to} onChange={(e) => setTo(e.target.value)} /></div>
            {statement.data && <p className="text-sm">Saldo anterior: <strong>{formatCents(statement.data.previous)}</strong> · Saldo atual: <strong>{formatCents(statement.data.balance)}</strong></p>}
          </div>
          <DataTable caption={`Extrato de ${current.name}`} columns={entryColumns} rows={statement.data?.rows} getRowKey={(e) => e.id} loading={statement.isPending} emptyTitle="Nenhum lançamento no período" />
        </Section>
      )}
      <AccountFormModal account={editing} onClose={() => setEditing(null)} />
      <EntryModal account={entryFor} onClose={() => setEntryFor(null)} />
      <TransferModal accounts={list} open={transferring} onClose={() => setTransferring(false)} />
      <CloseCashModal sessionId={closing} onClose={() => setClosing(null)} />
    </>
  )
}
