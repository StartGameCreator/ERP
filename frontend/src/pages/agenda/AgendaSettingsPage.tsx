import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import {
  clock, createBlock, createProfessional, deleteBlock, getOnlineSettings, listAgendaUsers, listBlocks, saveOnlineSettings, listProfessionals, listServices, saveHours, saveProfessionalServices,
  saveServiceDuration, saveSlot, updateProfessional, WEEKDAYS, zonedIso,
} from '../../features/agenda/api'
import type { AgendaService, OnlineSettings, Professional, WorkingHour } from '../../features/agenda/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { centsToField, formatCents, parseMoney } from '../../lib/money'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
type DayRow = { on: boolean; starts: string; pause: string; back: string; ends: string }
const FIELDS: Array<[keyof Omit<DayRow, 'on'>, string]> = [['starts', 'entrada'], ['pause', 'pausa'], ['back', 'volta'], ['ends', 'saída']]

/** Expediente semanal: entrada e saída, com pausa opcional (ex.: almoço). */
function HoursEditor({ professional, onSaved }: { professional: Professional; onSaved: (p: Professional) => void }) {
  const initial = (weekday: number): DayRow => {
    const list = professional.hours.filter((h) => h.weekday === weekday)
    return { on: list.length > 0, starts: list[0]?.starts ?? '09:00', pause: list[1] ? list[0].ends : '', back: list[1]?.starts ?? '', ends: list.at(-1)?.ends ?? '18:00' }
  }
  const [rows, setRows] = useState(() => WEEKDAYS.map((_, i) => initial(i)))
  const patch = (i: number, next: Partial<DayRow>) => setRows((list) => list.map((r, j) => (j === i ? { ...r, ...next } : r)))
  const save = useMutation({
    mutationFn: () => saveHours(professional.id, rows.flatMap((r, weekday): WorkingHour[] => {
      if (!r.on) return []
      return r.pause && r.back ? [{ weekday, starts: r.starts, ends: r.pause }, { weekday, starts: r.back, ends: r.ends }] : [{ weekday, starts: r.starts, ends: r.ends }]
    })),
    onSuccess: (p) => { onSaved(p); toast.success('Expediente salvo') }, onError: fail('Não foi possível salvar o expediente'),
  })
  return (
    <div className="flex flex-col gap-2">
      <table className="text-sm">
        <thead><tr className="text-left text-xs text-muted"><th className="py-1">Dia</th><th>Entrada</th><th>Pausa</th><th>Volta</th><th>Saída</th></tr></thead>
        <tbody>
          {rows.map((r, i) => (
            <tr key={WEEKDAYS[i]}>
              <td className="py-1 pr-2"><CheckboxField label={WEEKDAYS[i]} checked={r.on} onChange={(e) => patch(i, { on: e.target.checked })} /></td>
              {FIELDS.map(([field, label]) => (
                <td key={field} className="pr-1">
                  <input aria-label={`${WEEKDAYS[i]} ${label}`} type="time" disabled={!r.on} value={r[field]} onChange={(e) => patch(i, { [field]: e.target.value })} className="rounded-ctl border border-line bg-surface px-1" />
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="text-xs text-muted">Deixe pausa e volta vazias para expediente corrido.</p>
      <div><Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Salvar expediente</Button></div>
    </div>
  )
}

/** Serviços que o profissional faz, com duração e preço próprios (vazio = o do serviço). */
function ServicesEditor({ professional, services, onSaved }: { professional: Professional; services: AgendaService[]; onSaved: (p: Professional) => void }) {
  const [picked, setPicked] = useState(() => Object.fromEntries(professional.services.map((s) => [s.product_id, { duration: s.duration_minutes ? String(s.duration_minutes) : '', price: centsToField(s.price_cents) }])))
  const save = useMutation({
    mutationFn: () => saveProfessionalServices(professional.id, Object.entries(picked).map(([product_id, v]) => ({
      product_id, duration_minutes: v.duration ? Number(v.duration) : null, price_cents: parseMoney(v.price),
    }))),
    onSuccess: (p) => { onSaved(p); toast.success('Serviços salvos') }, onError: fail('Não foi possível salvar os serviços'),
  })
  if (services.length === 0) return <p className="text-sm text-muted">Cadastre serviços em Produtos (tipo serviço) para oferecer na agenda.</p>
  return (
    <div className="flex flex-col gap-2">
      <ul aria-label="Serviços do profissional" className="flex flex-col gap-1">
        {services.map((s) => {
          const own = picked[s.id]
          return (
            <li key={s.id} className="grid items-center gap-2 text-sm sm:grid-cols-[1fr_8rem_8rem]">
              <CheckboxField label={`${s.name} (${s.duration_minutes} min · ${formatCents(s.price_cents)})`} checked={Boolean(own)}
                onChange={(e) => setPicked((m) => { const next = { ...m }; if (e.target.checked) next[s.id] = { duration: '', price: '' }; else delete next[s.id]; return next })} />
              {own && <input aria-label={`${s.name}: duração própria (min)`} placeholder="min" inputMode="numeric" value={own.duration} onChange={(e) => setPicked((m) => ({ ...m, [s.id]: { ...own, duration: e.target.value } }))} className="rounded-ctl border border-line bg-surface px-2 py-1" />}
              {own && <input aria-label={`${s.name}: preço próprio`} placeholder="R$" inputMode="decimal" value={own.price} onChange={(e) => setPicked((m) => ({ ...m, [s.id]: { ...own, price: e.target.value } }))} className="rounded-ctl border border-line bg-surface px-2 py-1" />}
            </li>
          )
        })}
      </ul>
      <div><Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Salvar serviços</Button></div>
    </div>
  )
}

/** Folgas e bloqueios: período no fuso da empresa e motivo. */
function BlocksEditor({ professional, timezone }: { professional: Professional; timezone: string }) {
  const client = useQueryClient()
  const blocks = useQuery({ queryKey: ['agenda', 'blocks', professional.id], queryFn: () => listBlocks(professional.id) })
  const [f, setF] = useState({ date: '', from: '12:00', to: '13:00', until: '', reason: '' })
  const refresh = () => void client.invalidateQueries({ queryKey: ['agenda'] })
  const add = useMutation({
    mutationFn: () => createBlock(professional.id, { starts_at: zonedIso(f.date, f.from, timezone), ends_at: zonedIso(f.until || f.date, f.to, timezone), reason: f.reason.trim() || undefined }),
    onSuccess: () => { refresh(); toast.success('Bloqueio criado') }, onError: fail('Não foi possível bloquear'),
  })
  const remove = useMutation({ mutationFn: deleteBlock, onSuccess: () => { refresh(); toast.success('Bloqueio removido') }, onError: fail('Não foi possível remover') })
  const show = (iso: string) => `${new Date(iso).toLocaleDateString('pt-BR', { timeZone: timezone })} ${clock(iso, timezone)}`
  return (
    <div className="flex flex-col gap-3">
      <div className="grid items-end gap-2 sm:grid-cols-6">
        <TextField label="De (dia)" type="date" value={f.date} onChange={(e) => setF({ ...f, date: e.target.value })} />
        <TextField label="Hora" type="time" value={f.from} onChange={(e) => setF({ ...f, from: e.target.value })} />
        <TextField label="Até (dia)" type="date" value={f.until} onChange={(e) => setF({ ...f, until: e.target.value })} />
        <TextField label="Hora" type="time" value={f.to} onChange={(e) => setF({ ...f, to: e.target.value })} />
        <TextField label="Motivo" value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })} />
        <Button variant="primary" disabled={!f.date} loading={add.isPending} onClick={() => add.mutate()}>Bloquear</Button>
      </div>
      <ul aria-label="Bloqueios" className="flex flex-col gap-1 text-sm">
        {(blocks.data ?? []).length === 0 && <li className="text-muted">Nenhum bloqueio futuro.</li>}
        {(blocks.data ?? []).map((b) => (
          <li key={b.id} className="flex items-center gap-2">{show(b.starts_at)} → {show(b.ends_at)} {b.reason && <span className="text-muted">({b.reason})</span>}
            <Button size="sm" variant="ghost" onClick={() => { if (window.confirm('Remover este bloqueio e liberar o horário?')) remove.mutate(b.id) }}>Remover</Button></li>
        ))}
      </ul>
    </div>
  )
}

/** Identificação profissional: usuário que assina pelo profissional, conselho (CRM, CRO…) e especialidade. */
function IdentityEditor({ professional, onSaved }: { professional: Professional; onSaved: (p: Professional) => void }) {
  const users = useQuery({ queryKey: ['agenda', 'users'], queryFn: listAgendaUsers })
  const [f, setF] = useState({ user_id: professional.user_id ?? '', council: professional.council ?? '', council_number: professional.council_number ?? '',
    council_uf: professional.council_uf ?? '', specialty: professional.specialty ?? '' })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const save = useMutation({
    mutationFn: () => updateProfessional(professional.id, { user_id: f.user_id || null, council: f.council.trim().toUpperCase() || null, council_number: f.council_number.trim() || null,
      council_uf: f.council_uf.trim().toUpperCase() || null, specialty: f.specialty.trim() || null }),
    onSuccess: (p) => { onSaved(p); toast.success('Identificação salva') }, onError: fail('Não foi possível salvar'),
  })
  return (
    <div className="grid items-end gap-3 sm:grid-cols-6">
      <div className="sm:col-span-2"><SelectField label="Usuário (assina e vê a própria agenda)" value={f.user_id} onChange={set('user_id')}
        options={[{ value: '', label: 'Nenhum' }, ...(users.data ?? []).map((u) => ({ value: u.id, label: u.name }))]} /></div>
      <TextField label="Conselho" placeholder="CRM" value={f.council} onChange={set('council')} />
      <TextField label="Número" value={f.council_number} onChange={set('council_number')} />
      <TextField label="UF" maxLength={2} value={f.council_uf} onChange={set('council_uf')} />
      <TextField label="Especialidade" value={f.specialty} onChange={set('specialty')} />
      <div><Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Salvar identificação</Button></div>
    </div>
  )
}

/** Agendamento online da filial: liga/desliga o link público, endereço, regras e lembrete por e-mail. */
function OnlineSection({ branchId }: { branchId: string }) {
  const client = useQueryClient()
  const settings = useQuery({ queryKey: ['agenda', 'online', branchId], queryFn: () => getOnlineSettings(branchId) })
  return settings.data ? <OnlineForm branchId={branchId} initial={settings.data} onSaved={(next) => client.setQueryData(['agenda', 'online', branchId], next)} /> : null
}

function OnlineForm({ branchId, initial, onSaved }: { branchId: string; initial: OnlineSettings; onSaved: (s: OnlineSettings) => void }) {
  const [f, setF] = useState({ slug: initial.slug ?? '', notice: String(initial.min_notice_minutes), days: String(initial.max_days), cancel: String(initial.cancel_until_minutes), reminder: String(initial.reminder_hours) })
  const save = useMutation({
    mutationFn: (enabled: boolean) => saveOnlineSettings({ branch_id: branchId, enabled, slug: f.slug.trim() || undefined, min_notice_minutes: Number(f.notice),
      max_days: Number(f.days), cancel_until_minutes: Number(f.cancel), reminder_hours: Number(f.reminder) }),
    onSuccess: (next) => { onSaved(next); setF((x) => ({ ...x, slug: next.slug ?? '' })); toast.success(next.enabled ? 'Agendamento online ligado' : 'Agendamento online desligado') },
    onError: fail('Não foi possível salvar'),
  })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  return (
    <Section title="Agendamento online" description="Link público para o cliente marcar sozinho, com confirmação e lembrete por e-mail. Só aparecem os profissionais que atendem online.">
      <div className="flex flex-col gap-3">
        {initial.url ? (
          <p className="flex flex-wrap items-center gap-2 text-sm">Link: <a href={initial.url} target="_blank" rel="noreferrer" className="break-all text-accent hover:underline">{initial.url}</a>
            <Button size="sm" onClick={() => { void navigator.clipboard?.writeText(initial.url!); toast.success('Link copiado') }}>Copiar</Button></p>
        ) : <p className="text-sm text-muted">Desligado nesta filial.</p>}
        <div className="grid items-end gap-3 sm:grid-cols-5">
          <TextField label="Endereço (opcional)" placeholder="minha-loja" value={f.slug} onChange={set('slug')} />
          <TextField label="Antecedência mínima (min)" inputMode="numeric" value={f.notice} onChange={set('notice')} />
          <TextField label="Até quantos dias à frente" inputMode="numeric" value={f.days} onChange={set('days')} />
          <TextField label="Cancelar até (min antes)" inputMode="numeric" value={f.cancel} onChange={set('cancel')} />
          <TextField label="Lembrete (horas antes; 0 = não)" inputMode="numeric" value={f.reminder} onChange={set('reminder')} />
        </div>
        <div className="flex gap-2">
          <Button variant="primary" loading={save.isPending && save.variables} onClick={() => save.mutate(true)}>{initial.enabled ? 'Salvar' : 'Ligar agendamento online'}</Button>
          {initial.enabled && <Button variant="ghost" loading={save.isPending && !save.variables} onClick={() => save.mutate(false)}>Desligar</Button>}
        </div>
      </div>
    </Section>
  )
}

/** Configuração da agenda: profissionais por filial (expediente, serviços, bloqueios), duração dos serviços e intervalo dos horários. */
export default function AgendaSettingsPage() {
  const client = useQueryClient()
  const timezone = useAuthStore((s) => s.user?.profile.timezone) ?? 'America/Sao_Paulo'
  const branches = useBranches()
  const [branch, setBranch] = useState('')
  const branchId = branch || branches.data?.[0]?.id || ''
  const professionals = useQuery({ queryKey: ['agenda', 'professionals', branchId], queryFn: () => listProfessionals(branchId), enabled: branchId !== '' })
  const services = useQuery({ queryKey: ['agenda', 'services'], queryFn: listServices })
  const [selectedId, setSelectedId] = useState('')
  const [name, setName] = useState('')
  const [slot, setSlot] = useState('15')
  const [durations, setDurations] = useState<Record<string, string>>({})
  const selected = professionals.data?.find((p) => p.id === selectedId) ?? professionals.data?.[0]
  const put = (p: Professional) => client.setQueryData<Professional[]>(['agenda', 'professionals', branchId], (list) => list?.map((x) => (x.id === p.id ? p : x)))
  const create = useMutation({
    mutationFn: () => createProfessional({ branch_id: branchId, name: name.trim() }),
    onSuccess: (p) => { void client.invalidateQueries({ queryKey: ['agenda'] }); setSelectedId(p.id); setName(''); toast.success('Profissional cadastrado', 'Expediente inicial: segunda a sábado, 9h às 18h.') },
    onError: fail('Não foi possível cadastrar'),
  })
  const edit = useMutation({ mutationFn: (v: { id: string; input: Parameters<typeof updateProfessional>[1] }) => updateProfessional(v.id, v.input), onSuccess: put, onError: fail('Não foi possível salvar') })
  const saveDuration = useMutation({
    mutationFn: (v: { id: string; minutes: number }) => saveServiceDuration(v.id, v.minutes),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['agenda', 'services'] }); toast.success('Duração salva') }, onError: fail('Não foi possível salvar a duração'),
  })
  const saveSlotMinutes = useMutation({ mutationFn: () => saveSlot(Number(slot)), onSuccess: () => toast.success('Intervalo salvo'), onError: fail('Não foi possível salvar') })

  return (
    <>
      <PageHeader title="Configurações da agenda" breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Agenda', to: '/agenda' }, { label: 'Configurações' }]} />
      <div className="flex max-w-5xl flex-col gap-6">
        <Section title="Profissionais">
          <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-end gap-3">
              <div className="w-56"><SelectField label="Filial" value={branchId} onChange={(e) => { setBranch(e.target.value); setSelectedId('') }} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
              <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); if (name.trim().length >= 2) create.mutate() }}>
                <TextField label="Novo profissional" value={name} onChange={(e) => setName(e.target.value)} />
                <Button type="submit" variant="primary" disabled={name.trim().length < 2} loading={create.isPending}>Adicionar</Button>
              </form>
            </div>
            <ul aria-label="Profissionais" className="flex flex-wrap gap-2">
              {(professionals.data ?? []).map((p) => (
                <li key={p.id}><Button variant={p.id === selected?.id ? 'primary' : 'secondary'} onClick={() => setSelectedId(p.id)}>
                  <span aria-hidden className="mr-1 inline-block size-3 rounded-full" style={{ background: p.color }} />{p.name}{!p.active && <Badge tone="neutral">inativo</Badge>}</Button></li>
              ))}
            </ul>
          </div>
        </Section>
        {selected && (
          <Section key={selected.id} title={selected.name}>
            <div className="flex flex-col gap-6">
              <div className="flex flex-wrap items-end gap-3">
                <label className="flex flex-col gap-1 text-sm">Cor<input aria-label="Cor" type="color" value={selected.color} onChange={(e) => edit.mutate({ id: selected.id, input: { color: e.target.value } })} className="h-9 w-14" /></label>
                <CheckboxField label="Ativo (aparece na agenda)" checked={selected.active} onChange={(e) => edit.mutate({ id: selected.id, input: { active: e.target.checked } })} />
                <CheckboxField label="Atende pelo agendamento online" checked={selected.online} onChange={(e) => edit.mutate({ id: selected.id, input: { online: e.target.checked } })} />
              </div>
              <div><h3 className="mb-2 text-sm font-semibold">Identificação</h3><IdentityEditor professional={selected} onSaved={put} /></div>
              <div><h3 className="mb-2 text-sm font-semibold">Expediente</h3><HoursEditor professional={selected} onSaved={put} /></div>
              <div><h3 className="mb-2 text-sm font-semibold">Serviços</h3><ServicesEditor professional={selected} services={services.data ?? []} onSaved={put} /></div>
              <div><h3 className="mb-2 text-sm font-semibold">Folgas e bloqueios</h3><BlocksEditor professional={selected} timezone={timezone} /></div>
            </div>
          </Section>
        )}
        <Section title="Duração dos serviços" description="Tempo padrão de cada serviço na agenda (o profissional pode ter o seu).">
          <ul className="flex flex-col gap-2">
            {(services.data ?? []).map((s) => (
              <li key={s.id} className="flex items-end gap-2">
                <TextField label={`${s.name} (min)`} inputMode="numeric" value={durations[s.id] ?? String(s.duration_minutes)} onChange={(e) => setDurations((m) => ({ ...m, [s.id]: e.target.value }))} />
                <Button disabled={!Number(durations[s.id])} loading={saveDuration.isPending && saveDuration.variables?.id === s.id} onClick={() => saveDuration.mutate({ id: s.id, minutes: Number(durations[s.id]) })}>Salvar</Button>
              </li>
            ))}
          </ul>
        </Section>
        {branchId && <OnlineSection key={branchId} branchId={branchId} />}
        <Section title="Intervalo dos horários" description="De quanto em quanto tempo a agenda oferece horários livres.">
          <form className="flex items-end gap-3" onSubmit={(e) => { e.preventDefault(); saveSlotMinutes.mutate() }}>
            <div className="w-40"><SelectField label="Intervalo" value={slot} onChange={(e) => setSlot(e.target.value)} options={['5', '10', '15', '20', '30', '60'].map((m) => ({ value: m, label: `${m} min` }))} /></div>
            <Button type="submit" variant="primary" loading={saveSlotMinutes.isPending}>Salvar</Button>
          </form>
        </Section>
      </div>
    </>
  )
}
