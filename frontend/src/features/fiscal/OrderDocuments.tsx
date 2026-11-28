import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { Section } from '../../components/ui/Section'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { issueDocument, listDocuments, openDocumentFile, STATUS_TONE } from './api'

/** Notas do pedido faturado: emitir NF-e/NFC-e e abrir XML/DANFE. */
export function OrderDocuments({ orderId, canIssue }: { orderId: string; canIssue: boolean }) {
  const client = useQueryClient()
  const docs = useQuery({ queryKey: ['fiscal', 'documents', 'order', orderId], queryFn: () => listDocuments({ sales_order_id: orderId }) })
  const issue = useMutation({
    mutationFn: (model: 55 | 65) => issueDocument(orderId, model),
    onSuccess: (d) => { void client.invalidateQueries({ queryKey: ['fiscal', 'documents'] }); toast.success(`${d.model === 65 ? 'NFC-e' : 'NF-e'} ${d.number} gerada`, 'Assinada e validada no schema oficial.') },
    onError: (e: unknown) => {
      const error = toApiError(e)
      toast.error('Não foi possível emitir', Object.values(error.details).flat().join(' ') || error.message)
    },
  })
  const active = (docs.data?.rows ?? []).filter((d) => !['rejected', 'denied'].includes(d.status))
  return (
    <Section title="Nota fiscal" actions={canIssue && active.length === 0 ? (
      <span className="flex gap-2">
        <Button variant="primary" onClick={() => issue.mutate(55)} loading={issue.isPending && issue.variables === 55}>Emitir NF-e</Button>
        <Button onClick={() => issue.mutate(65)} loading={issue.isPending && issue.variables === 65}>Emitir NFC-e</Button>
      </span>
    ) : undefined}>
      {docs.data?.rows.length === 0 && <p className="text-sm text-muted">Nenhuma nota emitida para este pedido.</p>}
      <ul className="flex flex-col gap-2 text-sm">
        {docs.data?.rows.map((d) => (
          <li key={d.id} className="flex flex-wrap items-center gap-2">
            <strong>{d.model === 65 ? 'NFC-e' : 'NF-e'} {d.number}</strong> série {d.series} · {formatCents(d.total_cents)}
            <Badge tone={STATUS_TONE[d.status]}>{d.status_label}</Badge>
            <span className="font-mono text-xs text-muted">{d.access_key}</span>
            <Button size="sm" onClick={() => void openDocumentFile(d.id, 'xml', `${d.access_key}.xml`)}>XML</Button>
            <Button size="sm" onClick={() => void openDocumentFile(d.id, 'danfe', '')}>{d.model === 65 ? 'DANFCE' : 'DANFE'}</Button>
          </li>
        ))}
      </ul>
    </Section>
  )
}
