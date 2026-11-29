import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, FormField, SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { STATUS_LABEL } from '../../features/agenda/api'
import { addPetRecord, CLINICAL, dateBR, getPet, petAge, RECORD_KINDS, SIZES, SPECIES, updatePet } from '../../features/pet/api'
import type { PetDetail, PetRecord, PetRecordKind, Species } from '../../features/pet/api'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)

function TextArea({ label, value, onChange, rows = 3 }: { label: string; value: string; onChange: (v: string) => void; rows?: number }) {
  const id = useId()
  return <FormField label={label} htmlFor={id}><textarea id={id} rows={rows} value={value} onChange={(e) => onChange(e.target.value)} className="w-full rounded-ctl border border-line bg-surface p-2 text-sm" /></FormField>
}

/** Ficha do pet (dados, porte, peso, microchip, alergias). */
function PetForm({ pet, onSaved }: { pet: PetDetail; onSaved: (p: PetDetail) => void }) {
  const [f, setF] = useState({ name: pet.name, species: pet.species, breed: pet.breed ?? '', sex: pet.sex ?? '', birth_date: pet.birth_date ?? '', neutered: pet.neutered,
    color: pet.color ?? '', size: pet.size ?? '', microchip: pet.microchip ?? '', allergies: pet.allergies ?? '', notes: pet.notes ?? '', deceased_on: pet.deceased_on ?? '' })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const save = useMutation({
    mutationFn: () => updatePet(pet.id, { name: f.name.trim(), species: f.species as Species, breed: f.breed || null, sex: (f.sex || null) as PetDetail['sex'], birth_date: f.birth_date || null,
      neutered: f.neutered, color: f.color || null, size: (f.size || null) as PetDetail['size'], microchip: f.microchip || null, allergies: f.allergies || null, notes: f.notes || null,
      deceased_on: f.deceased_on || null }),
    onSuccess: (p) => { onSaved(p); toast.success('Ficha salva') }, onError: fail('Não foi possível salvar'),
  })
  return (
    <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <div className="grid gap-3 sm:grid-cols-4">
        <TextField label="Nome" value={f.name} onChange={set('name')} />
        <SelectField label="Espécie" value={f.species} onChange={set('species')} options={Object.entries(SPECIES).map(([value, label]) => ({ value, label }))} />
        <TextField label="Raça" value={f.breed} onChange={set('breed')} />
        <SelectField label="Sexo" value={f.sex} onChange={set('sex')} options={[{ value: '', label: '—' }, { value: 'male', label: 'Macho' }, { value: 'female', label: 'Fêmea' }]} />
        <TextField label="Nascimento" type="date" value={f.birth_date} onChange={set('birth_date')} />
        <SelectField label="Porte" value={f.size} onChange={set('size')} options={[{ value: '', label: '—' }, ...Object.entries(SIZES).map(([value, label]) => ({ value, label }))]} />
        <TextField label="Pelagem" value={f.color} onChange={set('color')} />
        <TextField label="Microchip" inputMode="numeric" value={f.microchip} onChange={set('microchip')} />
        <CheckboxField label="Castrado" checked={f.neutered} onChange={(e) => setF((x) => ({ ...x, neutered: e.target.checked }))} />
        <TextField label="Falecimento" type="date" value={f.deceased_on} onChange={set('deceased_on')} />
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <TextArea label="Alergias" rows={2} value={f.allergies} onChange={(v) => setF((x) => ({ ...x, allergies: v }))} />
        <TextArea label="Observações (temperamento, cuidados no banho…)" rows={2} value={f.notes} onChange={(v) => setF((x) => ({ ...x, notes: v }))} />
      </div>
      <div><Button type="submit" variant="primary" loading={save.isPending}>Salvar ficha</Button></div>
    </form>
  )
}

