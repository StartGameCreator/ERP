import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { StatusBadge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { PageHeader } from '../../components/ui/PageHeader'
import { CYCLES, LIMIT_FIELDS, listPlans } from '../../features/billing/api'
import type { Plan } from '../../features/billing/api'
import { PlanFormModal } from '../../features/billing/PlanFormModal'
import { limitLabel } from '../../features/tenancy/format'
import { toApiError } from '../../lib/api'
import { formatCents } from '../../lib/money'
import { accessLevel } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'

export default function PlansPage() {
  const audience = accessLevel(useAuthStore((s) => s.user)) === 'platform' ? 'reseller' : 'tenant'
  const [editing, setEditing] = useState<Plan | null>(null)
  const [creating, setCreating] = useState(false)
  const query = useQuery({ queryKey: ['billing', 'plans'], queryFn: () => listPlans() })

  const columns: Column<Plan>[] = [
    {
      key: 'name',
      header: 'Plano',
      render: (p) => (
        <div>
          <div className="font-medium">{p.name}</div>
          {p.trial_days > 0 && <div className="text-xs text-muted">{p.trial_days} dias grátis</div>}
        </div>
      ),
    },
    {
      key: 'prices',
      header: 'Preços',
      render: (p) =>
        CYCLES.filter(({ value }) => p.prices[value] !== undefined)
          .map(({ value, label }) => `${label}: ${formatCents(p.prices[value]!)}`)
          .join(' · '),
    },
    { key: 'limits', header: 'Limites', render: (p) => LIMIT_FIELDS[audience].map(({ key, label }) => `${label.replace('Limite de ', '')}: ${limitLabel(p.limits[key] ?? null)}`).join(' · ') },
    { key: 'modules', header: 'Módulos', render: (p) => p.modules.length || '—' },
    { key: 'status', header: 'Situação', render: (p) => <StatusBadge status={p.status} /> },
    {
      key: 'actions',
      header: 'Ações',
      render: (p) => (
        <Button size="sm" onClick={() => setEditing(p)} aria-label={`Editar ${p.name}`}>
          Editar
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        title="Planos"
        description={audience === 'reseller' ? 'Planos que a plataforma vende aos revendedores.' : 'Planos que você vende às suas empresas.'}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Cobrança' }, { label: 'Planos' }]}
        actions={
          <Button variant="primary" onClick={() => setCreating(true)}>
            Novo plano
          </Button>
        }
      />
      <DataTable
        caption="Planos"
        columns={columns}
        rows={query.data}
        getRowKey={(p) => p.id}
        loading={query.isPending}
        error={query.isError ? toApiError(query.error).message : null}
        onRetry={() => void query.refetch()}
        emptyTitle="Nenhum plano criado"
        emptyDescription="Crie o primeiro plano para começar a vender."
      />
      <PlanFormModal open={creating || editing !== null} plan={editing} audience={audience} onClose={() => { setCreating(false); setEditing(null) }} />
    </>
  )
}
