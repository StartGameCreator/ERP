import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { agroProducts, createSeason, dateBR, listFarms, listSeasons, num } from '../../features/agro/api'
import type { Farm } from '../../features/agro/api'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { useDebounced } from '../../lib/useDebounced'
import { toast } from '../../stores/toastStore'

/** Nova safra: fazenda, cultura, produto colhido (estoque), início e meta de produtividade. */
function NewSeasonDialog({ farms, onClose }: { farms: Farm[]; onClose: () => void }) {
  const navigate = useNavigate()
  const [f, setF] = useState({ farm: farms[0]?.id ?? '', crop: '', name: '', product: '', starts: '', target: '' })
  const [q, setQ] = useState('')
  const term = useDebounced(q, 300)
  const products = useQuery({ queryKey: ['agro', 'products', term], queryFn: () => agroProducts(term) })
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF((x) => ({ ...x, [k]: e.target.value }))
  const create = useMutation({
    mutationFn: () => createSeason({ farm_id: f.farm, product_id: f.product, name: f.name.trim(), crop: f.crop.trim(), starts_on: f.starts, target_yield: f.target ? Number(f.target.replace(',', '.')) : undefined }),
    onSuccess: (s) => navigate(`/agro/seasons/${s.id}`),
    onError: (e: unknown) => toast.error('Não foi possível criar a safra', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  const ok = f.farm && f.crop.trim() && f.name.trim() && f.product && f.starts
  return (
    <Modal open onClose={onClose} title="Nova safra" footer={<><Button onClick={onClose}>Voltar</Button><Button variant="primary" disabled={!ok} loading={create.isPending} onClick={() => create.mutate()}>Criar safra</Button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <SelectField label="Fazenda" value={f.farm} onChange={set('farm')} options={farms.map((x) => ({ value: x.id, label: x.name }))} />
        <TextField label="Cultura" placeholder="soja, milho, café…" value={f.crop} onChange={set('crop')} />
        <TextField label="Nome da safra" placeholder="Soja 2026/27" value={f.name} onChange={set('name')} />
        <TextField label="Início" type="date" value={f.starts} onChange={set('starts')} />
        <TextField label="Buscar produto colhido" value={q} onChange={(e) => setQ(e.target.value)} />
        <SelectField label="Produto colhido (estoque)" value={f.product} onChange={set('product')}
          options={[{ value: '', label: 'Escolha' }, ...(products.data ?? []).map((p) => ({ value: p.id, label: `${p.name}${p.unit ? ` (${p.unit})` : ''}` }))]} />
        <TextField label="Meta (unidades/ha)" inputMode="decimal" value={f.target} onChange={set('target')} />
      </div>
    </Modal>
  )
}

/** Safras: custo, produção e produtividade de cada uma; abrir para o caderno de campo. */
export default function SeasonsPage() {
  const navigate = useNavigate()
  const farms = useQuery({ queryKey: ['agro', 'farms'], queryFn: listFarms })
  const [farmId, setFarmId] = useState('')
  const seasons = useQuery({ queryKey: ['agro', 'seasons', farmId], queryFn: () => listSeasons(farmId || undefined) })
  const [creating, setCreating] = useState(false)
  return (
    <>
      <PageHeader title="Safras" description="Plantio por talhão, caderno de campo, colheita e resultado." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Agro' }, { label: 'Safras' }]}
        actions={<Button variant="primary" disabled={!farms.data?.length} onClick={() => setCreating(true)}>Nova safra</Button>} />
      <div className="mb-4 w-64"><SelectField label="Fazenda" value={farmId} onChange={(e) => setFarmId(e.target.value)} options={[{ value: '', label: 'Todas' }, ...(farms.data ?? []).map((x) => ({ value: x.id, label: x.name }))]} /></div>
      {farms.data?.length === 0 && <p className="mb-4 text-sm text-muted">Cadastre uma fazenda e os talhões primeiro (Agro → Fazendas).</p>}
      {seasons.isLoading ? <LoadingState /> : seasons.isError ? <ErrorState onRetry={() => void seasons.refetch()} /> : (seasons.data ?? []).length === 0 ? <p className="text-sm text-muted">Nenhuma safra.</p> : (
        <ul aria-label="Safras" className="flex max-w-4xl flex-col divide-y divide-line rounded-card border border-line">
          {seasons.data!.map((s) => (
            <li key={s.id}>
              <button type="button" className="flex w-full flex-wrap items-center gap-3 p-3 text-left text-sm hover:bg-surface-2" onClick={() => navigate(`/agro/seasons/${s.id}`)}>
                <strong>{s.name}</strong><Badge tone={s.status === 'active' ? 'accent' : 'neutral'}>{s.status === 'active' ? 'Em andamento' : 'Encerrada'}</Badge>
                <span className="text-muted">desde {dateBR(s.starts_on)} · {num(s.summary.area_ha)} ha</span>
                <span className="ml-auto">{formatCents(s.summary.total_cost_cents)} · colhido {num(s.summary.harvested_quantity, 3)}{s.summary.yield_per_ha ? ` (${num(s.summary.yield_per_ha)}/ha)` : ''}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {creating && farms.data && <NewSeasonDialog farms={farms.data} onClose={() => setCreating(false)} />}
    </>
  )
}
