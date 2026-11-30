import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import {
  checkoutAppointments, clock, createAppointment, getAvailability, getDay, listServices, minutesOfDay, searchCustomers, setAppointmentStatus,
  STATUS_LABEL, STATUS_TONE, updateAppointment, whatsappLink, zonedIso,
} from '../../features/agenda/api'
import type { AgendaCustomer, AgendaDay, Appointment, AppointmentInput, DayProfessional } from '../../features/agenda/api'
import { cardsOfPerson, concludeByInsurance, patientFromAppointment } from '../../features/clinic/api'
import { listPets } from '../../features/pet/api'
import { PaymentDialog } from '../../features/pos/PaymentDialog'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { can } from '../../lib/permissions'
import { useDebounced } from '../../lib/useDebounced'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const pad = (n: number) => String(n).padStart(2, '0')
const today = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}` }
const shift = (date: string, days: number) => { const d = new Date(`${date}T12:00:00`); d.setDate(d.getDate() + days); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}` }
const hhmm = (minutes: number) => `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`
const PX_PER_MIN = 1.2
const OPEN = new Set(['booked', 'confirmed', 'arrived', 'in_service', 'ready'])
const KEY = 'agenda.branch'
const recall = () => { try { return localStorage.getItem(KEY) ?? '' } catch { return '' } }

interface Draft { appointment?: Appointment; professionalId: string; time: string }

