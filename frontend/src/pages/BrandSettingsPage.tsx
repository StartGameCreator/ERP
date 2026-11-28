import { useQuery } from '@tanstack/react-query'
import { useParams } from 'react-router-dom'
import { PageHeader } from '../components/ui/PageHeader'
import { Section } from '../components/ui/Section'
import { EmptyState, ErrorState, LoadingState } from '../components/ui/States'
import { fetchBrand } from '../features/tenancy/api'
import { BrandAssets } from '../features/tenancy/BrandAssets'
import { BrandForm } from '../features/tenancy/BrandForm'
import { DomainsPanel } from '../features/tenancy/DomainsPanel'
import { toApiError } from '../lib/api'
import { accessLevel } from '../lib/permissions'
import { useAuthStore } from '../stores/authStore'

/** Personalização White Label: /brand (o próprio revendedor) ou /resellers/:id/brand (plataforma). */
export default function BrandSettingsPage() {
  const { id } = useParams()
  const user = useAuthStore((s) => s.user)
  const isPlatform = accessLevel(user) === 'platform'
  const resellerId = id ?? user?.reseller_id ?? null
  const query = useQuery({ queryKey: ['brand', resellerId], queryFn: () => fetchBrand(resellerId!), enabled: resellerId !== null })

  const header = (
    <PageHeader
      title="Marca (White Label)"
      description="Como o sistema aparece para as empresas do revendedor. A personalização é só visual: não altera permissões nem regras de segurança."
      breadcrumbs={[{ label: 'Dashboard', to: '/' }, ...(id ? [{ label: 'Revendedores', to: '/resellers' }] : []), { label: 'Marca' }]}
    />
  )

  if (resellerId === null) {
    return (
      <>
        {header}
        <EmptyState title="Escolha um revendedor" description="Abra Revendedores e use “Marca e domínios” no revendedor desejado." />
      </>
    )
  }
  if (query.isPending) return (<>{header}<LoadingState label="Carregando marca…" /></>)
  if (query.isError) return (<>{header}<ErrorState message={toApiError(query.error).message} onRetry={() => void query.refetch()} /></>)

  return (
    <>
      {header}
      <div className="flex max-w-5xl flex-col gap-6">
        <Section title="Identidade visual">
          <BrandForm key={query.dataUpdatedAt} resellerId={resellerId} brand={query.data} />
        </Section>
        <Section title="Logotipo e favicon">
          <BrandAssets resellerId={resellerId} brand={query.data} />
        </Section>
        <Section title="Domínios" description="Endereços que abrem o sistema com esta marca. Aponte o domínio para o servidor e crie o registro TXT de verificação; a conferência também é automática, a cada hora.">
          <DomainsPanel resellerId={resellerId} isPlatform={isPlatform} />
        </Section>
      </div>
    </>
  )
}
