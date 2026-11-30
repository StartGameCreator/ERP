import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { createReservation, finishReservation, getFloor, listReservations, RESERVATION_STATUS, seatReservation, updateReservation } from '../../features/food/api'
import type { FloorTable, Reservation } from '../../features/food/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const pad = (n: number) => String(n).padStart(2, '0')
const localDate = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const localTime = (iso: string) => { const d = new Date(iso); return `${pad(d.getHours())}:${pad(d.getMinutes())}` }
const TONE = { booked: 'accent', seated: 'success', canceled: 'neutral', no_show: 'danger' } as const

/** Agendar ou alterar a reserva: nome, telefone, pessoas, horário, mesa (opcional) e observação. */
function ReservationDialog({ branchId, date, tables, editing, onClose }: { branchId: string; date: string; tables: FloorTable[]; editing: Reservation | null; onClose: () => void }) {
  const client = useQueryClient()
  const [f, setF] = useState({
    name: editing?.name ?? '', phone: editing?.phone ?? '', people: String(editing?.people ?? 2), time: editing ? localTime(editing.reserved_for) : '20:00',
    table: editing?.table_id ?? '', notes: editing?.notes ?? '',
  })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((s) => ({ ...s, [k]: e.target.value }))
  const ok = f.name.trim().length >= 2 && Number(f.people) >= 1 && /^\d{2}:\d{2}$/.test(f.time)
  const save = useMutation({
    mutationFn: () => {
      const input = { branch_id: branchId, name: f.name.trim(), phone: f.phone.trim() || undefined, people: Number(f.people), table_id: f.table || null,
        reserved_for: new Date(`${date}T${f.time}:00`).toISOString(), notes: f.notes.trim() || undefined }
      return editing ? updateReservation(editing.id, input) : createReservation(input)
    },
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['food', 'reservations'] }); toast.success(editing ? 'Reserva alterada' : 'Reserva agendada'); onClose() },
    onError: fail('Não foi possível salvar a reserva'),
  })
  return (
    <Modal open onClose={onClose} title={editing ? 'Alterar reserva' : 'Nova reserva'} footer={(
      <><Button onClick={onClose}>Voltar</Button><Button variant="primary" disabled={!ok} loading={save.isPending} onClick={() => save.mutate()}>Salvar</Button></>
    )}>
      <div className="grid gap-3 sm:grid-cols-2">
        <TextField label="Nome" value={f.name} onChange={set('name')} />
        <TextField label="Telefone" inputMode="tel" value={f.phone} onChange={set('phone')} />
        <TextField label="Pessoas" inputMode="numeric" value={f.people} onChange={set('people')} />
        <TextField label="Horário" type="time" value={f.time} onChange={set('time')} />
        <SelectField label="Mesa" value={f.table} onChange={set('table')}
          options={[{ value: '', label: 'Definir na chegada' }, ...tables.map((t) => ({ value: t.id, label: `Mesa ${t.number}${t.seats ? ` (${t.seats} lugares)` : ''}` }))]} />
        <TextField label="Observação" value={f.notes} onChange={set('notes')} />
      </div>
    </Modal>
  )
}