/** Agendar ou remarcar: profissional, serviço, horário livre (ou encaixe), cliente e observação. */
function AppointmentDialog({ day, draft, onClose }: { day: AgendaDay; draft: Draft; onClose: () => void }) {
  const client = useQueryClient()
  const editing = draft.appointment
  const services = useQuery({ queryKey: ['agenda', 'services'], queryFn: listServices })
  const [professionalId, setProfessionalId] = useState(draft.professionalId)
  const professional = day.professionals.find((p) => p.id === professionalId)
  const offered = (services.data ?? []).filter((s) => professional?.service_ids.includes(s.id))
  const [productId, setProductId] = useState(editing?.product_id ?? '')
  const service = offered.find((s) => s.id === productId) ?? offered[0]
  const [time, setTime] = useState(draft.time)
  const [outside, setOutside] = useState(false)
  const [customer, setCustomer] = useState<AgendaCustomer | null>(editing?.customer_id ? { id: editing.customer_id, name: editing.customer_name, phone: editing.customer_phone, document: null, email: null } : null)
  const [name, setName] = useState(editing && !editing.customer_id ? editing.customer_name : '')
  const [phone, setPhone] = useState(editing?.customer_phone ?? '')
  const [email, setEmail] = useState(editing?.customer_email ?? '')
  const [notes, setNotes] = useState(editing?.notes ?? '')
  // Convênio (Clínicas): carteirinhas ativas do cliente escolhido.
  const authUser = useAuthStore((st) => st.user)
  const clinicOn = Boolean(authUser?.modules.includes('clinicas')) && can(authUser, 'clinic.patients')
  const cards = useQuery({ queryKey: ['clinic', 'cards-of', customer?.id], queryFn: () => cardsOfPerson(customer!.id), enabled: clinicOn && Boolean(customer) })
  const [cardId, setCardId] = useState(editing?.card_id ?? '')
  // Pet (módulo Pet): pets do tutor escolhido.
  const petOn = Boolean(authUser?.modules.includes('pet')) && can(authUser, 'pet.manage')
  const pets = useQuery({ queryKey: ['pet', 'of-tutor', customer?.id], queryFn: () => listPets({ tutor_id: customer!.id }), enabled: petOn && Boolean(customer) })
  const [petId, setPetId] = useState(editing?.pet_id ?? '')
  const [authorization, setAuthorization] = useState(editing?.authorization ?? '')
  const term = useDebounced(name, 300)
  const found = useQuery({ queryKey: ['agenda', 'customers', term], queryFn: () => searchCustomers(term), enabled: !customer && !editing && term.trim().length >= 2 })
  const slots = useQuery({
    queryKey: ['agenda', 'slots', professionalId, service?.id, day.date], queryFn: () => getAvailability(professionalId, service!.id, day.date), enabled: Boolean(service && professionalId),
  })
  const free = (slots.data?.slots ?? []).map((s) => clock(s, day.timezone))
  const save = useMutation({
    mutationFn: () => {
      const input: AppointmentInput = {
        professional_id: professionalId, product_id: service!.id, starts_at: zonedIso(day.date, time, day.timezone), outside_hours: outside, notes: notes.trim() || undefined,
        customer_phone: phone.trim() || undefined, customer_email: email.trim() || undefined,
        card_id: customer && cardId ? cardId : null, pet_id: customer && petId ? petId : null, authorization: customer && cardId ? authorization.trim() || undefined : undefined,
        ...(customer ? { customer_id: customer.id } : { customer_name: name.trim() }),
      }
      return editing ? updateAppointment(editing.id, input) : createAppointment(input)
    },
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['agenda'] }); toast.success(editing ? 'Agendamento remarcado' : 'Agendado'); onClose() },
    onError: fail('Não foi possível agendar'),
  })
  const ok = Boolean(service) && /^\d{2}:\d{2}$/.test(time) && (customer !== null || name.trim() !== '')

  return (
    <Modal open onClose={onClose} title={editing ? 'Remarcar' : 'Novo agendamento'} footer={(
      <><Button onClick={onClose}>Voltar</Button><Button variant="primary" disabled={!ok} loading={save.isPending} onClick={() => save.mutate()}>{editing ? 'Remarcar' : 'Agendar'}</Button></>
    )}>
      <div className="flex flex-col gap-3">
        <div className="grid gap-3 sm:grid-cols-2">
          <SelectField label="Profissional" value={professionalId} onChange={(e) => setProfessionalId(e.target.value)} options={day.professionals.map((p) => ({ value: p.id, label: p.name }))} />
          <SelectField label="Serviço" value={service?.id ?? ''} onChange={(e) => setProductId(e.target.value)}
            options={offered.length ? offered.map((s) => ({ value: s.id, label: `${s.name} · ${s.duration_minutes} min` })) : [{ value: '', label: 'Nenhum serviço para este profissional' }]} />
        </div>
        {slots.data && <p className="text-xs text-muted">{slots.data.duration_minutes} min · {formatCents(slots.data.price_cents)}</p>}
        <div>
          <p className="mb-1 text-sm font-medium">Horários livres</p>
          {free.length === 0 ? <p className="text-xs text-muted">Nenhum horário livre neste dia.</p> : (
            <ul aria-label="Horários livres" className="flex max-h-32 flex-wrap gap-1 overflow-auto">
              {free.map((t) => <li key={t}><Button size="sm" variant={t === time ? 'primary' : 'secondary'} onClick={() => { setTime(t); setOutside(false) }}>{t}</Button></li>)}
            </ul>
          )}
        </div>
        <div className="grid items-end gap-3 sm:grid-cols-2">
          <TextField label="Horário" type="time" value={time} onChange={(e) => setTime(e.target.value)} />
          <CheckboxField label="Encaixe (fora do expediente)" checked={outside} onChange={(e) => setOutside(e.target.checked)} />
        </div>
        {customer ? (
          <p className="flex items-center gap-2 text-sm">Cliente: <strong>{customer.name}</strong>{!editing && <Button size="sm" variant="ghost" onClick={() => setCustomer(null)}>Trocar</Button>}</p>
        ) : (
          <div className="relative">
            <TextField label="Cliente" placeholder="Nome (busca no cadastro)" value={name} onChange={(e) => setName(e.target.value)} />
            {(found.data ?? []).length > 0 && (
              <ul aria-label="Clientes encontrados" className="mt-1 flex flex-col rounded-ctl border border-line">
                {found.data!.map((c) => (
                  <li key={c.id}><button type="button" className="w-full px-3 py-1 text-left text-sm hover:bg-surface-2" onClick={() => { setCustomer(c); setPhone(c.phone ?? ''); setEmail(c.email ?? '') }}>
                    {c.name}{c.phone ? ` · ${c.phone}` : ''}</button></li>
                ))}
              </ul>
            )}
          </div>
        )}
        <div className="grid gap-3 sm:grid-cols-2">
          <TextField label="Telefone" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} />
          <TextField label="E-mail (lembrete)" type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
          {petOn && customer && (pets.data ?? []).length > 0 && (
            <SelectField label="Pet" value={petId} onChange={(e) => setPetId(e.target.value)} options={[{ value: '', label: 'Nenhum' }, ...pets.data!.map((p) => ({ value: p.id, label: p.name }))]} />
          )}
          {clinicOn && customer && (cards.data ?? []).length > 0 && (
            <>
              <SelectField label="Atendimento" value={cardId} onChange={(e) => setCardId(e.target.value)}
                options={[{ value: '', label: 'Particular' }, ...cards.data!.map((c) => ({ value: c.id, label: `${c.insurer} — ${c.plan} (${c.number})` }))]} />
              {cardId && <TextField label="Senha/autorização (se exigida)" value={authorization} onChange={(e) => setAuthorization(e.target.value)} />}
            </>
          )}
          <div className="sm:col-span-2"><TextField label="Observação" value={notes} onChange={(e) => setNotes(e.target.value)} /></div>
        </div>
      </div>
    </Modal>
  )
}

