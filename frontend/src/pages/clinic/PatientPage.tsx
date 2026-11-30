import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import type { ReactNode } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { FormField, SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { STATUS_LABEL } from '../../features/agenda/api'
import { addRecord, age, createCard, getPatient, KIND_LABEL, listCards, listInsurers, listRecords, PRINTABLE, SEX_LABEL, updateCard, updatePatient } from '../../features/clinic/api'
import type { ClinicalRecord, PatientDetail, PatientInput, PrescriptionItem, RecordBody, RecordKind, Sex } from '../../features/clinic/api'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const when = (iso: string) => new Date(iso).toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
const BLOOD = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']

function TextArea({ label, value, onChange, rows = 4 }: { label: string; value: string; onChange: (v: string) => void; rows?: number }) {
  const id = useId()
  return (
    <FormField label={label} htmlFor={id}>
      <textarea id={id} rows={rows} value={value} onChange={(e) => onChange(e.target.value)} className="w-full rounded-ctl border border-line bg-surface p-2 text-sm" />
    </FormField>
  )
}

/** Ficha: dados pessoais (recepção) e de saúde (só com acesso ao prontuário). */
function PatientForm({ patient, onSaved }: { patient: PatientDetail; onSaved: (p: PatientDetail) => void }) {
  const h = patient.health
  const [f, setF] = useState({
    name: patient.name, social_name: patient.social_name ?? '', document: patient.document ?? '', phone: patient.phone ?? '', email: patient.email ?? '',
    birth_date: patient.birth_date ?? '', sex: patient.sex ?? '', blood_type: h?.blood_type ?? '', allergies: h?.allergies ?? '', conditions: h?.conditions ?? '',
    medications: h?.medications ?? '', contact_name: h?.emergency_contact?.name ?? '', contact_phone: h?.emergency_contact?.phone ?? '', notes: h?.notes ?? '',
  })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const save = useMutation({
    mutationFn: () => {
      const input: PatientInput = { name: f.name.trim(), social_name: f.social_name || null, document: f.document || null, phone: f.phone || null, email: f.email || null,
        birth_date: f.birth_date || null, sex: (f.sex || null) as Sex | null }
      if (h) {
        Object.assign(input, { blood_type: f.blood_type || null, allergies: f.allergies || null, conditions: f.conditions || null, medications: f.medications || null,
          emergency_contact: { name: f.contact_name || null, phone: f.contact_phone || null }, notes: f.notes || null })
      }
      return updatePatient(patient.id, input)
    },
    onSuccess: (p) => { onSaved(p); toast.success('Ficha salva') }, onError: fail('Não foi possível salvar a ficha'),
  })
  return (
    <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <div className="grid gap-3 sm:grid-cols-3">
        <TextField label="Nome completo" value={f.name} onChange={set('name')} />
        <TextField label="Nome social" value={f.social_name} onChange={set('social_name')} />
        <TextField label="CPF" inputMode="numeric" value={f.document} onChange={set('document')} />
        <TextField label="Nascimento" type="date" value={f.birth_date} onChange={set('birth_date')} />
        <SelectField label="Sexo" value={f.sex} onChange={set('sex')} options={[{ value: '', label: 'Não informado' }, ...Object.entries(SEX_LABEL).map(([value, label]) => ({ value, label }))]} />
        <TextField label="Celular" inputMode="tel" value={f.phone} onChange={set('phone')} />
        <TextField label="E-mail" type="email" value={f.email} onChange={set('email')} />
      </div>
      {h && (
        <fieldset className="grid gap-3 rounded-card border border-line p-3 sm:grid-cols-3">
          <legend className="px-1 text-sm font-semibold">Saúde (sigiloso)</legend>
          <SelectField label="Tipo sanguíneo" value={f.blood_type} onChange={set('blood_type')} options={[{ value: '', label: 'Não informado' }, ...BLOOD.map((b) => ({ value: b, label: b }))]} />
          <TextField label="Contato de emergência" value={f.contact_name} onChange={set('contact_name')} />
          <TextField label="Telefone de emergência" inputMode="tel" value={f.contact_phone} onChange={set('contact_phone')} />
          <TextArea label="Alergias" rows={2} value={f.allergies} onChange={(v) => setF((x) => ({ ...x, allergies: v }))} />
          <TextArea label="Doenças e condições" rows={2} value={f.conditions} onChange={(v) => setF((x) => ({ ...x, conditions: v }))} />
          <TextArea label="Medicamentos em uso" rows={2} value={f.medications} onChange={(v) => setF((x) => ({ ...x, medications: v }))} />
          <div className="sm:col-span-3"><TextArea label="Observações" rows={2} value={f.notes} onChange={(v) => setF((x) => ({ ...x, notes: v }))} /></div>
        </fieldset>
      )}
      <div><Button type="submit" variant="primary" loading={save.isPending}>Salvar ficha</Button></div>
    </form>
  )
}

const EMPTY_ITEM: PrescriptionItem = { medication: '', dosage: '', instructions: '' }

/** Novo registro do prontuário (fica assinado e não pode ser alterado: correção é por adendo). */
function NewRecord({ patientId, appointmentId, onSaved }: { patientId: string; appointmentId?: string; onSaved: () => void }) {
  const [kind, setKind] = useState<Exclude<RecordKind, 'addendum'>>('evolution')
  const [text, setText] = useState('')
  const [items, setItems] = useState<PrescriptionItem[]>([{ ...EMPTY_ITEM }])
  const [exams, setExams] = useState('')
  const [days, setDays] = useState('')
  const [cid, setCid] = useState('')
  const reset = () => { setText(''); setItems([{ ...EMPTY_ITEM }]); setExams(''); setDays(''); setCid('') }
  const body = (): RecordBody => {
    if (kind === 'prescription') return { items: items.filter((i) => i.medication.trim()), text }
    if (kind === 'exam_request') return { items: exams.split('\n').map((x) => x.trim()).filter(Boolean), text }
    if (kind === 'certificate') return { days: Number(days) || 0, cid: cid.trim() || null, text }
    return { text }
  }
  const save = useMutation({
    mutationFn: () => addRecord(patientId, { kind, body: body(), appointment_id: appointmentId }),
    onSuccess: () => { reset(); onSaved(); toast.success(`${KIND_LABEL[kind]} registrada`) }, onError: fail('Não foi possível registrar'),
  })
  const patch = (i: number, next: Partial<PrescriptionItem>) => setItems((list) => list.map((x, j) => (j === i ? { ...x, ...next } : x)))
  return (
    <div className="flex flex-col gap-3">
      <div className="w-56">
        <SelectField label="Tipo" value={kind} onChange={(e) => setKind(e.target.value as typeof kind)}
          options={(Object.keys(KIND_LABEL) as RecordKind[]).filter((k) => k !== 'addendum').map((k) => ({ value: k, label: KIND_LABEL[k] }))} />
      </div>
      {kind === 'prescription' && (
        <ul aria-label="Medicamentos" className="flex flex-col gap-2">
          {items.map((item, i) => (
            <li key={i} className="grid gap-2 sm:grid-cols-[2fr_1fr_2fr_auto]">
              <TextField label={`Medicamento ${i + 1}`} value={item.medication} onChange={(e) => patch(i, { medication: e.target.value })} />
              <TextField label="Quantidade" value={item.dosage} onChange={(e) => patch(i, { dosage: e.target.value })} />
              <TextField label="Como usar" value={item.instructions} onChange={(e) => patch(i, { instructions: e.target.value })} />
              <Button size="sm" variant="ghost" className="self-end" aria-label={`Remover medicamento ${i + 1}`} disabled={items.length === 1} onClick={() => setItems((l) => l.filter((_, j) => j !== i))}>Remover</Button>
            </li>
          ))}
          <li><Button size="sm" onClick={() => setItems((l) => [...l, { ...EMPTY_ITEM }])}>+ Medicamento</Button></li>
        </ul>
      )}
      {kind === 'exam_request' && <TextArea label="Exames (um por linha)" value={exams} onChange={setExams} />}
      {kind === 'certificate' && (
        <div className="grid gap-3 sm:grid-cols-3">
          <TextField label="Dias de afastamento" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} />
          <TextField label="CID (com autorização do paciente)" value={cid} onChange={(e) => setCid(e.target.value)} />
        </div>
      )}
      <TextArea label={kind === 'evolution' || kind === 'anamnesis' ? 'Registro' : 'Observações'} rows={kind === 'evolution' || kind === 'anamnesis' ? 6 : 3} value={text} onChange={setText} />
      <p className="text-xs text-muted">Depois de registrado, não pode ser alterado nem excluído — correções entram como adendo.</p>
      <div><Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Registrar</Button></div>
    </div>
  )
}