/** Reservas do dia: agendar, alterar, acomodar (abre a comanda na mesa), cancelar e não comparecimento. */
export default function ReservationsPage() {
  const client = useQueryClient()
  const navigate = useNavigate()
  const branches = useBranches()
  const [branch, setBranch] = useState('')
  const [date, setDate] = useState(() => localDate(new Date()))
  const [editing, setEditing] = useState<Reservation | null | 'new'>(null)
  const branchId = branch || branches.data?.[0]?.id || ''
  const list = useQuery({ queryKey: ['food', 'reservations', branchId, date], queryFn: () => listReservations(branchId, date), enabled: branchId !== '' && date !== '' })
  const floor = useQuery({ queryKey: ['food', 'floor', branchId], queryFn: () => getFloor(branchId), enabled: branchId !== '' })
  const tables = floor.data?.tables ?? []
  const seat = useMutation({
    mutationFn: (r: Reservation) => {
      if (r.table_id) return seatReservation(r.id)
      const free = tables.filter((t) => t.tabs.length === 0).map((t) => t.number).join(', ')
      const answer = window.prompt(`Número da mesa para ${r.name}${free ? ` (livres: ${free})` : ''}:`)
      const table = tables.find((t) => String(t.number) === answer?.trim())
      if (!table) return Promise.reject(new Error('Mesa não encontrada.'))
      return seatReservation(r.id, table.id)
    },
    onSuccess: (tab) => navigate(`/food/tabs/${tab.tab_id}`),
    onError: fail('Não foi possível acomodar'),
  })
  const finish = useMutation({
    mutationFn: (v: { id: string; status: 'canceled' | 'no_show' }) => finishReservation(v.id, v.status),
    onSuccess: () => void client.invalidateQueries({ queryKey: ['food', 'reservations'] }),
    onError: fail('Não foi possível atualizar a reserva'),
  })
  const booked = (list.data ?? []).filter((r) => r.status === 'booked')

  return (
    <>
      <PageHeader title="Reservas" description="Ao chegar o cliente, acomode: a comanda abre na mesa com o nome e o número de pessoas."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Food' }, { label: 'Reservas' }]}
        actions={<Button variant="primary" disabled={!branchId} onClick={() => setEditing('new')}>Nova reserva</Button>} />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="w-56"><SelectField label="Filial" value={branchId} onChange={(e) => setBranch(e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
        <div className="w-44"><TextField label="Dia" type="date" value={date} onChange={(e) => setDate(e.target.value)} /></div>
        {list.data && <p className="text-sm text-muted">{booked.length} reserva(s) a atender · {booked.reduce((n, r) => n + r.people, 0)} pessoa(s)</p>}
      </div>
      {list.isLoading ? <LoadingState /> : list.isError ? <ErrorState onRetry={() => void list.refetch()} /> : (list.data ?? []).length === 0 ? (
        <p className="text-sm text-muted">Nenhuma reserva neste dia.</p>
      ) : (
        <ul aria-label="Reservas do dia" className="flex max-w-4xl flex-col divide-y divide-line rounded-card border border-line">
          {list.data!.map((r) => (
            <li key={r.id} className="flex flex-wrap items-center gap-3 p-3 text-sm">
              <span className="w-14 text-lg font-semibold">{localTime(r.reserved_for)}</span>
              <span className="flex flex-col">
                <strong>{r.name}</strong>
                <span className="text-xs text-muted">{r.people} pessoa(s){r.phone ? ` · ${r.phone}` : ''}{r.notes ? ` · ${r.notes}` : ''}</span>
              </span>
              <span>{r.table ? `Mesa ${r.table.number}` : 'Sem mesa'}</span>
              <Badge tone={TONE[r.status]}>{RESERVATION_STATUS[r.status]}</Badge>
              <span className="ml-auto flex flex-wrap gap-2">
                {r.status === 'booked' && (
                  <>
                    <Button size="sm" variant="primary" loading={seat.isPending && seat.variables?.id === r.id} onClick={() => seat.mutate(r)}>Acomodar</Button>
                    <Button size="sm" onClick={() => setEditing(r)}>Alterar</Button>
                    <Button size="sm" variant="ghost" onClick={() => finish.mutate({ id: r.id, status: 'no_show' })}>Não veio</Button>
                    <Button size="sm" variant="ghost" onClick={() => { if (window.confirm(`Cancelar a reserva de ${r.name}?`)) finish.mutate({ id: r.id, status: 'canceled' }) }}>Cancelar</Button>
                  </>
                )}
                {r.status === 'seated' && r.tab_id && <Button size="sm" onClick={() => navigate(`/food/tabs/${r.tab_id}`)}>Ver comanda</Button>}
              </span>
            </li>
          ))}
        </ul>
      )}
      {editing !== null && <ReservationDialog branchId={branchId} date={date} tables={tables} editing={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </>
  )
}
