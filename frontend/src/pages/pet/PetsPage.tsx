import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { whatsappLink } from '../../features/agenda/api'
import { createPet, dateBR, dueVaccines, listPets, petAge, SPECIES } from '../../features/pet/api'
import type { Species, Tutor } from '../../features/pet/api'
import { toApiError } from '../../lib/api'
import { useDebounced } from '../../lib/useDebounced'
import { toast } from '../../stores/toastStore'

/** Cadastro do pet: tutor existente (busca pelos pets/tutores já cadastrados) ou novo tutor. */
function NewPetDialog({ onClose }: { onClose: () => void }) {
  const navigate = useNavigate()
  const [f, setF] = useState({ name: '', species: 'dog' as Species, breed: '', tutorName: '', phone: '', email: '' })
  const [tutor, setTutor] = useState<Tutor | null>(null)
  const term = useDebounced(f.tutorName, 300)
  const found = useQuery({ queryKey: ['pet', 'tutors', term], queryFn: () => listPets({ q: term }), enabled: !tutor && term.trim().length >= 2 })
  const tutors = [...new Map((found.data ?? []).filter((p) => p.tutor).map((p) => [p.tutor!.id, p.tutor!])).values()]
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const create = useMutation({
    mutationFn: () => createPet({ name: f.name.trim(), species: f.species, breed: f.breed.trim() || null,
      ...(tutor ? { tutor_id: tutor.id } : { tutor: { name: f.tutorName.trim(), phone: f.phone.trim() || undefined, email: f.email.trim() || undefined } }) }),
    onSuccess: (p) => navigate(`/pet/pets/${p.id}`),
    onError: (e: unknown) => toast.error('Não foi possível cadastrar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  const ok = f.name.trim() !== '' && (tutor !== null || f.tutorName.trim().length >= 2)
  return (
    <Modal open onClose={onClose} title="Novo pet" footer={<><Button onClick={onClose}>Voltar</Button><Button variant="primary" disabled={!ok} loading={create.isPending} onClick={() => create.mutate()}>Cadastrar</Button></>}>
      <div className="grid gap-3 sm:grid-cols-3">
        <TextField label="Nome do pet" value={f.name} onChange={set('name')} />
        <SelectField label="Espécie" value={f.species} onChange={set('species')} options={Object.entries(SPECIES).map(([value, label]) => ({ value, label }))} />
        <TextField label="Raça" value={f.breed} onChange={set('breed')} />
        {tutor ? (
          <p className="text-sm sm:col-span-3">Tutor: <strong>{tutor.name}</strong> <Button size="sm" variant="ghost" onClick={() => setTutor(null)}>Trocar</Button></p>
        ) : (
          <>
            <div className="sm:col-span-3">
              <TextField label="Tutor" placeholder="Nome (busca nos tutores cadastrados)" value={f.tutorName} onChange={set('tutorName')} />
              {tutors.length > 0 && (
                <ul aria-label="Tutores encontrados" className="mt-1 flex flex-col rounded-ctl border border-line">
                  {tutors.map((t) => <li key={t.id}><button type="button" className="w-full px-3 py-1 text-left text-sm hover:bg-surface-2" onClick={() => setTutor(t)}>{t.name}{t.phone ? ` · ${t.phone}` : ''}</button></li>)}
                </ul>
              )}
            </div>
            <TextField label="Celular do tutor" inputMode="tel" value={f.phone} onChange={set('phone')} />
            <TextField label="E-mail do tutor" type="email" value={f.email} onChange={set('email')} />
          </>
        )}
      </div>
    </Modal>
  )
}

/** Vacinas e vermífugos vencendo (ou atrasados): avisar o tutor pelo WhatsApp. */
function DueList() {
  const [days, setDays] = useState('30')
  const due = useQuery({ queryKey: ['pet', 'due', days], queryFn: () => dueVaccines(Number(days)) })
  return (
    <div className="flex flex-col gap-3">
      <div className="w-48"><SelectField label="Vencendo em" value={days} onChange={(e) => setDays(e.target.value)} options={['7', '15', '30', '60'].map((d) => ({ value: d, label: `${d} dias` }))} /></div>
      {due.isLoading ? <LoadingState /> : (due.data ?? []).length === 0 ? <p className="text-sm text-muted">Nenhuma dose vencendo no período.</p> : (
        <ul aria-label="Doses a vencer" className="flex max-w-3xl flex-col divide-y divide-line rounded-card border border-line text-sm">
          {due.data!.map((d) => {
            const link = d.pet.tutor?.phone ? whatsappLink(d.pet.tutor.phone, `Olá, ${d.pet.tutor.name}! A ${d.kind === 'vaccine' ? 'vacina' : 'dose de vermífugo'} ${d.product ?? ''} do(a) ${d.pet.name} vence em ${dateBR(d.next_due_on)}. Vamos agendar?`) : null
            return (
              <li key={d.record_id} className="flex flex-wrap items-center gap-3 p-3">
                <strong>{d.pet.name}</strong><span>{d.product}</span><span className="text-muted">{d.pet.tutor?.name}</span>
                <Badge tone={d.overdue ? 'danger' : 'warning'}>{d.overdue ? 'Atrasada' : 'Vence'} {dateBR(d.next_due_on)}</Badge>
                {link && <a className="ml-auto text-accent hover:underline" href={link} target="_blank" rel="noreferrer">Avisar pelo WhatsApp</a>}
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

/** Pets: busca por pet, tutor, telefone ou microchip; cadastro; vacinas a vencer. */
export default function PetsPage() {
  const navigate = useNavigate()
  const [tab, setTab] = useState<'pets' | 'due'>('pets')
  const [q, setQ] = useState('')
  const term = useDebounced(q, 300)
  const [creating, setCreating] = useState(false)
  const [today] = useState(() => new Date())
  const list = useQuery({ queryKey: ['pet', 'pets', term], queryFn: () => listPets({ q: term || undefined }), enabled: tab === 'pets' })
  return (
    <>
      <PageHeader title="Pets" description="Ficha do pet, prontuário, vacinas e histórico de banho e tosa." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Pets' }]}
        actions={<Button variant="primary" onClick={() => setCreating(true)}>Novo pet</Button>} />
      <div role="tablist" className="mb-4 flex gap-2">
        <Button role="tab" aria-selected={tab === 'pets'} variant={tab === 'pets' ? 'primary' : 'secondary'} onClick={() => setTab('pets')}>Pets</Button>
        <Button role="tab" aria-selected={tab === 'due'} variant={tab === 'due' ? 'primary' : 'secondary'} onClick={() => setTab('due')}>Vacinas a vencer</Button>
      </div>
      {tab === 'due' ? <DueList /> : (
        <>
          <div className="mb-4 max-w-md"><TextField label="Buscar" placeholder="Pet, tutor, telefone ou microchip" value={q} onChange={(e) => setQ(e.target.value)} /></div>
          {list.isLoading ? <LoadingState /> : list.isError ? <ErrorState onRetry={() => void list.refetch()} /> : (list.data ?? []).length === 0 ? <p className="text-sm text-muted">Nenhum pet encontrado.</p> : (
            <ul aria-label="Pets" className="flex max-w-3xl flex-col divide-y divide-line rounded-card border border-line">
              {list.data!.map((p) => (
                <li key={p.id}>
                  <button type="button" className="flex w-full flex-wrap items-center gap-3 p-3 text-left text-sm hover:bg-surface-2" onClick={() => navigate(`/pet/pets/${p.id}`)}>
                    <strong>{p.name}</strong><span className="text-muted">{SPECIES[p.species]}{p.breed ? ` · ${p.breed}` : ''}{petAge(p.birth_date, today) ? ` · ${petAge(p.birth_date, today)}` : ''}</span>
                    {p.deceased_on && <Badge tone="neutral">falecido</Badge>}
                    <span className="ml-auto text-muted">{p.tutor?.name}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
      {creating && <NewPetDialog onClose={() => setCreating(false)} />}
    </>
  )
}