function Body({ record }: { record: ClinicalRecord }) {
  const b = record.body
  const lines: ReactNode[] = []
  if (record.kind === 'prescription') {
    lines.push(<ol key="i" className="list-decimal pl-5">{(b.items as PrescriptionItem[] ?? []).map((i, n) => <li key={n}><strong>{i.medication}</strong>{i.dosage && ` — ${i.dosage}`}{i.instructions && <span className="block text-muted">{i.instructions}</span>}</li>)}</ol>)
  }
  if (record.kind === 'exam_request') lines.push(<ul key="e" className="list-disc pl-5">{(b.items as string[] ?? []).map((x, n) => <li key={n}>{x}</li>)}</ul>)
  if (record.kind === 'certificate') lines.push(<p key="d">{b.days ? `${b.days} dia(s) de afastamento` : 'Atestado de comparecimento'}{b.cid ? ` · CID ${b.cid}` : ''}</p>)
  if (b.text) lines.push(<p key="t" className="whitespace-pre-wrap">{b.text}</p>)
  return <div className="flex flex-col gap-1">{lines}</div>
}

/** Linha do tempo do prontuário: registros com seus adendos, imprimir documentos e incluir adendo. */
function Timeline({ patientId, records, onSaved }: { patientId: string; records: ClinicalRecord[]; onSaved: () => void }) {
  const [amending, setAmending] = useState<string | null>(null)
  const [text, setText] = useState('')
  const add = useMutation({
    mutationFn: () => addRecord(patientId, { kind: 'addendum', amends_id: amending!, body: { text } }),
    onSuccess: () => { setAmending(null); setText(''); onSaved(); toast.success('Adendo registrado') }, onError: fail('Não foi possível registrar o adendo'),
  })
  const roots = records.filter((r) => !r.amends_id)
  if (roots.length === 0) return <p className="text-sm text-muted">Nenhum registro no prontuário.</p>
  return (
    <ol aria-label="Prontuário" className="flex flex-col gap-3">
      {roots.map((r) => (
        <li key={r.id} className="flex flex-col gap-2 rounded-card border border-line p-3 text-sm">
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone="accent">{r.kind_label}</Badge>
            <span className="text-muted">{when(r.created_at)} · {r.signature.name}{r.signature.council ? ` (${r.signature.council})` : ''}</span>
            <span className="ml-auto flex gap-2">
              {PRINTABLE.includes(r.kind) && <a className="text-accent hover:underline" href={`/clinic/records/${r.id}/print`} target="_blank" rel="noreferrer">Imprimir</a>}
              <Button size="sm" variant="ghost" onClick={() => { setAmending(r.id); setText('') }}>Adendo</Button>
            </span>
          </div>
          <Body record={r} />
          {records.filter((a) => a.amends_id === r.id).sort((x, y) => x.created_at.localeCompare(y.created_at)).map((a) => (
            <div key={a.id} className="ml-4 border-l-2 border-line pl-3">
              <p className="text-xs text-muted">Adendo · {when(a.created_at)} · {a.signature.name}</p>
              <p className="whitespace-pre-wrap">{a.body.text}</p>
            </div>
          ))}
          {amending === r.id && (
            <div className="ml-4 flex flex-col gap-2">
              <TextArea label="Adendo" rows={3} value={text} onChange={setText} />
              <div className="flex gap-2"><Button size="sm" variant="primary" disabled={!text.trim()} loading={add.isPending} onClick={() => add.mutate()}>Registrar adendo</Button><Button size="sm" onClick={() => setAmending(null)}>Voltar</Button></div>
            </div>
          )}
        </li>
      ))}
    </ol>
  )
}

