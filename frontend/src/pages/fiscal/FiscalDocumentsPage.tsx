import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { cancelDocument, cancelServiceDocument, consultDocument, correctDocument, listDocuments, listNumberGaps, modelLabel, openDocumentFile, STATUS_TONE, transmitDocument, voidNumbers } from '../../features/fiscal/api'
import type { FiscalDocumentRow, NumberGap } from '../../features/fiscal/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const PENDING = ['signed', 'contingency', 'processing']
const EMISSION: Record<number, string> = { 4: 'EPEC', 6: 'SVC-AN', 7: 'SVC-RS', 9: 'Off-line' }

/** Pede um texto (justificativa ou correção, mínimo de 15 caracteres) e confirma o evento. */
function EventDialog({ title, label, confirm, onClose, onSubmit, pending }: { title: string; label: string; confirm: string; onClose: () => void; onSubmit: (text: string) => void; pending: boolean }) {
  const [text, setText] = useState('')
  return (
    <Modal open onClose={onClose} title={title} footer={(
      <>
        <Button onClick={onClose}>Voltar</Button>
        <Button variant="primary" disabled={text.trim().length < 15} loading={pending} onClick={() => onSubmit(text.trim())}>{confirm}</Button>
      </>
    )}>
      <TextField label={label} value={text} onChange={(e) => setText(e.target.value)} hint={`Mínimo de 15 caracteres (${text.trim().length}).`} />
    </Modal>
  )
}

/** Ações na SEFAZ de uma nota: enviar/consultar, cancelar e carta de correção. */
function DocumentActions({ d, canIssue }: { d: FiscalDocumentRow; canIssue: boolean }) {
  const client = useQueryClient()
  const [dialog, setDialog] = useState<'cancel' | 'correction' | null>(null)
  const refresh = () => void client.invalidateQueries({ queryKey: ['fiscal', 'documents'] })
  const transmit = useMutation({ mutationFn: () => transmitDocument(d.id), onSuccess: (r) => { refresh(); toast.success(r.status_label) }, onError: fail('Não foi possível enviar') })
  const consult = useMutation({ mutationFn: () => consultDocument(d.id), onSuccess: (r) => { refresh(); toast.success(r.status_label) }, onError: fail('Não foi possível consultar') })
  const cancel = useMutation({ mutationFn: (text: string) => (d.model === 99 ? cancelServiceDocument(d.id, '1', text) : cancelDocument(d.id, text)), onSuccess: () => { setDialog(null); refresh(); toast.success('Nota cancelada', 'A venda continua faturada: cancele ou devolva o pedido se for o caso.') }, onError: fail('Cancelamento não feito') })
  const correct = useMutation({ mutationFn: (text: string) => correctDocument(d.id, text), onSuccess: (r) => { setDialog(null); refresh(); toast.success(`Carta de correção nº ${r.sequence} registrada`) }, onError: fail('Carta de correção não registrada') })
  if (!canIssue) return null
  return (
    <>
      {PENDING.includes(d.status) && <Button size="sm" variant="primary" aria-label={`Enviar agora a nota ${d.number}`} loading={transmit.isPending} onClick={() => transmit.mutate()}>Enviar agora</Button>}
      {d.status !== 'authorized' && d.status !== 'canceled' && d.model !== 99 && <Button size="sm" aria-label={`Consultar na SEFAZ a nota ${d.number}`} loading={consult.isPending} onClick={() => consult.mutate()}>Consultar</Button>}
      {d.status === 'authorized' && <Button size="sm" variant="danger" aria-label={`Cancelar a nota ${d.number}`} title={d.cancel_until ? `Prazo: até ${new Date(d.cancel_until).toLocaleString('pt-BR')}` : undefined} onClick={() => setDialog('cancel')}>Cancelar</Button>}
      {d.status === 'authorized' && d.model === 55 && <Button size="sm" aria-label={`Carta de correção da nota ${d.number}`} onClick={() => setDialog('correction')}>CC-e</Button>}
      {dialog === 'cancel' && <EventDialog title={`Cancelar ${modelLabel(d.model)} ${d.number}`} label="Justificativa" confirm="Cancelar nota" pending={cancel.isPending} onClose={() => setDialog(null)} onSubmit={(t) => cancel.mutate(t)} />}
      {dialog === 'correction' && <EventDialog title={`Carta de correção da NF-e ${d.number}`} label="Correção (não pode mudar valores, impostos, destinatário nem data)" confirm="Registrar correção" pending={correct.isPending} onClose={() => setDialog(null)} onSubmit={(t) => correct.mutate(t)} />}
    </>
  )
}

