import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import type { ReactNode } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { ThemeToggle } from '../../components/layout/ThemeToggle'
import { bookOnline, cancelPublicBooking, clock, getPublicAgenda, getPublicBooking, getPublicSlots, STATUS_LABEL, STATUS_TONE } from '../../features/agenda/api'
import type { PublicBooking, PublicSlot } from '../../features/agenda/api'
import { PublicMarketing } from '../../features/marketing/PublicMarketing'
import { toApiError } from '../../lib/api'
import { track } from '../../lib/marketing'
import { formatCents } from '../../lib/money'

const pad = (n: number) => String(n).padStart(2, '0')
const localDate = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const addDays = (date: string, days: number) => { const d = new Date(`${date}T12:00:00`); d.setDate(d.getDate() + days); return localDate(d) }
const longDate = (iso: string, timeZone: string) => new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: '2-digit', month: '2-digit', timeZone }).format(new Date(iso))
const firstError = (e: unknown) => Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message

function Shell({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  const { slug } = useParams()
  return (
    <div className="relative flex min-h-dvh justify-center bg-canvas p-4">
      {/* Ferramentas de marketing da empresa dona da página (com consentimento). */}
      <PublicMarketing slug={slug} />
      <div className="absolute right-3 top-3"><ThemeToggle /></div>
      <main className="mt-8 w-full max-w-lg rounded-flyout border border-line bg-surface p-6 shadow-dialog sm:p-8">
        <header className="mb-6 text-center">
          <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
          {subtitle && <p className="text-sm text-muted">{subtitle}</p>}
        </header>
        {children}
      </main>
    </div>
  )
}

/** Resumo do agendamento (depois de reservar e na página do código). */
function Summary({ booking }: { booking: PublicBooking }) {
  return (
    <div className="flex flex-col gap-1 rounded-card border border-line p-4 text-sm">
      <p className="text-lg font-semibold capitalize">{longDate(booking.starts_at, booking.timezone)} às {clock(booking.starts_at, booking.timezone)}</p>
      <p>{booking.service} com {booking.professional} · {formatCents(booking.price_cents)}</p>
      <p><Badge tone={STATUS_TONE[booking.status]}>{STATUS_LABEL[booking.status]}</Badge></p>
    </div>
  )
}

/** Agendamento online: serviço → profissional (ou qualquer um) → dia → horário → seus dados. */
export default function PublicBookingPage() {
  const { slug = '' } = useParams()
  const agenda = useQuery({ queryKey: ['public-agenda', slug], queryFn: () => getPublicAgenda(slug), retry: false })
  const [serviceId, setServiceId] = useState('')
  const [professionalId, setProfessionalId] = useState('')
  const [today] = useState(() => localDate(new Date()))
  const [date, setDate] = useState(today)
  const [slot, setSlot] = useState<PublicSlot | null>(null)
  const [form, setForm] = useState({ name: '', phone: '', email: '', notes: '' })
  const a = agenda.data
  const service = a?.services.find((s) => s.id === serviceId)
  const professionals = (a?.professionals ?? []).filter((p) => p.service_ids.includes(serviceId))
  const slots = useQuery({
    queryKey: ['public-slots', slug, serviceId, professionalId, date], queryFn: () => getPublicSlots(slug, serviceId, date, professionalId), enabled: Boolean(serviceId && date),
  })
  const book = useMutation({
    mutationFn: () => bookOnline(slug, { product_id: serviceId, professional_id: professionalId || undefined, starts_at: slot!.starts_at, name: form.name.trim(),
      phone: form.phone.trim(), email: form.email.trim() || undefined, notes: form.notes.trim() || undefined }),
    // Conversão do agendamento online para as ferramentas da empresa (Meta "Schedule", GA4 "generate_lead", Ads…).
    onSuccess: (b) => track('schedule', { value_cents: b.price_cents }),
    onError: () => void slots.refetch(),
  })
  const max = a ? addDays(today, a.rules.max_days) : undefined

  if (agenda.isLoading) return <LoadingState />
  if (agenda.isError || !a) {
    return <Shell title="Agenda não encontrada" subtitle="Confira o link com o estabelecimento.">{null}</Shell>
  }
  const subtitle = [a.branch.name, a.branch.city && `${a.branch.city}${a.branch.uf ? `/${a.branch.uf}` : ''}`].filter(Boolean).join(' · ')
  if (book.data) {
    return (
      <Shell title="Agendamento confirmado" subtitle={a.company}>
        <div className="flex flex-col gap-4">
          <Summary booking={book.data} />
          <p className="text-sm text-muted">{form.email ? 'Enviamos a confirmação para o seu e-mail. ' : ''}Guarde o link abaixo para consultar ou cancelar.</p>
          <Link className="text-center text-sm text-accent hover:underline" to={`/agendar/${slug}/reserva/${book.data.token}`}>Ver meu agendamento</Link>
        </div>
      </Shell>
    )
  }
  const ok = slot !== null && form.name.trim().length >= 2 && form.phone.replace(/\D/g, '').length >= 10

  return (
    <Shell title={a.company} subtitle={subtitle}>
      {a.services.length === 0 ? <p className="text-center text-sm text-muted">Agendamento online indisponível no momento.</p> : (
        <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); if (ok) book.mutate() }}>
          <SelectField label="Serviço" value={serviceId} onChange={(e) => { setServiceId(e.target.value); setProfessionalId(''); setSlot(null) }}
            options={[{ value: '', label: 'Escolha o serviço' }, ...a.services.map((s) => ({ value: s.id, label: `${s.name} · ${s.duration_minutes} min · ${formatCents(s.price_cents)}` }))]} />
          {service && (
            <>
              <SelectField label="Profissional" value={professionalId} onChange={(e) => { setProfessionalId(e.target.value); setSlot(null) }}
                options={[{ value: '', label: 'Qualquer profissional' }, ...professionals.map((p) => ({ value: p.id, label: p.name }))]} />
              <TextField label="Dia" type="date" min={today} max={max} value={date} onChange={(e) => { setDate(e.target.value); setSlot(null) }} />
              <div>
                <p className="mb-1 text-sm font-medium">Horário</p>
                {slots.isLoading ? <LoadingState /> : slots.isError ? <ErrorState onRetry={() => void slots.refetch()} /> : (slots.data ?? []).length === 0 ? (
                  <p className="text-sm text-muted">Nenhum horário livre neste dia. Tente outro dia.</p>
                ) : (
                  <ul aria-label="Horários" className="flex flex-wrap gap-2">
                    {slots.data!.map((s) => (
                      <li key={s.starts_at}><Button size="sm" variant={slot?.starts_at === s.starts_at ? 'primary' : 'secondary'} onClick={() => setSlot(s)}
                        aria-label={`${clock(s.starts_at, a.timezone)}${professionalId ? '' : ` com ${s.professional}`}`}>{clock(s.starts_at, a.timezone)}</Button></li>
                    ))}
                  </ul>
                )}
              </div>
            </>
          )}
          {slot && (
            <>
              <p className="text-sm">Com <strong>{slot.professional}</strong>, <span className="capitalize">{longDate(slot.starts_at, a.timezone)}</span> às {clock(slot.starts_at, a.timezone)}.</p>
              <TextField label="Seu nome" autoComplete="name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} />
              <TextField label="Celular (com DDD)" autoComplete="tel" inputMode="tel" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} />
              <TextField label="E-mail (para confirmação e lembrete)" type="email" autoComplete="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} />
              <TextField label="Observação" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
              {book.isError && <p role="alert" className="text-sm text-danger">{firstError(book.error)}</p>}
              <Button type="submit" variant="primary" className="h-12" disabled={!ok} loading={book.isPending}>Confirmar agendamento</Button>
            </>
          )}
        </form>
      )}
    </Shell>
  )
}

