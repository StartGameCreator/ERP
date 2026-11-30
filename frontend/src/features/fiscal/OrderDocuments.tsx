import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { Section } from '../../components/ui/Section'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'
import { issueDocument, issueServiceDocuments, listDocuments, modelLabel, openDocumentFile, STATUS_TONE } from './api'

/** Notas do pedido faturado: mercadorias na NF-e/NFC-e, serviços na NFS-e; abrir XML e DANFE/DANFSe. */
export function OrderDocuments({ orderId, canIssue, hasGoods = true, hasServices = false }: { orderId: string; canIssue: boolean; hasGoods?: boolean; hasServices?: boolean }) {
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
  const services = useMutation({
    mutationFn: () => issueServiceDocuments(orderId),
    onSuccess: (list) => { void client.invalidateQueries({ queryKey: ['fiscal', 'documents'] }); toast.success(list.length > 1 ? `${list.length} NFS-e geradas` : `NFS-e (DPS ${list[0]?.number}) enviada`, list.map((d) => d.status_label).join(' · ')) },
    onError: (e: unknown) => {
      const error = toApiError(e)
      toast.error('Não foi possível emitir a NFS-e', Object.values(error.details).flat().join(' ') || error.message)
    },
  })
  const active = (docs.data?.rows ?? []).filter((d) => !['rejected', 'denied'].includes(d.status))
  const goodsDone = active.some((d) => d.model !== 99)
  const servicesDone = active.some((d) => d.model === 99)
  const actions = canIssue && ((hasGoods && !goodsDone) || (hasServices && !servicesDone)) ? (
    <span className="flex flex-wrap gap-2">
      {hasGoods && !goodsDone && (
        <>
          <Button variant="primary" onClick={() => issue.mutate(55)} loading={issue.isPending && issue.variables === 55}>Emitir NF-e</Button>
          <Button onClick={() => issue.mutate(65)} loading={issue.isPending && issue.variables === 65}>Emitir NFC-e</Button>
        </>
      )}
      {hasServices && !servicesDone && <Button variant={hasGoods ? 'secondary' : 'primary'} onClick={() => services.mutate()} loading={services.isPending}>Emitir NFS-e</Button>}
    </span>
  ) : undefined
  return (
    <Section title="Nota fiscal" actions={actions}>
      {docs.data?.rows.length === 0 && <p className="text-sm text-muted">Nenhuma nota emitida para este pedido.</p>}
      <ul className="flex flex-col gap-2 text-sm">
        {docs.data?.rows.map((d) => (
          <li key={d.id} className="flex flex-wrap items-center gap-2">
            <strong>{modelLabel(d.model)} {d.model === 99 ? `DPS ${d.number}` : d.number}</strong> série {d.series} · {formatCents(d.total_cents)}
            <Badge tone={STATUS_TONE[d.status]}>{d.status_label}</Badge>
            <span className="font-mono text-xs text-muted">{d.access_key}</span>
            <Button size="sm" onClick={() => void openDocumentFile(d.id, 'xml', `${d.access_key}.xml`)}>XML</Button>
            <Button size="sm" onClick={() => void openDocumentFile(d.id, 'danfe', '')}>{d.model === 65 ? 'DANFCE' : d.model === 99 ? 'DANFSe' : 'DANFE'}</Button>
          </li>
        ))}
      </ul>
    </Section>
  )
}