/** Carteirinhas de convênio do paciente (para agendar por convênio). */
function Cards({ patientId }: { patientId: string }) {
  const client = useQueryClient()
  const cards = useQuery({ queryKey: ['clinic', 'cards', patientId], queryFn: () => listCards(patientId) })
  const insurers = useQuery({ queryKey: ['clinic', 'insurers'], queryFn: listInsurers })
  const [f, setF] = useState({ insurer: '', plan: '', number: '', valid: '' })
  const refresh = () => void client.invalidateQueries({ queryKey: ['clinic', 'cards'] })
  const add = useMutation({
    mutationFn: () => createCard(patientId, { plan_id: f.plan, number: f.number.trim(), valid_until: f.valid || null }),
    onSuccess: () => { refresh(); setF({ insurer: '', plan: '', number: '', valid: '' }); toast.success('Carteirinha cadastrada') }, onError: fail('Não foi possível cadastrar'),
  })
  const toggle = useMutation({ mutationFn: (v: { id: string; active: boolean }) => updateCard(v.id, { active: v.active }), onSuccess: refresh, onError: fail('Não foi possível salvar') })
  const active = (insurers.data ?? []).filter((i) => i.active)
  const plans = active.find((i) => i.id === f.insurer)?.plans.filter((p) => p.active) ?? []
  return (
    <div className="flex flex-col gap-3 text-sm">
      {(cards.data ?? []).length === 0 ? <p className="text-muted">Particular (sem convênio).</p> : (
        <ul aria-label="Carteirinhas" className="flex flex-col gap-1">
          {cards.data!.map((c) => (
            <li key={c.id} className={`flex flex-wrap items-center gap-2 ${c.active ? '' : 'opacity-60'}`}>
              <strong>{c.insurer}</strong> {c.plan} · nº {c.number}{c.valid_until && ` · validade ${new Date(`${c.valid_until}T12:00:00`).toLocaleDateString('pt-BR')}`}
              <Button size="sm" variant="ghost" onClick={() => toggle.mutate({ id: c.id, active: !c.active })}>{c.active ? 'Desativar' : 'Reativar'}</Button>
            </li>
          ))}
        </ul>
      )}
      {active.length > 0 && (
        <div className="grid items-end gap-2">
          <SelectField label="Operadora" value={f.insurer} onChange={(e) => setF({ ...f, insurer: e.target.value, plan: '' })} options={[{ value: '', label: 'Escolha' }, ...active.map((i) => ({ value: i.id, label: i.name }))]} />
          {f.insurer && <SelectField label="Plano" value={f.plan} onChange={(e) => setF({ ...f, plan: e.target.value })} options={[{ value: '', label: 'Escolha' }, ...plans.map((p) => ({ value: p.id, label: p.name }))]} />}
          {f.plan && (
            <>
              <TextField label="Número da carteirinha" value={f.number} onChange={(e) => setF({ ...f, number: e.target.value })} />
              <TextField label="Validade" type="date" value={f.valid} onChange={(e) => setF({ ...f, valid: e.target.value })} />
              <Button variant="primary" disabled={!f.number.trim()} loading={add.isPending} onClick={() => add.mutate()}>Adicionar carteirinha</Button>
            </>
          )}
        </div>
      )}
    </div>
  )
}