/** Novo registro: o veterinário registra tudo; a equipe, banho/tosa e anotações. */
function NewRecord({ petId, clinical, appointmentId, onSaved }: { petId: string; clinical: boolean; appointmentId?: string; onSaved: () => void }) {
  const kinds = (Object.keys(RECORD_KINDS) as PetRecordKind[]).filter((k) => clinical || !CLINICAL.includes(k))
  const [kind, setKind] = useState<PetRecordKind>(kinds[0])
  const [f, setF] = useState({ text: '', product: '', batch: '', next: '', weight: '', performed: '', medication: '', dosage: '', instructions: '' })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const dose = kind === 'vaccine' || kind === 'deworming'
  const save = useMutation({
    mutationFn: () => addPetRecord(petId, {
      kind, appointment_id: appointmentId, performed_on: f.performed || undefined, next_due_on: dose && f.next ? f.next : undefined,
      body: { text: f.text, ...(dose ? { product: f.product, batch: f.batch || null } : {}), ...(f.weight ? { weight_kg: Number(f.weight.replace(',', '.')) } : {}),
        ...(kind === 'prescription' ? { items: [{ medication: f.medication, dosage: f.dosage, instructions: f.instructions }] } : {}) },
    }),
    onSuccess: () => { setF({ text: '', product: '', batch: '', next: '', weight: '', performed: '', medication: '', dosage: '', instructions: '' }); onSaved(); toast.success(`${RECORD_KINDS[kind]} registrada`) },
    onError: fail('Não foi possível registrar'),
  })
  return (
    <div className="flex flex-col gap-3">
      <div className="grid gap-3 sm:grid-cols-4">
        <SelectField label="Tipo" value={kind} onChange={(e) => setKind(e.target.value as PetRecordKind)} options={kinds.map((k) => ({ value: k, label: RECORD_KINDS[k] }))} />
        <TextField label="Data" type="date" value={f.performed} onChange={set('performed')} />
        {clinical && <TextField label="Peso (kg)" inputMode="decimal" value={f.weight} onChange={set('weight')} />}
      </div>
      {dose && (
        <div className="grid gap-3 sm:grid-cols-3">
          <TextField label={kind === 'vaccine' ? 'Vacina' : 'Vermífugo'} value={f.product} onChange={set('product')} />
          <TextField label="Lote" value={f.batch} onChange={set('batch')} />
          <TextField label="Próxima dose" type="date" value={f.next} onChange={set('next')} />
        </div>
      )}
      {kind === 'prescription' && (
        <div className="grid gap-3 sm:grid-cols-3">
          <TextField label="Medicamento" value={f.medication} onChange={set('medication')} />
          <TextField label="Quantidade" value={f.dosage} onChange={set('dosage')} />
          <TextField label="Como usar" value={f.instructions} onChange={set('instructions')} />
        </div>
      )}
      <TextArea label={dose || kind === 'prescription' ? 'Observações' : 'Registro'} rows={dose ? 2 : 4} value={f.text} onChange={(v) => setF((x) => ({ ...x, text: v }))} />
      <div><Button variant="primary" loading={save.isPending} onClick={() => save.mutate()}>Registrar</Button></div>
    </div>
  )
}

function RecordItem({ r }: { r: PetRecord }) {
  return (
    <li className="flex flex-col gap-1 rounded-card border border-line p-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <Badge tone={r.kind === 'vaccine' || r.kind === 'deworming' ? 'success' : r.kind === 'grooming' ? 'neutral' : 'accent'}>{r.kind_label}</Badge>
        <span className="text-muted">{dateBR(r.performed_on)} · {r.signature.name}{r.signature.council ? ` (${r.signature.council})` : ''}</span>
        {r.body.weight_kg && <span className="text-muted">· {r.body.weight_kg.toLocaleString('pt-BR')} kg</span>}
      </div>
      {r.body.product && <p><strong>{r.body.product}</strong>{r.body.batch ? ` · lote ${r.body.batch}` : ''}{r.next_due_on ? ` · próxima dose ${dateBR(r.next_due_on)}` : ''}</p>}
      {r.body.items?.map((i, n) => <p key={n}><strong>{i.medication}</strong>{i.dosage && ` — ${i.dosage}`}{i.instructions && ` · ${i.instructions}`}</p>)}
      {r.body.text && <p className="whitespace-pre-wrap">{r.body.text}</p>}
    </li>
  )
}