/** Números a inutilizar (pulados ou de notas rejeitadas) e a inutilização na SEFAZ. */
function NumberGaps({ canManage }: { canManage: boolean }) {
  const client = useQueryClient()
  const gaps = useQuery({ queryKey: ['fiscal', 'number-gaps'], queryFn: listNumberGaps })
  const [target, setTarget] = useState<NumberGap | null>(null)
  const voiding = useMutation({
    mutationFn: (justification: string) => voidNumbers({ branch_id: target!.branch_id, model: target!.model, series: target!.series, number_from: target!.number_from, number_to: target!.number_to, justification }),
    onSuccess: () => { setTarget(null); void client.invalidateQueries({ queryKey: ['fiscal', 'number-gaps'] }); toast.success('Números inutilizados na SEFAZ') },
    onError: fail('Inutilização não feita'),
  })
  const rows = gaps.data ?? []
  if (rows.length === 0) return null
  return (
    <Section title="Números a inutilizar" description="Números de notas rejeitadas (ou pulados) precisam ser inutilizados na SEFAZ até o dia 10 do mês seguinte.">
      <table className="w-full text-left text-sm">
        <caption className="sr-only">Números a inutilizar</caption>
        <thead className="text-xs text-muted"><tr><th scope="col">Filial</th><th scope="col">Modelo</th><th scope="col">Série</th><th scope="col">Números</th><th scope="col">Motivo</th><th scope="col">Situação</th><th scope="col"><span className="sr-only">Ações</span></th></tr></thead>
        <tbody>
          {rows.map((g) => (
            <tr key={g.id} className="border-t border-line">
              <td>{g.branch_name}</td><td>{g.model === 65 ? 'NFC-e' : 'NF-e'}</td><td>{g.series}</td><td>{g.number_from === g.number_to ? g.number_from : `${g.number_from} a ${g.number_to}`}</td>
              <td>{g.reason}</td>
              <td><Badge tone={g.status === 'voided' ? 'success' : g.status === 'pending' ? 'warning' : 'danger'}>{g.status === 'voided' ? `Inutilizado${g.protocol ? ` (${g.protocol})` : ''}` : g.status === 'pending' ? 'Pendente' : 'Recusado'}</Badge></td>
              <td className="text-right">{canManage && g.status === 'pending' && <Button size="sm" aria-label={`Inutilizar ${g.number_from} a ${g.number_to}`} onClick={() => setTarget(g)}>Inutilizar</Button>}</td>
            </tr>
          ))}
        </tbody>
      </table>
      {target && <EventDialog title={`Inutilizar ${target.model === 65 ? 'NFC-e' : 'NF-e'} série ${target.series}, nº ${target.number_from} a ${target.number_to}`} label="Justificativa" confirm="Inutilizar" pending={voiding.isPending} onClose={() => setTarget(null)} onSubmit={(t) => voiding.mutate(t)} />}
    </Section>
  )
}


const open = (d: FiscalDocumentRow, kind: 'xml' | 'danfe') =>
  openDocumentFile(d.id, kind, `${d.access_key}.xml`).catch((e: unknown) => toast.error('Não foi possível abrir o arquivo', toApiError(e).message))

