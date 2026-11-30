import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { EmptyState } from '../../components/ui/States'
import { ignoreLine, importStatement, lineCandidates, lineEntry, listAccounts, listCategories, listStatementLines, matchLine, unmatchLine } from '../../features/finance/api'
import type { StatementLine } from '../../features/finance/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR')

function MatchModal({ line, onClose }: { line: StatementLine; onClose: () => void }) {
  const client = useQueryClient()
  const candidates = useQuery({ queryKey: ['finance', 'candidates', line.id], queryFn: () => lineCandidates(line.id) })
  const match = useMutation({
    mutationFn: (entryId: string) => matchLine(line.id, entryId),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['finance'] }); toast.success('Linha conciliada'); onClose() },
    onError: (e: unknown) => toast.error('Não foi possível parear', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })
  return (
    <Modal open onClose={onClose} title="Parear com lançamento" footer={<Button onClick={onClose}>Fechar</Button>}>
      <p className="mb-3 text-sm">{date(line.posted_at)} · {line.memo} · <strong>{formatCents(line.amount_cents)}</strong></p>
      {candidates.data?.length === 0 && <p className="text-sm text-muted">Nenhum lançamento com o mesmo valor e sentido em até 3 dias. Use “Lançar” se o movimento só existe no banco.</p>}
      <ul className="flex flex-col divide-y divide-line" aria-label="Lançamentos compatíveis">
        {candidates.data?.map((e) => (
          <li key={e.id} className="flex items-center justify-between gap-3 py-2 text-sm">
            <span>{date(e.entry_date)} · {e.description}</span>
            <Button size="sm" variant="primary" loading={match.isPending} onClick={() => match.mutate(e.id)} aria-label={`Parear com ${e.description}`}>Parear</Button>
          </li>
        ))}
      </ul>
    </Modal>
  )
}

function EntryFromLineModal({ line, onClose }: { line: StatementLine; onClose: () => void }) {
  const client = useQueryClient()
  const formId = useId()
  const categories = useQuery({ queryKey: ['finance', 'categories'], queryFn: listCategories })
  const [categoryId, setCategoryId] = useState('')
  const [description, setDescription] = useState(line.memo ?? '')
  const create = useMutation({
    mutationFn: () => lineEntry(line.id, categoryId, description.trim()),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['finance'] }); toast.success('Lançado e conciliado'); onClose() },
    onError: (e: unknown) => toast.error('Não foi possível lançar', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })
  const type = line.amount_cents >= 0 ? 'income' : 'expense'
  return (
    <Modal open onClose={onClose} title="Lançar a partir do extrato" size="sm" footer={<><Button onClick={onClose}>Cancelar</Button><Button type="submit" form={formId} variant="primary" disabled={!categoryId || !description.trim()} loading={create.isPending}>Lançar</Button></>}>
      <form id={formId} noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); create.mutate() }}>
        <p className="text-sm">{date(line.posted_at)} · <strong>{formatCents(line.amount_cents)}</strong></p>
        <SelectField label="Categoria" value={categoryId} onChange={(e) => setCategoryId(e.target.value)} options={[{ value: '', label: 'Selecione' }, ...(categories.data ?? []).filter((c) => c.type === type && c.active).map((c) => ({ value: c.id, label: c.name }))]} />
        <TextField label="Descrição" value={description} maxLength={200} onChange={(e) => setDescription(e.target.value)} />
      </form>
    </Modal>
  )
}

