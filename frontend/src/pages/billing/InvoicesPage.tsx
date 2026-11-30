import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { invoiceStatus, listInvoices } from '../../features/billing/api'
import type { Invoice } from '../../features/billing/api'
import { InvoiceActionModal } from '../../features/billing/InvoiceActionModal'
import { ChargeDialog } from '../../features/payments/ChargeDialog'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'

const date = (iso: string) => new Date(iso).toLocaleDateString('pt-BR')

export default function InvoicesPage() {
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [target, setTarget] = useState<{ invoice: Invoice; action: 'pay' | 'void' } | null>(null)
  const [charging, setCharging] = useState<Invoice | null>(null)
  const query = useQuery({ queryKey: ['billing', 'invoices', { status, page }], queryFn: () => listInvoices({ status, page }) })
  const pagination = query.data?.pagination

  const columns: Column<Invoice>[] = [
    { key: 'number', header: 'Fatura', render: (i) => <code className="text-xs">{i.number}</code> },
    { key: 'customer', header: 'Cliente', render: (i) => i.customer_name ?? '—' },
    { key: 'period', header: 'Período', render: (i) => `${date(i.period_start)} a ${date(i.period_end)}` },
    { key: 'due', header: 'Vencimento', render: (i) => date(i.due_at) },
    { key: 'amount', header: 'Valor', render: (i) => formatCents(i.amount_cents) },
    { key: 'status', header: 'Situação', render: (i) => <StatusBadge status={invoiceStatus(i)} /> },
    {
      key: 'actions',
      header: 'Ações',
      render: (i) =>
        i.status === 'open' ? (
          <div className="flex gap-2">
            <Button size="sm" onClick={() => setCharging(i)} aria-label={`Cobrar fatura ${i.number}`}>Cobrar</Button>
            <Button size="sm" variant="primary" onClick={() => setTarget({ invoice: i, action: 'pay' })} aria-label={`Registrar pagamento da fatura ${i.number}`}>
              Registrar pagamento
            </Button>
            <Button size="sm" variant="ghost" onClick={() => setTarget({ invoice: i, action: 'void' })} aria-label={`Anular fatura ${i.number}`}>
              Anular
            </Button>
          </div>
        ) : i.paid_at ? (
          <span className="text-xs text-muted">Paga em {date(i.paid_at)}</span>
        ) : null,
    },
  ]

  return (
    <>
      <PageHeader
        title="Faturas"
        description="Faturas emitidas aos seus clientes. A baixa é manual até a integração com meios de pagamento (Fase 10)."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cobrança' }, { label: 'Faturas' }]}
      />
      <div className="mb-4 max-w-xs">
        <SelectField
          label="Situação"
          value={status}
          onChange={(e) => { setStatus(e.target.value); setPage(1) }}
          options={[{ value: '', label: 'Todas' }, { value: 'overdue', label: 'Vencidas' }, { value: 'open', label: 'Em aberto' }, { value: 'paid', label: 'Pagas' }, { value: 'void', label: 'Anuladas' }]}
        />
      </div>
      <DataTable
        caption="Faturas"
        columns={columns}
        rows={query.data?.rows}
        getRowKey={(i) => i.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhuma fatura"
        pagination={pagination ? { page: pagination.current_page, lastPage: pagination.last_page, total: pagination.total, onPageChange: setPage } : undefined}
      />
      <InvoiceActionModal invoice={target?.invoice ?? null} action={target?.action ?? 'pay'} onClose={() => setTarget(null)} />
      {charging && <ChargeDialog payableType="invoice" payableId={charging.id} label={`fatura ${charging.number}`} amountCents={charging.amount_cents} canCharge onClose={() => setCharging(null)} />}
    </>
  )
}