/** Paciente: ficha, atendimentos da agenda e prontuário (para quem tem acesso). */
export default function PatientPage() {
  const { id = '' } = useParams()
  const [search] = useSearchParams()
  const appointmentId = search.get('appointment') ?? undefined
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const clinical = can(user, 'clinic.records')
  const patient = useQuery({ queryKey: ['clinic', 'patient', id], queryFn: () => getPatient(id) })
  const records = useQuery({ queryKey: ['clinic', 'records', id], queryFn: () => listRecords(id), enabled: clinical })
  const [today] = useState(() => new Date())
  if (patient.isLoading) return <LoadingState />
  if (patient.isError || !patient.data) return <ErrorState onRetry={() => void patient.refetch()} />
  const p = patient.data
  const years = age(p.birth_date, today)

  return (
    <>
      <PageHeader title={p.social_name || p.name} description={[years !== null ? `${years} anos` : null, p.phone].filter(Boolean).join(' · ')}
        breadcrumbs={[{ label: 'Pacientes', to: '/clinic/patients' }, { label: p.social_name || p.name }]} />
      {p.health?.allergies && <p role="alert" className="mb-4 rounded-ctl bg-danger-soft p-2 text-sm font-medium">Alergias: {p.health.allergies}</p>}
      <div className="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <div className="flex flex-col gap-6">
          {clinical && (
            <>
              <Section title="Novo registro"><NewRecord patientId={p.id} appointmentId={appointmentId} onSaved={() => void client.invalidateQueries({ queryKey: ['clinic', 'records', id] })} /></Section>
              <Section title="Prontuário">
                {records.isLoading ? <LoadingState /> : records.isError ? <ErrorState onRetry={() => void records.refetch()} /> : (
                  <Timeline patientId={p.id} records={records.data ?? []} onSaved={() => void client.invalidateQueries({ queryKey: ['clinic', 'records', id] })} />
                )}
              </Section>
            </>
          )}
          <Section title="Ficha"><PatientForm key={p.id} patient={p} onSaved={(next) => client.setQueryData(['clinic', 'patient', id], next)} /></Section>
        </div>
        <div className="flex flex-col gap-6">
        <Section title="Convênio"><Cards patientId={p.id} /></Section>
        <Section title="Atendimentos">
          {p.appointments.length === 0 ? <p className="text-sm text-muted">Nenhum agendamento.</p> : (
            <ul className="flex flex-col gap-2 text-sm">
              {p.appointments.map((a) => <li key={a.id} className="flex flex-wrap gap-2">{when(a.starts_at)} · {a.service} <Badge tone="neutral">{STATUS_LABEL[a.status]}</Badge></li>)}
            </ul>
          )}
        </Section>
        </div>
      </div>
    </>
  )
}