/** Detalhe do agendamento: avançar a situação, remarcar, cancelar, não compareceu e cobrar (junto com outros do cliente). */
function AppointmentDetails({ day, appointment, onEdit, onClose }: { day: AgendaDay; appointment: Appointment; onEdit: () => void; onClose: () => void }) {
  const client = useQueryClient()
  const same = day.professionals.flatMap((p) => p.appointments).filter((a) => a.id !== appointment.id && OPEN.has(a.status)
    && (appointment.customer_id ? a.customer_id === appointment.customer_id : a.customer_name === appointment.customer_name))
  const [together, setTogether] = useState<string[]>([])
  const [nfse, setNfse] = useState(day.checkout.fiscal)
  const [paying, setPaying] = useState(false)
  const done = () => { void client.invalidateQueries({ queryKey: ['agenda'] }) }
  const status = useMutation({
    mutationFn: (v: { status: Parameters<typeof setAppointmentStatus>[1]; reason?: string }) => setAppointmentStatus(appointment.id, v.status, v.reason),
    onSuccess: (a) => { done(); toast.success(STATUS_LABEL[a.status]); if (!OPEN.has(a.status)) onClose() },
    onError: fail('Não foi possível atualizar'),
  })
  const chosen = [appointment, ...same.filter((a) => together.includes(a.id))]
  const total = chosen.reduce((sum, a) => sum + a.price_cents, 0)
  const session = day.checkout.cash_sessions.find((s) => !s.account?.branch_id || s.account.branch_id === appointment.branch_id) ?? day.checkout.cash_sessions[0]
  const checkout = useMutation({
    mutationFn: (p: Parameters<Parameters<typeof PaymentDialog>[0]['onConfirm']>[0]) => checkoutAppointments({
      appointment_ids: chosen.map((a) => a.id), cash_session_id: session?.id ?? null, payments: p.payments, customer_document: p.customer_document, customer_name: p.customer_name,
      document: nfse ? 'nfse' : 'none',
    }),
    onSuccess: (r) => {
      done()
      toast.success(`Atendimento fechado — venda ${r.order_number}`, r.document_error ?? (r.change_cents > 0 ? `Troco ${formatCents(r.change_cents)}` : undefined))
      onClose()
    },
    onError: fail('Não foi possível fechar o atendimento'),
  })
  const navigate = useNavigate()
  const user = useAuthStore((s) => s.user)
  const clinic = Boolean(user?.modules.includes('clinicas')) && can(user, 'clinic.patients')
  const conclude = useMutation({
    mutationFn: () => concludeByInsurance(appointment.id),
    onSuccess: () => { done(); toast.success('Atendimento concluído', 'Guia gerada para o faturamento do convênio.'); onClose() },
    onError: fail('Não foi possível concluir'),
  })
  const chart = useMutation({
    mutationFn: () => patientFromAppointment(appointment.id),
    onSuccess: (r) => navigate(`/clinic/patients/${r.patient_id}?appointment=${appointment.id}`),
    onError: fail('Não foi possível abrir o prontuário'),
  })
  const open = OPEN.has(appointment.status)
  const professional = day.professionals.find((p) => p.id === appointment.professional_id)
  const readyLink = appointment.status === 'ready' && appointment.customer_phone ? whatsappLink(appointment.customer_phone,
    `Olá, ${appointment.customer_name}! ${appointment.pet ? `${appointment.pet} já está pronto(a)` : `Seu atendimento (${appointment.service}) está pronto`} para buscar.`) : null
  const whatsapp = open && appointment.customer_phone ? whatsappLink(appointment.customer_phone,
    `Olá, ${appointment.customer_name}! Confirmando seu horário: ${appointment.service} com ${professional?.name ?? ''}, dia ${new Date(appointment.starts_at).toLocaleDateString('pt-BR', { timeZone: day.timezone })} às ${clock(appointment.starts_at, day.timezone)}.`) : null

  return (
    <>
      <Modal open onClose={onClose} title={`${appointment.customer_name} — ${appointment.service ?? ''}`}>
        <div className="flex flex-col gap-3 text-sm">
          <p>{clock(appointment.starts_at, day.timezone)}–{clock(appointment.ends_at, day.timezone)} · {professional?.name} · <strong>{formatCents(appointment.price_cents)}</strong></p>
          <p className="flex flex-wrap gap-2"><Badge tone={STATUS_TONE[appointment.status]}>{STATUS_LABEL[appointment.status]}</Badge>{appointment.source === 'online' && <Badge tone="accent">Online</Badge>}</p>
          {appointment.customer_phone && (
            <p className="flex flex-wrap items-center gap-2">Telefone: {appointment.customer_phone}
              {whatsapp && <a href={whatsapp} target="_blank" rel="noreferrer" className="text-accent hover:underline">Confirmar pelo WhatsApp</a>}</p>
          )}
          {appointment.customer_email && <p>E-mail: {appointment.customer_email}</p>}
          {appointment.notes && <p className="rounded-ctl bg-surface-2 p-2">{appointment.notes}</p>}
          {appointment.cancel_reason && <p className="text-muted">Motivo: {appointment.cancel_reason}</p>}
          {clinic && <div><Button loading={chart.isPending} onClick={() => chart.mutate()}>Abrir prontuário</Button></div>}
          {appointment.pet_id && <div><Button onClick={() => navigate(`/pet/pets/${appointment.pet_id}?appointment=${appointment.id}`)}>Ficha do pet ({appointment.pet})</Button></div>}
          {open && (
            <>
              <div className="flex flex-wrap gap-2">
                {appointment.status === 'booked' && <Button onClick={() => status.mutate({ status: 'confirmed' })}>Confirmar</Button>}
                {['booked', 'confirmed'].includes(appointment.status) && <Button onClick={() => status.mutate({ status: 'arrived' })}>Chegou</Button>}
                {appointment.status === 'arrived' && <Button onClick={() => status.mutate({ status: 'in_service' })}>Iniciar atendimento</Button>}
                {appointment.status === 'in_service' && <Button onClick={() => status.mutate({ status: 'ready' })}>Pronto para buscar</Button>}
                {appointment.status === 'ready' && readyLink && <a className="self-center text-accent hover:underline" href={readyLink} target="_blank" rel="noreferrer">Avisar pelo WhatsApp que está pronto</a>}
                {['booked', 'confirmed'].includes(appointment.status) && <Button onClick={onEdit}>Remarcar</Button>}
                {['booked', 'confirmed'].includes(appointment.status) && <Button variant="ghost" onClick={() => status.mutate({ status: 'no_show' })}>Não compareceu</Button>}
                {appointment.status !== 'in_service' && (
                  <Button variant="ghost" onClick={() => { const reason = window.prompt('Motivo do cancelamento:'); if (reason?.trim()) status.mutate({ status: 'canceled', reason: reason.trim() }) }}>Cancelar</Button>
                )}
              </div>
              <section aria-label="Cobrar" className="flex flex-col gap-2 border-t border-line pt-3">
                {same.length > 0 && <p className="text-xs text-muted">Cobrar junto (mesmo cliente, hoje):</p>}
                {same.map((a) => (
                  <CheckboxField key={a.id} label={`${clock(a.starts_at, day.timezone)} ${a.service} · ${formatCents(a.price_cents)}`} checked={together.includes(a.id)}
                    onChange={(e) => setTogether((list) => (e.target.checked ? [...list, a.id] : list.filter((x) => x !== a.id)))} />
                ))}
                {day.checkout.fiscal && <CheckboxField label="Emitir NFS-e" checked={nfse} onChange={(e) => setNfse(e.target.checked)} />}
                {appointment.card_id && total === 0 ? (
                  <Button variant="primary" loading={conclude.isPending} onClick={() => conclude.mutate()}>Concluir pelo convênio</Button>
                ) : (
                  <Button variant="primary" disabled={day.checkout.requires_cash_session && !session} onClick={() => setPaying(true)}>
                    Cobrar {formatCents(total)}{appointment.card_id ? ' (coparticipação)' : ''}</Button>
                )}
                {day.checkout.requires_cash_session && !session && <p className="text-xs text-danger">Abra o caixa para cobrar.</p>}
              </section>
            </>
          )}
        </div>
      </Modal>
      {paying && (
        <PaymentDialog total={total} methods={day.checkout.payment_methods} fiscal={false} loading={checkout.isPending} branchId={appointment.branch_id} online={day.checkout.online_payments}
          onClose={() => setPaying(false)} onConfirm={(p) => checkout.mutate(p)} />
      )}
    </>
  )
}

