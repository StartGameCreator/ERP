import { useMutation, useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { getFloor, openTab } from '../../features/food/api'
import type { FloorTable } from '../../features/food/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { toast } from '../../stores/toastStore'

const KEY = 'food.branch'
const recall = () => { try { return localStorage.getItem(KEY) ?? '' } catch { return '' } }

/** Salão: mesas livres e ocupadas (com total e itens prontos), comandas avulsas/de balcão e abertura de comanda. */
export default function FoodFloorPage() {
  const navigate = useNavigate()
  const branches = useBranches()
  const [selected, setSelected] = useState(recall)
  const branchId = selected || branches.data?.[0]?.id || ''
  const floor = useQuery({ queryKey: ['food', 'floor', branchId], queryFn: () => getFloor(branchId), enabled: branchId !== '', refetchInterval: 10_000 })
  const [label, setLabel] = useState('')
  const open = useMutation({
    mutationFn: (input: { table_id?: string; label?: string; kind?: 'counter' }) => openTab({ branch_id: branchId, ...input }),
    onSuccess: (tab) => navigate(`/food/tabs/${tab.id}`),
    onError: (e: unknown) => toast.error('Não foi possível abrir a comanda', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  const choose = (t: FloorTable) => (t.tabs[0] ? navigate(`/food/tabs/${t.tabs[0].id}`) : open.mutate({ table_id: t.id }))

  return (
    <>
      <PageHeader title="Salão" description="Toque numa mesa livre para abrir a comanda; numa ocupada, para lançar itens ou fechar a conta." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Food' }, { label: 'Salão' }]} />
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <div className="w-56"><SelectField label="Filial" value={branchId} onChange={(e) => { setSelected(e.target.value); try { localStorage.setItem(KEY, e.target.value) } catch { /* modo privado */ } }}
          options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
        <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); if (label.trim()) open.mutate({ label: label.trim(), kind: 'counter' }) }}>
          <TextField label="Comanda de balcão (nome ou senha)" value={label} onChange={(e) => setLabel(e.target.value)} />
          <Button type="submit" disabled={!label.trim()} loading={open.isPending && !open.variables?.table_id}>Abrir</Button>
        </form>
      </div>
      {floor.isLoading ? <LoadingState /> : floor.isError || !floor.data ? <ErrorState onRetry={() => void floor.refetch()} /> : (
        <div className="flex flex-col gap-6">
          {floor.data.tables.length === 0 && <p className="text-sm text-muted">Nenhuma mesa cadastrada nesta filial. Cadastre em Food → Configurações.</p>}
          <ul aria-label="Mesas" className="grid grid-cols-3 gap-3 sm:grid-cols-5 lg:grid-cols-8">
            {floor.data.tables.map((t) => {
              const tab = t.tabs[0]
              return (
                <li key={t.id}>
                  <button type="button" onClick={() => choose(t)} aria-label={`Mesa ${t.number}${tab ? `, ocupada, ${formatCents(tab.total_cents ?? 0)}` : ', livre'}`}
                    className={`flex h-24 w-full flex-col items-center justify-center rounded-card border-2 text-sm transition-colors ${tab ? 'border-accent bg-accent-soft' : 'border-line bg-surface hover:bg-surface-2'}`}>
                    <span className="text-2xl font-bold">{t.number}</span>
                    {t.name && <span className="text-xs text-muted">{t.name}</span>}
                    {tab ? <span className="font-medium">{formatCents(tab.total_cents ?? 0)}</span> : <span className="text-xs text-muted">livre</span>}
                    {(tab?.ready_items ?? 0) > 0 && <Badge tone="success">{tab!.ready_items} pronto(s)</Badge>}
                  </button>
                </li>
              )
            })}
          </ul>
          {floor.data.loose_tabs.length > 0 && (
            <section aria-label="Comandas avulsas">
              <h2 className="mb-2 text-sm font-semibold">Comandas avulsas</h2>
              <ul className="flex flex-wrap gap-2">
                {floor.data.loose_tabs.map((t) => (
                  <li key={t.id}><Button onClick={() => navigate(`/food/tabs/${t.id}`)}>#{t.number} {t.label} · {formatCents(t.total_cents ?? 0)}</Button></li>
                ))}
              </ul>
            </section>
          )}
        </div>
      )}
    </>
  )
}