/** Notas fiscais emitidas (NF-e e NFC-e), com XML e DANFE. */
export default function FiscalDocumentsPage() {
  const user = useAuthStore((u) => u.user)
  const canIssue = can(user, 'fiscal.issue')
  const canManage = can(user, 'fiscal.manage')
  const [status, setStatus] = useState('')
  const [model, setModel] = useState('')
  const [page, setPage] = useState(1)
  const docs = useQuery({ queryKey: ['fiscal', 'documents', status, model, page], queryFn: () => listDocuments({ status: status || undefined, model: model ? Number(model) : undefined, page }) })

  const columns: Column<FiscalDocumentRow>[] = [
    { key: 'number', header: 'Nota', render: (d) => <span className="font-medium">{modelLabel(d.model)} {d.number} <span className="text-xs text-muted">série {d.series}</span></span> },
    { key: 'recipient', header: 'Destinatário', render: (d) => d.recipient_name ?? 'Consumidor não identificado' },
    { key: 'total', header: 'Total', render: (d) => formatCents(d.total_cents) },
    { key: 'issued', header: 'Emissão', render: (d) => (d.issued_at ? new Date(d.issued_at).toLocaleString('pt-BR') : '—') },
    {
      key: 'status', header: 'Situação', render: (d) => (
        <span className="flex flex-col gap-1">
          <span className="flex gap-1">
            <Badge tone={STATUS_TONE[d.status]}>{d.status_label}</Badge>
            {d.emission_type && EMISSION[d.emission_type] && <Badge tone="warning">{EMISSION[d.emission_type]}</Badge>}
            {d.environment === 2 && <Badge tone="neutral">Homologação</Badge>}
          </span>
          {d.status_message && <span className="text-xs text-muted">{d.status_code ? `${d.status_code} – ` : ''}{d.status_message}</span>}
          {d.last_error && PENDING.includes(d.status) && <span className="text-xs text-warning">Sem resposta da SEFAZ ({d.attempts} tentativa(s)); nova tentativa automática.</span>}
        </span>
      ),
    },
    {
      key: 'actions', header: 'Ações', render: (d) => (
        <span className="flex flex-wrap gap-2">
          <DocumentActions d={d} canIssue={canIssue} />
          <Button size="sm" aria-label={`XML da nota ${d.number}`} onClick={() => void open(d, 'xml')}>XML</Button>
          <Button size="sm" aria-label={`${d.model === 65 ? 'DANFCE' : d.model === 99 ? 'DANFSe' : 'DANFE'} da nota ${d.number}`} onClick={() => void open(d, 'danfe')}>{d.model === 65 ? 'DANFCE' : d.model === 99 ? 'DANFSe' : 'DANFE'}</Button>
        </span>
      ),
    },
  ]

  return (
    <>
      <PageHeader title="Notas fiscais" description="NF-e e NFC-e emitidas a partir dos pedidos faturados. Ambiente de homologação: sem valor fiscal." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Notas fiscais' }]} />
      <div className="mb-4 grid max-w-xl gap-4 sm:grid-cols-2">
        <SelectField label="Situação" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todas' }, { value: 'signed', label: 'Aguardando envio' }, { value: 'processing', label: 'Em processamento' }, { value: 'contingency', label: 'Em contingência' }, { value: 'authorized', label: 'Autorizadas' }, { value: 'rejected', label: 'Rejeitadas' }, { value: 'denied', label: 'Denegadas' }, { value: 'canceled', label: 'Canceladas' }]} />
        <SelectField label="Modelo" value={model} onChange={(e) => { setModel(e.target.value); setPage(1) }} options={[{ value: '', label: 'Todas' }, { value: '55', label: 'NF-e (55)' }, { value: '65', label: 'NFC-e (65)' }, { value: '99', label: 'NFS-e' }]} />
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
      <div className="mt-6"><NumberGaps canManage={canManage} /></div>
    </>
  )
}