/** Conciliação: importa o OFX, pareia sozinho o que é inequívoco e deixa o resto para decisão. */
export default function ReconciliationPage() {
  const client = useQueryClient()
  const canManage = can(useAuthStore((s) => s.user), 'finance.manage')
  const inputId = useId()
  const accounts = useQuery({ queryKey: ['finance', 'accounts'], queryFn: listAccounts })
  const banks = (accounts.data ?? []).filter((a) => a.type !== 'cash' && a.active)
  const [accountId, setAccountId] = useState('')
  const [status, setStatus] = useState('unmatched')
  const [matching, setMatching] = useState<StatementLine | null>(null)
  const [creating, setCreating] = useState<StatementLine | null>(null)
  const account = accountId || banks[0]?.id || ''
  const lines = useQuery({ queryKey: ['finance', 'lines', account, status], queryFn: () => listStatementLines(account, status), enabled: account !== '' })

  const upload = useMutation({
    mutationFn: (file: File) => importStatement(account, file),
    onSuccess: (r) => {
      void client.invalidateQueries({ queryKey: ['finance'] })
      toast.success('Extrato importado', `${r.imported} linha(s) novas, ${r.matched} conciliada(s) automaticamente${r.duplicates ? `, ${r.duplicates} já importada(s)` : ''}.`)
    },
    onError: (e: unknown) => toast.error('Extrato recusado', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })
  const act = useMutation({
    mutationFn: ({ line, action }: { line: StatementLine; action: 'unmatch' | 'ignore' }) => (action === 'unmatch' ? unmatchLine(line.id) : ignoreLine(line.id)),
    onSuccess: () => void client.invalidateQueries({ queryKey: ['finance'] }),
    onError: (e: unknown) => toast.error('Não foi possível concluir', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })

  const columns: Column<StatementLine>[] = [
    { key: 'date', header: 'Data', render: (l) => date(l.posted_at) },
    { key: 'memo', header: 'Histórico do banco', render: (l) => l.memo ?? '—' },
    { key: 'amount', header: 'Valor', render: (l) => <span className={l.amount_cents >= 0 ? 'text-success' : 'text-danger'}>{formatCents(l.amount_cents)}</span> },
    { key: 'entry', header: 'Lançamento no sistema', render: (l) => l.entry?.description ?? '—' },
    { key: 'status', header: 'Situação', render: (l) => <StatusBadge status={l.status} /> },
    {
      key: 'actions',
      header: 'Ações',
      render: (l) => !canManage ? null : l.status === 'unmatched' ? (
        <div className="flex gap-1">
          <Button size="sm" variant="primary" onClick={() => setMatching(l)} aria-label={`Parear linha ${l.memo}`}>Parear</Button>
          <Button size="sm" onClick={() => setCreating(l)} aria-label={`Lançar linha ${l.memo}`}>Lançar</Button>
          <Button size="sm" variant="ghost" onClick={() => act.mutate({ line: l, action: 'ignore' })} aria-label={`Ignorar linha ${l.memo}`}>Ignorar</Button>
        </div>
      ) : l.status === 'matched' ? (
        <Button size="sm" variant="ghost" onClick={() => act.mutate({ line: l, action: 'unmatch' })} aria-label={`Desfazer pareamento ${l.memo}`}>Desfazer</Button>
      ) : null,
    },
  ]

  return (
    <>
      <PageHeader title="Conciliação bancária" description="Importe o extrato OFX do banco: o que bater (mesmo valor e sentido, até 3 dias) é conciliado sozinho." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Financeiro' }, { label: 'Conciliação' }]} />
      {accounts.isSuccess && banks.length === 0 ? (
        <EmptyState title="Nenhuma conta bancária" description="Cadastre uma conta do tipo Banco ou Carteira digital em Contas e caixa." />
      ) : (
        <>
          <div className="mb-4 flex flex-wrap items-end gap-3">
            <div className="w-60"><SelectField label="Conta" value={account} onChange={(e) => setAccountId(e.target.value)} options={banks.map((a) => ({ value: a.id, label: a.name }))} /></div>
            <div className="w-44"><SelectField label="Situação" value={status} onChange={(e) => setStatus(e.target.value)} options={[{ value: 'unmatched', label: 'Pendentes' }, { value: 'matched', label: 'Conciliadas' }, { value: 'ignored', label: 'Ignoradas' }, { value: '', label: 'Todas' }]} /></div>
            {canManage && (
              <div className="flex flex-col gap-1.5">
                <label htmlFor={inputId} className="text-sm font-medium">Importar extrato (.ofx)</label>
                <input id={inputId} type="file" accept=".ofx,application/x-ofx" disabled={!account || upload.isPending}
                  onChange={(e) => { const f = e.target.files?.[0]; if (f) upload.mutate(f); e.target.value = '' }}
                  className="text-sm file:mr-3 file:h-9 file:cursor-pointer file:rounded-ctl file:border file:border-line file:bg-surface file:px-3 file:text-sm" />
              </div>
            )}
          </div>
          <DataTable caption="Linhas do extrato" columns={columns} rows={lines.data} getRowKey={(l) => l.id} loading={lines.isPending && account !== ''} emptyTitle="Nada aqui" emptyDescription="Importe um extrato OFX para começar." />
        </>
      )}
      {matching && <MatchModal line={matching} onClose={() => setMatching(null)} />}
      {creating && <EntryFromLineModal line={creating} onClose={() => setCreating(null)} />}
    </>
  )
}
