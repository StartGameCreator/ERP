import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../components/ui/Button'
import { DataTable } from '../components/ui/DataTable'
import type { Column } from '../components/ui/DataTable'
import { FilterPanel } from '../components/ui/FilterPanel'
import { TextField } from '../components/ui/FormField'
import { PageHeader } from '../components/ui/PageHeader'
import { SearchInput } from '../components/ui/SearchInput'
import { listAuditLogs } from '../features/audit/api'
import type { AuditFilters, AuditLogRow } from '../features/audit/api'
import { toApiError } from '../lib/api'

const columns: Column<AuditLogRow>[] = [
  { key: 'when', header: 'Data', render: (r) => new Date(r.occurred_at).toLocaleString('pt-BR') },
  { key: 'event', header: 'Evento', render: (r) => <code className="text-xs">{r.event}</code> },
  { key: 'user', header: 'Usuário', render: (r) => (r.user_id ? r.user_id.slice(0, 8) : '—') },
  { key: 'ip', header: 'IP', render: (r) => r.ip_address ?? '—' },
  { key: 'req', header: 'Requisição', render: (r) => (r.request_id ? r.request_id.slice(0, 8) : '—') },
]

/** Tabela de auditoria ligada à API real (reutilizada no dashboard). */
export function AuditTable({ filters, paginate = false, onPage }: { filters: AuditFilters; paginate?: boolean; onPage?: (page: number) => void }) {
  const query = useQuery({ queryKey: ['audit', filters], queryFn: () => listAuditLogs(filters) })
  const pagination = query.data?.pagination

  return (
    <DataTable
      caption="Registros de auditoria"
      columns={columns}
      rows={query.data?.rows}
      getRowKey={(r) => r.id}
      loading={query.isPending}
      error={query.isError ? toApiError(query.error).message : null}
      onRetry={() => void query.refetch()}
      emptyTitle="Nenhum registro encontrado"
      emptyDescription="Ajuste os filtros ou tente um período maior."
      pagination={
        paginate && pagination && onPage
          ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: onPage }
          : undefined
      }
    />
  )
}

export default function AuditPage() {
  const client = useQueryClient()
  const [draft, setDraft] = useState({ event: '', from: '', to: '' })
  const [applied, setApplied] = useState<AuditFilters>({ per_page: 25, page: 1 })

  const apply = () => setApplied({ per_page: 25, page: 1, event: draft.event, from: draft.from, to: draft.to })
  const clear = () => {
    setDraft({ event: '', from: '', to: '' })
    setApplied({ per_page: 25, page: 1 })
  }

  return (
    <>
      <PageHeader
        title="Auditoria"
        description="Trilha imutável de ações realizadas na plataforma."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Auditoria' }]}
        actions={<Button onClick={() => void client.invalidateQueries({ queryKey: ['audit'] })}>Atualizar</Button>}
      />
      <div className="mb-4">
        <FilterPanel onApply={apply} onClear={clear}>
          <div className="flex flex-col gap-1.5 sm:col-span-2">
            <span className="text-sm font-medium">Evento</span>
            <SearchInput label="Filtrar por evento" placeholder="ex.: auth.login" value={draft.event} onChange={(v) => setDraft((d) => ({ ...d, event: v }))} />
          </div>
          <TextField label="De" type="date" value={draft.from} onChange={(e) => setDraft((d) => ({ ...d, from: e.target.value }))} />
          <TextField label="Até" type="date" value={draft.to} onChange={(e) => setDraft((d) => ({ ...d, to: e.target.value }))} />
        </FilterPanel>
      </div>
      <AuditTable filters={applied} paginate onPage={(page) => setApplied((f) => ({ ...f, page }))} />
    </>
  )
}
