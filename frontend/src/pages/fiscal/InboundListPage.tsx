import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Upload } from 'lucide-react'
import { useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { listInbound, uploadInbound } from '../../features/fiscal/api'
import type { ImportResult, InboundSummary } from '../../features/fiscal/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const TONE = { pending: 'warning', received: 'success', discarded: 'neutral' } as const

/** Notas de entrada: envio do XML (ou .zip) das notas dos fornecedores e a fila de conferência. */
export default function InboundListPage() {
  const canManage = can(useAuthStore((s) => s.user), 'purchases.manage')
  const client = useQueryClient()
  const input = useRef<HTMLInputElement>(null)
  const [status, setStatus] = useState('pending')
  const [page, setPage] = useState(1)
  const [results, setResults] = useState<ImportResult[] | null>(null)
  const list = useQuery({ queryKey: ['inbound', 'list', status, page], queryFn: () => listInbound({ status: status || undefined, page }) })
  const upload = useMutation({
    mutationFn: uploadInbound,
    onSuccess: (r) => { setResults(r.results); void client.invalidateQueries({ queryKey: ['inbound', 'list'] }); toast.success(`${r.imported} nota(s) importada(s)`) },
    onError: (e: unknown) => toast.error('Não foi possível importar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  const send = (files: FileList | null) => { if (files?.length) upload.mutate(Array.from(files)) }

  const columns: Column<InboundSummary>[] = [
    { key: 'number', header: 'Nota', render: (d) => <Link className="font-medium text-accent underline-offset-2 hover:underline" to={`/purchases/inbound/${d.id}`}>NF-e {d.number} <span className="text-xs text-muted">série {d.series}</span></Link> },
    { key: 'supplier', header: 'Fornecedor', render: (d) => d.supplier_name },
    { key: 'issued', header: 'Emissão', render: (d) => (d.issued_at ? new Date(d.issued_at).toLocaleDateString('pt-BR') : '—') },
    { key: 'total', header: 'Total', render: (d) => formatCents(d.total_cents) },
    {
      key: 'status', header: 'Situação', render: (d) => (
        <span className="flex flex-wrap gap-1">
          <Badge tone={TONE[d.status]}>{d.status_label}</Badge>
          {!d.authorized && <Badge tone="danger">Sem protocolo</Badge>}
          {d.divergences_count > 0 && d.status === 'pending' && <Badge tone="danger">{d.divergences_count} divergência(s)</Badge>}
        </span>
      ),
    },
  ]

  return (
    <>
      <PageHeader title="Notas de entrada" description="XML das notas dos fornecedores: confira, vincule os itens e dê entrada no estoque." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Compras', to: '/purchases' }, { label: 'Notas de entrada' }]} />
      <div className="flex max-w-6xl flex-col gap-6">
        {canManage && (
          <Section title="Importar XML" description="Arquivos .xml (um ou vários) ou um .zip com as notas. Cada nota é conferida à parte.">
            <div
              className="flex flex-col items-center gap-3 rounded-card border-2 border-dashed border-line p-6 text-center"
              onDragOver={(e) => e.preventDefault()}
              onDrop={(e) => { e.preventDefault(); send(e.dataTransfer.files) }}
            >
              <Upload className="size-8 text-muted" aria-hidden="true" />
              <p className="text-sm text-muted">Arraste os arquivos aqui ou</p>
              <input ref={input} type="file" multiple accept=".xml,.zip" className="sr-only" aria-label="Arquivos XML ou ZIP" onChange={(e) => { send(e.target.files); e.target.value = '' }} />
              <Button variant="primary" loading={upload.isPending} onClick={() => input.current?.click()}>Escolher arquivos</Button>
            </div>
            {results && (
              <ul aria-label="Resultado da importação" className="mt-4 flex flex-col gap-1 text-sm">
                {results.map((r, i) => (
                  <li key={`${r.file}-${i}`} className="flex flex-wrap items-center gap-2">
                    <Badge tone={r.status === 'imported' ? 'success' : 'danger'}>{r.status === 'imported' ? 'Importada' : 'Recusada'}</Badge>
                    <span className="font-medium">{r.file}</span>
                    {r.status === 'imported' ? <Link className="text-accent underline" to={`/purchases/inbound/${r.id}`}>NF-e {r.number} — {r.supplier}</Link> : <span className="text-muted">{r.message}</span>}
                  </li>
                ))}
              </ul>
            )}
          </Section>
        )}
        <div className="max-w-xs">
          <SelectField label="Situação" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} options={[{ value: 'pending', label: 'Aguardando conferência' }, { value: 'received', label: 'Recebidas' }, { value: 'discarded', label: 'Descartadas' }, { value: '', label: 'Todas' }]} />
        </div>
        <DataTable
          caption="Notas de entrada"
          columns={columns}
          rows={list.data?.rows}
          getRowKey={(d) => d.id}
          loading={list.isLoading}
          error={list.isError ? 'Não foi possível carregar as notas.' : null}
          onRetry={() => void list.refetch()}
          emptyTitle="Nenhuma nota"
          emptyDescription="Importe o XML das notas de compra."
          pagination={list.data?.pagination ? { page, lastPage: list.data.pagination.last_page, total: list.data.pagination.total, onPageChange: setPage } : undefined}
        />
      </div>
    </>
  )
}
