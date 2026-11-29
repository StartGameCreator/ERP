import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { advanceItem, getKitchen, ITEM_STATUS, ITEM_TONE } from '../../features/food/api'
import type { KitchenItem } from '../../features/food/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'

const NEXT_LABEL: Record<string, string> = { sent: 'Começar preparo', preparing: 'Marcar pronto', ready: 'Entregue' }
const minutes = (iso: string | null) => (iso ? Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000)) : 0)

/** Produção (KDS): itens da estação, do mais antigo ao mais novo; atualiza sozinha a cada 5 s. */
export default function KitchenPage() {
  const client = useQueryClient()
  const branches = useBranches()
  const [branch, setBranch] = useState('')
  const [station, setStation] = useState('cozinha')
  const branchId = branch || branches.data?.[0]?.id || ''
  const query = useQuery({ queryKey: ['food', 'kitchen', branchId, station], queryFn: () => getKitchen(branchId, station), enabled: branchId !== '', refetchInterval: 5000 })
  const advance = useMutation({
    mutationFn: (item: KitchenItem) => advanceItem(item.id),
    onSuccess: () => void client.invalidateQueries({ queryKey: ['food', 'kitchen'] }),
    onError: (e: unknown) => toast.error('Não foi possível atualizar', toApiError(e).message),
  })
  return (
    <>
      <PageHeader title="Produção" description="Toque no item para avançar: na fila → preparando → pronto → entregue." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Food' }, { label: 'Produção' }]} />
      <div className="mb-4 flex flex-wrap gap-3">
        <div className="w-56"><SelectField label="Filial" value={branchId} onChange={(e) => setBranch(e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} /></div>
        <div className="w-48"><SelectField label="Estação" value={station} onChange={(e) => setStation(e.target.value)}
          options={(query.data?.stations ?? ['cozinha']).map((s) => ({ value: s, label: s[0].toUpperCase() + s.slice(1) }))} /></div>
      </div>
      {query.isLoading ? <LoadingState /> : query.isError ? <ErrorState onRetry={() => void query.refetch()} /> : (query.data?.items.length ?? 0) === 0 ? (
        <p className="text-sm text-muted">Nada na fila desta estação.</p>
      ) : (
        <ul aria-label="Fila de produção" className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {query.data!.items.map((i) => (
            <li key={i.id} className={`flex flex-col gap-2 rounded-card border-2 p-3 ${minutes(i.sent_at) >= 20 && i.status !== 'ready' ? 'border-danger' : 'border-line'}`}>
              <div className="flex items-center justify-between text-sm">
                <strong>{i.tab.table_number ? `Mesa ${i.tab.table_number}` : `#${i.tab.number} ${i.tab.label ?? ''}`}</strong>
                <span className="text-xs text-muted">{minutes(i.sent_at)} min</span>
              </div>
              <p className="text-lg font-semibold">{Number(i.quantity).toLocaleString('pt-BR')}× {i.description}</p>
              {i.modifiers && <p className="text-sm">{i.modifiers.map((m) => m.name).join(' · ')}</p>}
              {i.notes && <p className="rounded-ctl bg-warning-soft p-1 text-sm font-medium">{i.notes}</p>}
              <div className="mt-auto flex items-center justify-between">
                <Badge tone={ITEM_TONE[i.status]}>{ITEM_STATUS[i.status]}</Badge>
                <Button size="sm" variant={i.status === 'ready' ? 'secondary' : 'primary'} loading={advance.isPending && advance.variables?.id === i.id} onClick={() => advance.mutate(i)}>{NEXT_LABEL[i.status]}</Button>
              </div>
            </li>
          ))}
        </ul>
      )}
    </>
  )
}
