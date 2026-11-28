import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { listDocuments, openDocumentFile, STATUS_TONE } from '../../features/fiscal/api'
import type { FiscalDocumentRow } from '../../features/fiscal/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'


const open = (d: FiscalDocumentRow, kind: 'xml' | 'danfe') =>
  openDocumentFile(d.id, kind, `${d.access_key}.xml`).catch((e: unknown) => toast.error('Não foi possível abrir o arquivo', toApiError(e).message))

/** Notas fiscais emitidas (NF-e e NFC-e), com XML e DANFE. */
export default function FiscalDocumentsPage() {
  const [status, setStatus] = useState('')
  const [model, setModel] = useState('')
  const [page, setPage] = useState(1)
  const docs = useQuery({ queryKey: ['fiscal', 'documents', status, model, page], queryFn: () => listDocuments({ status: status || undefined, model: model ? Number(model) : undefined, page }) })

  const columns: Column<FiscalDocumentRow>[] = [
    { key: 'number', header: 'Nota', render: (d) => <span className="font-medium">{d.model === 65 ? 'NFC-e' : 'NF-e'} {d.number} <span className="text-xs text-muted">série {d.series}</span></span> },
    { key: 'recipient', header: 'Destinatário', render: (d) => d.recipient_name ?? 'Consumidor não identificado' },
    { key: 'total', header: 'Total', render: (d) => formatCents(d.total_cents) },
    { key: 'issued', header: 'Emissão', render: (d) => (d.issued_at ? new Date(d.issued_at).toLocaleString('pt-BR') : '—') },
    {
      key: 'status', header: 'Situação', render: (d) => (
        <span className="flex flex-col gap-1">
          <span className="flex gap-1"><Badge tone={STATUS_TONE[d.status]}>{d.status_label}</Badge>{d.environment === 2 && <Badge tone="neutral">Homologação</Badge>}</span>
          {d.status_message && <span className="text-xs text-muted">{d.status_code} – {d.status_message}</span>}
        </span>
      ),
    },
    {
      key: 'actions', header: 'Arquivos', render: (d) => (
        <span className="flex gap-2">
          <Button size="sm" aria-label={`XML da nota ${d.number}`} onClick={() => void open(d, 'xml')}>XML</Button>
          <Button size="sm" aria-label={`${d.model === 65 ? 'DANFCE' : 'DANFE'} da nota ${d.number}`} onClick={() => void open(d, 'danfe')}>{d.model === 65 ? 'DANFCE' : 'DANFE'}</Button>
        </span>
      ),
    },
  ]

  return (
    <>
      <PageHeader title="Notas fiscais" description="NF-e e NFC-e emitidas a partir dos pedidos faturados. Ambiente de homologação: sem valor fiscal." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Notas fiscais' }]} />
      <div className="mb-4 grid max-w-xl gap-4 sm:grid-cols-2">
        <SelectField label="Situação" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todas' }, { value: 'signed', label: 'Assinadas' }, { value: 'authorized', label: 'Autorizadas' }, { value: 'rejected', label: 'Rejeitadas' }, { value: 'canceled', label: 'Canceladas' }]} />
        <SelectField label="Modelo" value={model} onChange={(e) => { setModel(e.target.value); setPage(1) }} options={[{ value: '', label: 'NF-e e NFC-e' }, { value: '55', label: 'NF-e (55)' }, { value: '65', label: 'NFC-e (65)' }]} />
      </div>
      <DataTable
        caption="Notas fiscais"
        columns={columns}
        rows={docs.data?.rows}
        getRowKey={(d) => d.id}
        loading={docs.isLoading}
        error={docs.isError ? 'Não foi possível carregar as notas.' : null}
        onRetry={() => void docs.refetch()}
        emptyTitle="Nenhuma nota"
        emptyDescription="Emita a nota pelo pedido de venda faturado."
        pagination={docs.data?.pagination ? { page, lastPage: docs.data.pagination.last_page, total: docs.data.pagination.total, onPageChange: setPage } : undefined}
      />
    </>
  )
}
