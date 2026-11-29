import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { age, createPatient, listPatients, SEX_LABEL } from '../../features/clinic/api'
import type { Sex } from '../../features/clinic/api'
import { toApiError } from '../../lib/api'
import { useDebounced } from '../../lib/useDebounced'
import { toast } from '../../stores/toastStore'

/** Cadastro rápido do paciente (os dados de saúde são preenchidos na ficha, por quem tem acesso ao prontuário). */
function NewPatientDialog({ onClose }: { onClose: () => void }) {
  const navigate = useNavigate()
  const [f, setF] = useState({ name: '', document: '', phone: '', email: '', birth_date: '', sex: '' })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const create = useMutation({
    mutationFn: () => createPatient({ name: f.name.trim(), document: f.document || undefined, phone: f.phone || undefined, email: f.email || undefined,
      birth_date: f.birth_date || undefined, sex: (f.sex || undefined) as Sex | undefined }),
    onSuccess: (p) => navigate(`/clinic/patients/${p.id}`),
    onError: (e: unknown) => toast.error('Não foi possível cadastrar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  return (
    <Modal open onClose={onClose} title="Novo paciente" footer={(
      <><Button onClick={onClose}>Voltar</Button><Button variant="primary" disabled={f.name.trim().length < 2} loading={create.isPending} onClick={() => create.mutate()}>Cadastrar</Button></>
    )}>
      <div className="grid gap-3 sm:grid-cols-2">
        <div className="sm:col-span-2"><TextField label="Nome completo" value={f.name} onChange={set('name')} /></div>
        <TextField label="CPF" inputMode="numeric" value={f.document} onChange={set('document')} />
        <TextField label="Nascimento" type="date" value={f.birth_date} onChange={set('birth_date')} />
        <TextField label="Celular" inputMode="tel" value={f.phone} onChange={set('phone')} />
        <TextField label="E-mail" type="email" value={f.email} onChange={set('email')} />
        <SelectField label="Sexo" value={f.sex} onChange={set('sex')} options={[{ value: '', label: 'Não informado' }, ...Object.entries(SEX_LABEL).map(([value, label]) => ({ value, label }))]} />
      </div>
    </Modal>
  )
}

/** Pacientes: busca por nome, CPF ou telefone e acesso à ficha/prontuário. */
export default function PatientsPage() {
  const navigate = useNavigate()
  const [q, setQ] = useState('')
  const term = useDebounced(q, 300)
  const [creating, setCreating] = useState(false)
  const [today] = useState(() => new Date())
  const list = useQuery({ queryKey: ['clinic', 'patients', term], queryFn: () => listPatients(term) })
  return (
    <>
      <PageHeader title="Pacientes" description="Ficha do paciente e prontuário eletrônico." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Pacientes' }]}
        actions={<Button variant="primary" onClick={() => setCreating(true)}>Novo paciente</Button>} />
      <div className="mb-4 max-w-md"><TextField label="Buscar" placeholder="Nome, CPF ou telefone" value={q} onChange={(e) => setQ(e.target.value)} /></div>
      {list.isLoading ? <LoadingState /> : list.isError ? <ErrorState onRetry={() => void list.refetch()} /> : (list.data ?? []).length === 0 ? (
        <p className="text-sm text-muted">Nenhum paciente encontrado.</p>
      ) : (
        <ul aria-label="Pacientes" className="flex max-w-3xl flex-col divide-y divide-line rounded-card border border-line">
          {list.data!.map((p) => (
            <li key={p.id}>
              <button type="button" className="flex w-full flex-wrap items-center gap-3 p-3 text-left text-sm hover:bg-surface-2" onClick={() => navigate(`/clinic/patients/${p.id}`)}>
                <strong>{p.social_name || p.name}</strong>
                {p.social_name && <span className="text-xs text-muted">({p.name})</span>}
                {age(p.birth_date, today) !== null && <span className="text-muted">{age(p.birth_date, today)} anos</span>}
                <span className="ml-auto text-muted">{p.phone ?? ''}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {creating && <NewPatientDialog onClose={() => setCreating(false)} />}
    </>
  )
}