/** Coluna de um profissional: expediente (fundo claro), bloqueios e agendamentos posicionados pelo horário. */
function Column({ day, professional, start, end, onPick, onOpen }: {
  day: AgendaDay; professional: DayProfessional; start: number; end: number; onPick: (time: string) => void; onOpen: (a: Appointment) => void
}) {
  const top = (iso: string) => (Math.max(start, minutesOfDay(iso, day.timezone)) - start) * PX_PER_MIN
  const height = (a: { starts_at: string; ends_at: string }) => Math.max(18, (Math.min(end, minutesOfDay(a.ends_at, day.timezone) || 24 * 60) - Math.max(start, minutesOfDay(a.starts_at, day.timezone))) * PX_PER_MIN)
  const visible = professional.appointments.filter((a) => a.status !== 'canceled')
  return (
    <div className="min-w-44 flex-1">
      <p className="sticky top-0 z-10 flex items-center gap-2 bg-canvas py-2 text-sm font-semibold"><span aria-hidden className="size-3 rounded-full" style={{ background: professional.color }} />{professional.name}</p>
      <div role="group" aria-label={`Agenda de ${professional.name}`} className="relative cursor-pointer overflow-hidden rounded-card border border-line bg-surface-2" style={{ height: (end - start) * PX_PER_MIN }}
        onClick={(e) => {
          const y = e.clientY - e.currentTarget.getBoundingClientRect().top
          const minute = start + Math.floor(y / PX_PER_MIN / day.slot_minutes) * day.slot_minutes
          onPick(hhmm(Math.min(minute, end - day.slot_minutes)))
        }}>
        {professional.hours.map((h) => <div key={h.starts_at} aria-hidden className="absolute inset-x-0 bg-surface" style={{ top: top(h.starts_at), height: height(h) }} />)}
        {professional.blocks.map((b) => (
          <div key={b.id} className="absolute inset-x-1 flex items-start rounded-ctl bg-[repeating-linear-gradient(45deg,var(--line),var(--line)_4px,transparent_4px,transparent_8px)] p-1 text-xs text-muted"
            style={{ top: top(b.starts_at), height: height(b) }} onClick={(e) => e.stopPropagation()}>{b.reason ?? 'Bloqueado'}</div>
        ))}
        {visible.map((a) => (
          <button key={a.id} type="button" onClick={(e) => { e.stopPropagation(); onOpen(a) }}
            aria-label={`${clock(a.starts_at, day.timezone)} ${a.customer_name} — ${a.service}, ${STATUS_LABEL[a.status]}`}
            className={`absolute inset-x-1 overflow-hidden rounded-ctl border border-line border-l-4 bg-surface px-2 py-0.5 text-left text-xs leading-4 shadow-sm hover:bg-surface-2 ${a.status === 'no_show' ? 'opacity-50' : ''}`}
            style={{ top: top(a.starts_at), height: height(a), borderLeftColor: professional.color }}>
            {height(a) < 40 ? (
              <span className="block truncate"><strong>{clock(a.starts_at, day.timezone)} {a.pet ? `${a.pet} (${a.customer_name})` : a.customer_name}</strong> <span className="text-muted">· {a.service} · {STATUS_LABEL[a.status]}</span></span>
            ) : (
              <>
                <span className="block truncate font-semibold">{clock(a.starts_at, day.timezone)} {a.pet ? `${a.pet} (${a.customer_name})` : a.customer_name}</span>
                <span className="block truncate text-muted">{a.service} · {STATUS_LABEL[a.status]}</span>
              </>
            )}
          </button>
        ))}
      </div>
    </div>
  )
}

