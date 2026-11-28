import type { ReactNode } from 'react'
import { PageHeader } from '../components/ui/PageHeader'
import { DevicesPanel } from '../features/profile/DevicesPanel'
import { MfaPanel } from '../features/profile/MfaPanel'
import { PasswordForm } from '../features/profile/PasswordForm'
import { ProfileForm } from '../features/profile/ProfileForm'
import { SessionsPanel } from '../features/profile/SessionsPanel'

function Section({ title, description, children }: { title: string; description?: string; children: ReactNode }) {
  return (
    <section aria-label={title} className="rounded-card border border-line bg-surface p-5 shadow-card">
      <h2 className="text-base font-semibold">{title}</h2>
      {description && <p className="mb-4 text-sm text-muted">{description}</p>}
      {!description && <div className="mb-4" />}
      {children}
    </section>
  )
}

export default function ProfilePage() {
  return (
    <>
      <PageHeader
        title="Meu perfil"
        description="Dados pessoais e segurança da conta."
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Meu perfil' }]}
      />
      <div className="flex max-w-4xl flex-col gap-6">
        <Section title="Dados pessoais">
          <ProfileForm />
        </Section>
        <Section title="Alterar senha" description="Ao alterar, os demais dispositivos são desconectados.">
          <PasswordForm />
        </Section>
        <Section title="Autenticação em duas etapas">
          <MfaPanel />
        </Section>
        <Section title="Sessões do navegador" description="Acessos ativos nos navegadores. Encerre os que você não reconhece.">
          <SessionsPanel />
        </Section>
        <Section title="Dispositivos conectados" description="Aplicativos com acesso à sua conta.">
          <DevicesPanel />
        </Section>
      </div>
    </>
  )
}