/** Página do código do agendamento: consultar e cancelar (até o limite de antecedência). */
export function PublicBookingStatusPage() {
  const { token = '' } = useParams()
  const booking = useQuery({ queryKey: ['public-booking', token], queryFn: () => getPublicBooking(token), retry: false })
  const cancel = useMutation({ mutationFn: () => cancelPublicBooking(token), onSuccess: () => void booking.refetch() })
  if (booking.isLoading) return <LoadingState />
  if (booking.isError || !booking.data) return <Shell title="Agendamento não encontrado" subtitle="Confira o link recebido.">{null}</Shell>
  const b = booking.data
  return (
    <Shell title="Seu agendamento" subtitle={b.company}>
      <div className="flex flex-col gap-4">
        <Summary booking={b} />
        {cancel.isError && <p role="alert" className="text-sm text-danger">{firstError(cancel.error)}</p>}
        {b.can_cancel ? (
          <Button variant="danger" loading={cancel.isPending} onClick={() => { if (window.confirm('Cancelar este agendamento?')) cancel.mutate() }}>Cancelar agendamento</Button>
        ) : ['booked', 'confirmed'].includes(b.status) && <p className="text-sm text-muted">Para cancelar ou remarcar agora, fale com o estabelecimento.</p>}
      </div>
    </Shell>
  )
}