/** Agenda do dia: uma coluna por profissional; toque num horário vazio para agendar e num agendamento para atender. */
export default function AgendaPage() {
  const branches = useBranches()
  const [selected, setSelected] = useState(recall)
  const branchId = selected || branches.data?.[0]?.id || ''
  const [date, setDate] = useState(today)
  const day = useQuery({ queryKey: ['agenda', 'day', branchId, date], queryFn: () => getDay(branchId, date), enabled: branchId !== '' && date !== '', refetchInterval: 30_000 })
  const [draft, setDraft] = useState<Draft | null>(null)
  const [openId, setOpenId] = useState<string | null>(null)
  const d = day.data
  const all = d?.professionals.flatMap((p) => p.appointments) ?? []
  const opened = all.find((a) => a.id === openId) ?? null
  const marks = d ? d.professionals.flatMap((p) => [...p.hours, ...p.appointments]).flatMap((x) => [minutesOfDay(x.starts_at, d.timezone), minutesOfDay(x.ends_at, d.timezone) || 24 * 60]) : []
  const start = Math.min(8 * 60, ...marks.map((m) => Math.floor(m / 60) * 60))
  const end = Math.max(19 * 60, ...marks.map((m) => Math.ceil(m / 60) * 60))
  const active = all.filter((a) => OPEN.has(a.status) || a.status === 'done')

  return (
    <>
      <PageHeader title="Agenda" description="Toque num horário vazio para agendar; num agendamento para confirmar, atender ou cobrar."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Agenda' }]}
        actions={<Button variant="primary" disabled={!d?.professionals.length} onClick={() => setDraft({ professionalId: d!.professionals[0].id, time: '09:00' })}>Novo agendamento</Button>} />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="w-56"><SelectField label="Filial" value={branchId} onChange={(e) => { setSelected(e.target.value); try { localStorage.setItem(KEY, e.target.value) } catch { /* modo privado */ } }}
          options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
        <div className="w-44"><TextField label="Dia" type="date" value={date} onChange={(e) => setDate(e.target.value)} /></div>
        <Button aria-label="Dia anterior" onClick={() => setDate((x) => shift(x, -1))}>‹</Button>
        <Button onClick={() => setDate(today())}>Hoje</Button>
        <Button aria-label="Próximo dia" onClick={() => setDate((x) => shift(x, 1))}>›</Button>
        {d && <p className="text-sm text-muted">{active.length} atendimento(s) · {formatCents(active.reduce((s, a) => s + a.price_cents, 0))}</p>}
      </div>
      {day.isLoading ? <LoadingState /> : day.isError || !d ? <ErrorState onRetry={() => void day.refetch()} /> : d.professionals.length === 0 ? (
        <p className="text-sm text-muted">Nenhum profissional ativo nesta filial. Cadastre em Agenda → Configurações.</p>
      ) : (
        <div className="flex gap-2 overflow-x-auto pb-2">
          <div aria-hidden className="relative w-12 shrink-0 pt-9 text-right text-xs text-muted" style={{ height: (end - start) * PX_PER_MIN + 36 }}>
            {Array.from({ length: (end - start) / 60 + 1 }, (_, i) => <span key={i} className="absolute right-1" style={{ top: 36 + i * 60 * PX_PER_MIN - 6 }}>{pad(start / 60 + i)}h</span>)}
          </div>
          {d.professionals.map((p) => (
            <Column key={p.id} day={d} professional={p} start={start} end={end} onPick={(time) => setDraft({ professionalId: p.id, time })} onOpen={(a) => setOpenId(a.id)} />
          ))}
        </div>
      )}
      {d && draft && <AppointmentDialog day={d} draft={draft} onClose={() => setDraft(null)} />}
      {d && opened && !draft && (
        <AppointmentDetails day={d} appointment={opened} onClose={() => setOpenId(null)}
          onEdit={() => { setDraft({ appointment: opened, professionalId: opened.professional_id, time: clock(opened.starts_at, d.timezone) }); setOpenId(null) }} />
      )}
    </>
  )
}
