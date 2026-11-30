import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { createFarm, createField, listFarms, num, updateField } from '../../features/agro/api'
import type { Farm } from '../../features/agro/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'

const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)
const area = (v: string) => Number(v.replace(/\./g, '').replace(',', '.'))

function FarmCard({ farm }: { farm: Farm }) {
  const client = useQueryClient()
  const [f, setF] = useState({ name: '', area: '' })
  const refresh = () => void client.invalidateQueries({ queryKey: ['agro', 'farms'] })
  const add = useMutation({ mutationFn: () => createField(farm.id, { name: f.name.trim(), area_ha: area(f.area) }), onSuccess: () => { refresh(); setF({ name: '', area: '' }) }, onError: fail('Não foi possível criar o talhão') })
  const toggle = useMutation({ mutationFn: (v: { id: string; active: boolean }) => updateField(v.id, { active: v.active }), onSuccess: refresh, onError: fail('Não foi possível salvar') })
  const planted = farm.fields.filter((x) => x.active).reduce((s, x) => s + Number(x.area_ha), 0)
  return (
    <Section title={farm.name} description={[farm.city && `${farm.city}${farm.uf ? `/${farm.uf}` : ''}`, farm.area_ha && `${num(farm.area_ha)} ha`, `talhões: ${num(planted)} ha`, farm.car_code && `CAR ${farm.car_code}`].filter(Boolean).join(' · ')}>
      <div className="flex flex-col gap-3">
        <ul aria-label={`Talhões de ${farm.name}`} className="flex flex-wrap gap-2">
          {farm.fields.map((x) => (
            <li key={x.id}><button type="button" onClick={() => toggle.mutate({ id: x.id, active: !x.active })} aria-label={`Talhão ${x.name}: ${x.active ? 'desativar' : 'ativar'}`}
              className="rounded-ctl border border-line px-3 py-1 text-sm hover:bg-surface-2">{x.name} · {num(x.area_ha)} ha {!x.active && <Badge tone="neutral">inativo</Badge>}</button></li>
          ))}
        </ul>
        <form className="flex flex-wrap items-end gap-2" onSubmit={(e) => { e.preventDefault(); if (f.name.trim() && area(f.area) > 0) add.mutate() }}>
          <TextField label="Novo talhão" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} />
          <TextField label="Área (ha)" inputMode="decimal" value={f.area} onChange={(e) => setF({ ...f, area: e.target.value })} />
          <Button type="submit" disabled={!f.name.trim() || !(area(f.area) > 0)} loading={add.isPending}>Adicionar</Button>
        </form>
      </div>
    </Section>
  )
}

/** Fazendas e talhões (a fazenda usa o estoque da filial escolhida para insumos e produção). */
export default function FarmsPage() {
  const client = useQueryClient()
  const branches = useBranches()
  const farms = useQuery({ queryKey: ['agro', 'farms'], queryFn: listFarms })
  const [f, setF] = useState({ name: '', branch: '', area: '', city: '', uf: '', car: '' })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const branchId = f.branch || branches.data?.[0]?.id || ''
  const create = useMutation({
    mutationFn: () => createFarm({ branch_id: branchId, name: f.name.trim(), area_ha: f.area ? area(f.area) : undefined, city: f.city || undefined, uf: f.uf.toUpperCase() || undefined, car_code: f.car || undefined }),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['agro', 'farms'] }); setF({ name: '', branch: '', area: '', city: '', uf: '', car: '' }); toast.success('Fazenda cadastrada') },
    onError: fail('Não foi possível cadastrar'),
  })
  return (
    <>
      <PageHeader title="Fazendas" description="Propriedades e talhões. Insumos e produção ficam no estoque da filial da fazenda." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Agro' }, { label: 'Fazendas' }]} />
      <div className="flex max-w-5xl flex-col gap-6">
        <Section title="Nova fazenda">
          <form className="grid items-end gap-3 sm:grid-cols-4" onSubmit={(e) => { e.preventDefault(); if (f.name.trim() && branchId) create.mutate() }}>
            <TextField label="Nome" value={f.name} onChange={set('name')} />
            <SelectField label="Filial (estoque)" value={branchId} onChange={set('branch')} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
            <TextField label="Área total (ha)" inputMode="decimal" value={f.area} onChange={set('area')} />
            <TextField label="CAR" value={f.car} onChange={set('car')} />
            <TextField label="Município" value={f.city} onChange={set('city')} />
            <TextField label="UF" maxLength={2} value={f.uf} onChange={set('uf')} />
            <Button type="submit" variant="primary" disabled={!f.name.trim() || !branchId} loading={create.isPending}>Cadastrar</Button>
          </form>
        </Section>
        {farms.isLoading ? <LoadingState /> : farms.isError ? <ErrorState onRetry={() => void farms.refetch()} /> : (farms.data ?? []).map((farm) => <FarmCard key={farm.id} farm={farm} />)}
      </div>
    </>
  )
}
