import { useMutation, useQuery } from '@tanstack/react-query'
import { Bell, MailCheck, MonitorSmartphone, ShieldCheck, UserRound } from 'lucide-react'
import { Link } from 'react-router-dom'
import { Button } from '../components/ui/Button'
import { DashboardCard } from '../components/ui/DashboardCard'
import { PageHeader } from '../components/ui/PageHeader'
import { resendVerification } from '../features/auth/api'
import { listNotifications } from '../features/notifications/api'
import { ResellerOverview } from '../features/tenancy/ResellerOverview'
import { listDevices } from '../features/profile/api'
import { toApiError } from '../lib/api'
import { accessLevel, can } from '../lib/permissions'
import { useAuthStore } from '../stores/authStore'
import { toast } from '../stores/toastStore'
import { AuditTable } from './AuditPage'

export default function DashboardPage() {
  const user = useAuthStore((s) => s.user)
  const notifications = useQuery({ queryKey: ['notifications'], queryFn: listNotifications })
  const devices = useQuery({ queryKey: ['devices'], queryFn: listDevices })
  const resend = useMutation({
    mutationFn: resendVerification,
    onSuccess: () => toast.success('E-mail enviado', 'Verifique sua caixa de entrada.'),
    onError: (e: unknown) => toast.error('Não foi possível enviar', toApiError(e).message),
  })

  if (!user) return null
  const showAudit = can(user, 'audit.view')
  const level = accessLevel(user)
  const showReseller = (level === 'reseller' || level === 'platform') && can(user, 'tenants.view')

  return (
    <>
      <PageHeader title={`Olá, ${user.name.split(' ')[0]}`} description="Resumo da sua conta e da atividade recente." breadcrumbs={[{ label: 'Dashboard' }]} />

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <DashboardCard title="Conta" icon={UserRound} value={user.name} hint={user.email} />
        <DashboardCard
          title="Autenticação em duas etapas"
          icon={ShieldCheck}
          tone={user.mfa_enabled ? 'success' : 'warning'}
          value={user.mfa_enabled ? 'Ativa' : 'Desativada'}
          action={
            !user.mfa_enabled && (
              <Link to="/profile" className="text-sm text-accent hover:underline">
                Ativar agora
              </Link>
            )
          }
        />
        <DashboardCard
          title="E-mail"
          icon={MailCheck}
          tone={user.email_verified ? 'success' : 'warning'}
          value={user.email_verified ? 'Verificado' : 'Pendente'}
          action={
            !user.email_verified && (
              <Button size="sm" loading={resend.isPending} onClick={() => resend.mutate()}>
                Reenviar verificação
              </Button>
            )
          }
        />
        <DashboardCard
          title="Notificações não lidas"
          icon={Bell}
          value={notifications.data?.unread ?? '—'}
          hint={notifications.isError ? 'Não foi possível carregar.' : undefined}
        />
        <DashboardCard
          title="Dispositivos conectados"
          icon={MonitorSmartphone}
          value={devices.data?.length ?? '—'}
          hint="Aplicativos com sessão ativa."
        />
      </div>

      {showReseller && <ResellerOverview />}

      {showAudit && (
        <section className="mt-8" aria-label="Atividade recente">
          <h2 className="mb-3 text-lg font-semibold">Atividade recente</h2>
          <AuditTable filters={{ per_page: 5 }} />
        </section>
      )}
    </>
  )
}
