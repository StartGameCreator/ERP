import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { ConfirmationDialog } from '../../components/ui/ConfirmationDialog'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { SearchInput } from '../../components/ui/SearchInput'
import { anonymizePerson, deletePerson, downloadPrivacyReport, listPeople, ROLE_LABELS } from '../../features/masterdata/api'
import type { Person } from '../../features/masterdata/api'
import { ImportModal } from '../../features/masterdata/ImportModal'
import { PersonFormModal } from '../../features/masterdata/PersonFormModal'
import { toApiError } from '../../lib/api'
import { formatDocument } from '../../lib/br'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

export default function PeoplePage() {
  const client = useQueryClient()
  const canManage = can(useAuthStore((s) => s.user), 'people.manage')
  const [q, setQ] = useState('')
  const [role, setRole] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Person | null>(null)
  const [creating, setCreating] = useState(false)
  const [importing, setImporting] = useState(false)
  const [anonymizing, setAnonymizing] = useState<Person | null>(null)
  const [reason, setReason] = useState('')
  const anonymize = useMutation({
    mutationFn: (p: Person) => anonymizePerson(p.id, reason.trim()),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['people'] }); setAnonymizing(null); toast.success('Titular anonimizado') },
    onError: (e: unknown) => toast.error('Não foi possível anonimizar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  const [removing, setRemoving] = useState<Person | null>(null)
  const search = useDebounced(q)
  const query = useQuery({ queryKey: ['people', { search, role, page }], queryFn: () => listPeople({ q: search, role, page }) })
  const pagination = query.data?.pagination

  const remove = useMutation({
    mutationFn: (p: Person) => deletePerson(p.id),
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['people'] })
      toast.success('Cadastro excluído')
      setRemoving(null)
    },
    onError: (e: unknown) => toast.error('Não foi possível excluir', toApiError(e).message),
  })

  const columns: Column<Person>[] = [
    {
      key: 'name',
      header: 'Nome',
      render: (p) => (
        <div>
          <div className="font-medium">{p.trade_name || p.name}</div>
          {p.trade_name && <div className="text-xs text-muted">{p.name}</div>}
        </div>
      ),
    },
    { key: 'doc', header: 'CPF/CNPJ', render: (p) => formatDocument(p.document) },
    { key: 'roles', header: 'Papéis', render: (p) => <div className="flex flex-wrap gap-1">{p.roles.map((r) => <Badge key={r}>{ROLE_LABELS[r]}</Badge>)}</div> },
    { key: 'city', header: 'Cidade/UF', render: (p) => [p.city, p.state].filter(Boolean).join(' / ') || '—' },
    { key: 'contact', header: 'Contato', render: (p) => p.phone || p.email || '—' },
    {
      key: 'actions',
      header: 'Ações',
      render: (p) =>
        canManage ? (
          <div className="flex gap-2">
            <Button size="sm" onClick={() => setEditing(p)} aria-label={`Editar ${p.name}`}>Editar</Button>
            <Button size="sm" variant="ghost" onClick={() => setRemoving(p)} aria-label={`Excluir ${p.name}`}>Excluir</Button>
            <Button size="sm" variant="ghost" onClick={() => void downloadPrivacyReport(p).catch((e: unknown) => toast.error('Não foi possível gerar o relatório', toApiError(e).message))}
              aria-label={`Relatório LGPD de ${p.name}`}>LGPD</Button>
            {p.kind === 'individual' && <Button size="sm" variant="ghost" onClick={() => { setAnonymizing(p); setReason('') }} aria-label={`Anonimizar ${p.name}`}>Anonimizar</Button>}
          </div>
        ) : null,
    },
  ]

  return (
    <>
      <PageHeader
        title="Pessoas"
        description="Clientes, fornecedores e transportadoras da empresa (cadastro único)."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cadastros' }, { label: 'Pessoas' }]}
        actions={
          canManage && (
            <div className="flex gap-2">
              <Button onClick={() => setImporting(true)}>Importar CSV</Button>
              <Button variant="primary" onClick={() => setCreating(true)}>Nova pessoa</Button>
            </div>
          )
        }
      />
      <div className="mb-4 grid max-w-2xl gap-3 sm:grid-cols-[1fr_12rem] sm:items-end">
        <SearchInput label="Pesquisar pessoa" placeholder="Nome, e-mail ou CPF/CNPJ…" value={q} onChange={(v) => { setQ(v); setPage(1) }} />
        <SelectField
          label="Papel"
          value={role}
          onChange={(e) => { setRole(e.target.value); setPage(1) }}
          options={[{ value: '', label: 'Todos' }, ...Object.entries(ROLE_LABELS).map(([value, label]) => ({ value, label: `${label}s` }))]}
        />
      </div>
      <DataTable
        caption="Pessoas"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(p) => p.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhuma pessoa cadastrada"
        emptyDescription="Cadastre uma a uma ou importe uma planilha CSV."
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <PersonFormModal open={creating || editing !== null} person={editing} onClose={() => { setCreating(false); setEditing(null) }} />
      <ImportModal entity="people" open={importing} onClose={() => setImporting(false)} />
      <ConfirmationDialog
        open={removing !== null}
        title="Excluir cadastro"
        description={`O cadastro de ${removing?.name ?? ''} será excluído.`}
        confirmLabel="Excluir"
        danger
        loading={remove.isPending}
        onConfirm={() => removing && remove.mutate(removing)}
        onCancel={() => setRemoving(null)}
      />
      <ConfirmationDialog
        open={anonymizing !== null}
        title="Anonimizar titular (LGPD)"
        description={`Os dados pessoais de ${anonymizing?.name ?? ''} (nome, documento, contato e endereço) serão apagados, inclusive do histórico da auditoria. Vendas, títulos e notas fiscais continuam (obrigação legal). Não dá para desfazer.`}
        confirmLabel="Anonimizar"
        danger
        loading={anonymize.isPending}
        confirmDisabled={reason.trim().length < 5}
        onConfirm={() => anonymizing && anonymize.mutate(anonymizing)}
        onCancel={() => setAnonymizing(null)}
      >
        <TextField label="Motivo (ex.: pedido do titular em 29/11)" value={reason} onChange={(e) => setReason(e.target.value)} />
      </ConfirmationDialog>
    </>
  )
}