/** Pet: ficha, carteira de vacinação, prontuário e atendimentos. */
export default function PetPage() {
  const { id = '' } = useParams()
  const [search] = useSearchParams()
  const client = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const clinical = can(user, 'pet.records')
  const pet = useQuery({ queryKey: ['pet', 'pet', id], queryFn: () => getPet(id) })
  const [today] = useState(() => new Date())
  if (pet.isLoading) return <LoadingState />
  if (pet.isError || !pet.data) return <ErrorState onRetry={() => void pet.refetch()} />
  const p = pet.data
  const doses = p.records.filter((r) => r.kind === 'vaccine' || r.kind === 'deworming')
  const refresh = () => void client.invalidateQueries({ queryKey: ['pet', 'pet', id] })
  const subtitle = [SPECIES[p.species], p.breed, petAge(p.birth_date, today), p.weight_kg && `${Number(p.weight_kg).toLocaleString('pt-BR')} kg`, p.tutor && `Tutor: ${p.tutor.name}${p.tutor.phone ? ` (${p.tutor.phone})` : ''}`].filter(Boolean).join(' · ')

  return (
    <>
      <PageHeader title={p.name} description={subtitle} breadcrumbs={[{ label: 'Pets', to: '/pet/pets' }, { label: p.name }]} />
      {p.deceased_on && <p className="mb-4 rounded-ctl bg-surface-2 p-2 text-sm">Falecido em {dateBR(p.deceased_on)}.</p>}
      {p.allergies && <p role="alert" className="mb-4 rounded-ctl bg-danger-soft p-2 text-sm font-medium">Alergias: {p.allergies}</p>}
      <div className="grid gap-6 xl:grid-cols-[1fr_24rem]">
        <div className="flex flex-col gap-6">
          {!p.deceased_on && <Section title="Novo registro"><NewRecord petId={p.id} clinical={clinical} appointmentId={search.get('appointment') ?? undefined} onSaved={refresh} /></Section>}
          <Section title={clinical ? 'Prontuário' : 'Histórico'}>
            {p.records.length === 0 ? <p className="text-sm text-muted">Nenhum registro.</p> : <ol aria-label="Histórico do pet" className="flex flex-col gap-2">{p.records.map((r) => <RecordItem key={r.id} r={r} />)}</ol>}
          </Section>
          <Section title="Ficha"><PetForm key={p.id} pet={p} onSaved={(next) => client.setQueryData(['pet', 'pet', id], next)} /></Section>
        </div>
        <div className="flex flex-col gap-6">
          <Section title="Carteira de vacinação">
            {doses.length === 0 ? <p className="text-sm text-muted">Nenhuma vacina registrada.</p> : (
              <table aria-label="Carteira de vacinação" className="w-full text-sm">
                <thead><tr className="text-left text-xs text-muted"><th className="py-1">Data</th><th>Produto</th><th>Próxima</th></tr></thead>
                <tbody>{doses.map((d) => <tr key={d.id}><td className="py-1">{dateBR(d.performed_on)}</td><td>{d.body.product}</td><td>{d.next_due_on ? dateBR(d.next_due_on) : '—'}</td></tr>)}</tbody>
              </table>
            )}
          </Section>
          <Section title="Atendimentos">
            {p.appointments.length === 0 ? <p className="text-sm text-muted">Nenhum agendamento.</p> : (
              <ul className="flex flex-col gap-2 text-sm">{p.appointments.map((a) => <li key={a.id} className="flex flex-wrap gap-2">{dateBR(a.starts_at)} · {a.service} <Badge tone="neutral">{STATUS_LABEL[a.status]}</Badge></li>)}</ul>
            )}
          </Section>
        </div>
      </div>
    </>
  )
}
