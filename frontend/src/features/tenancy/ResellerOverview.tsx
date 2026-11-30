import { useQuery } from '@tanstack/react-query'
import { Building2, MapPin, Users } from 'lucide-react'
import { Link } from 'react-router-dom'
import { DashboardCard } from '../../components/ui/DashboardCard'
import { DataTable } from '../../components/ui/DataTable'
import type { Column } from '../../components/ui/DataTable'
import { toApiError } from '../../lib/api'
import { fetchResellerDashboard } from './api'
import type { ResellerDashboard } from './api'
import { limitLabel } from './format'

type NearLimit = ResellerDashboard['near_limit'][number]
type RecentLogin = ResellerDashboard['recent_logins'][number]

const usage = (used: number, limit: number | null) => (limit === null ? `${used}` : `${used} de ${limit}`)

const nearColumns: Column<NearLimit>[] = [
  { key: 'name', header: 'Empresa', render: (t) => <span className="font-medium">{t.name}</span> },
  { key: 'users', header: 'Usuários', render: (t) => usage(t.users, t.max_users) },
  { key: 'branches', header: 'Filiais', render: (t) => usage(t.branches, t.max_branches) },
]

const loginColumns: Column<RecentLogin>[] = [
  { key: 'name', header: 'Usuário', render: (u) => u.name },
  { key: 'tenant', header: 'Empresa', render: (u) => u.tenant ?? 'Revendedor' },
  { key: 'when', header: 'Último acesso', render: (u) => (u.last_login_at ? new Date(u.last_login_at).toLocaleString('pt-BR') : '—') },
]

/** Visão do revendedor (ou da plataforma): empresas, uso dos limites e acessos recentes. */
export function ResellerOverview() {
  const query = useQuery({ queryKey: ['dashboard', 'reseller'], queryFn: fetchResellerDashboard })
  const data = query.data

  if (query.isError) return <p className="text-sm text-danger">{toApiError(query.error).message}</p>

  const tenantsTone = data?.tenants.limit != null && data.tenants.total >= data.tenants.limit ? 'warning' : 'default'

  return (
    <section aria-label="Visão do revendedor" className="mt-8 flex flex-col gap-4">
      <h2 className="text-lg font-semibold">{data?.reseller ? `Revendedor ${data.reseller.name}` : 'Visão geral'}</h2>
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <DashboardCard
          title="Empresas"
          icon={Building2}
          tone={tenantsTone}
          value={data ? data.tenants.total : '—'}
          hint={data ? `${data.tenants.active} ativas · ${data.tenants.suspended} suspensas · limite: ${limitLabel(data.tenants.limit)}` : undefined}
          action={
            <Link to="/tenants" className="text-sm text-accent hover:underline">
              Ver empresas
            </Link>
          }
        />
        <DashboardCard title="Usuários" icon={Users} value={data ? data.users.total : '—'} hint={data ? `${data.users.invited} convites pendentes` : undefined} />
        <DashboardCard title="Filiais" icon={MapPin} value={data ? data.branches : '—'} />
      </div>
      <div className="grid gap-4 xl:grid-cols-2">
        <div>
          <h3 className="mb-2 text-sm font-semibold">Empresas perto do limite (80% ou mais)</h3>
          <DataTable caption="Empresas perto do limite" columns={nearColumns} rows={data?.near_limit} getRowKey={(t) => t.id} loading={query.isPending} emptyTitle="Nenhuma empresa perto do limite" />
        </div>
        <div>
          <h3 className="mb-2 text-sm font-semibold">Acessos recentes</h3>
          <DataTable caption="Acessos recentes" columns={loginColumns} rows={data?.recent_logins} getRowKey={(u) => u.id} loading={query.isPending} emptyTitle="Nenhum acesso ainda" />
        </div>
      </div>
    </section>
  )
}
