import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Button } from '../components/ui/Button'
import { TextField } from '../components/ui/FormField'
import { PageHeader } from '../components/ui/PageHeader'
import { Section } from '../components/ui/Section'
import { ErrorState, LoadingState } from '../components/ui/States'
import { getMarketing, saveMarketing } from '../features/marketing/api'
import type { CatalogItem, MarketingSettings } from '../features/marketing/api'
import { toApiError } from '../lib/api'
import type { Tags } from '../lib/marketing'
import { toast } from '../stores/toastStore'

const WHERE: Record<MarketingSettings['level'], string> = {
  platform: 'nas páginas públicas do domínio da plataforma (login, recuperação de senha, convite)',
  reseller: 'nas páginas públicas do domínio da sua marca (login, recuperação de senha, convite)',
  tenant: 'na página de agendamento online da sua empresa — e o agendamento conta como conversão',
}
const HELP: Record<string, string> = {
  ga4_id: 'Google Analytics → Administrador → Fluxos de dados → ID da métrica.',
  gtm_id: 'Tag Manager → topo da página do contêiner.',
  google_ads_id: 'Google Ads → Metas → Conversões → Tag (send_to "AW-…").',
  google_ads_label: 'A parte depois da barra em send_to ("AW-123/ROTULO").',
  meta_pixel_id: 'Gerenciador de Eventos da Meta → Fontes de dados → ID do conjunto de dados (pixel).',
  tiktok_pixel_id: 'TikTok Ads Manager → Ferramentas → Eventos → código do pixel.',
  clarity_id: 'Clarity → Configurações → Visão geral → ID do projeto.',
  bing_uet_id: 'Microsoft Advertising → Ferramentas → Tags UET → ID da tag.',
  linkedin_partner_id: 'LinkedIn Campaign Manager → Insight Tag → Partner ID.',
  pinterest_tag_id: 'Pinterest Ads → Conversões → ID da tag.',
  google_meta: 'Search Console → Adicionar propriedade (prefixo do URL) → Tag HTML: copie só o valor de content="…".',
  google_file: 'Search Console → Arquivo HTML: informe o nome do arquivo (google….html); o sistema serve o arquivo.',
  bing: 'Bing Webmaster Tools → Arquivo XML (BingSiteAuth.xml) ou meta tag msvalidate.01: o código de 32 caracteres.',
  meta_domain: 'Gerenciador de Negócios da Meta → Segurança da marca → Domínios → Meta tag.',
  pinterest: 'Pinterest → Configurações → Contas declaradas → Meta tag (p:domain_verify).',
}

function Field({ item, value, onChange }: { item: CatalogItem; value: string; onChange: (v: string) => void }) {
  return (
    <div>
      <TextField label={item.label} placeholder={item.example} value={value} onChange={(e) => onChange(e.target.value.trim())} />
      {HELP[item.key] && <p className="mt-1 text-xs text-muted">{HELP[item.key]}</p>}
    </div>
  )
}

function Form({ settings }: { settings: MarketingSettings }) {
  const client = useQueryClient()
  const [tags, setTags] = useState<Record<string, string>>(() => ({ ...(settings.tags as Record<string, string>) }))
  const [verifications, setVerifications] = useState<Record<string, string>>(() => ({ ...settings.verifications }))
  const [policy, setPolicy] = useState(settings.consent.policy_url ?? '')
  const save = useMutation({
    mutationFn: () => saveMarketing({ tags: tags as Tags, verifications, consent: { policy_url: policy || undefined } }),
    onSuccess: (s) => { client.setQueryData(['marketing'], s); toast.success('Configuração salva', 'As páginas públicas passam a carregar as ferramentas após o aceite de cookies.') },
    onError: (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message),
  })
  const analytics = settings.catalog.tags.filter((t) => t.category === 'analytics')
  const marketing = settings.catalog.tags.filter((t) => t.category === 'marketing')
  const origin = typeof window !== 'undefined' ? window.location.origin : ''
  return (
    <form className="flex max-w-4xl flex-col gap-6" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <Section title="Estatística" description="Visitas, origem do tráfego, mapas de calor e gravações de sessão.">
        <div className="grid gap-4 sm:grid-cols-2">{analytics.map((t) => <Field key={t.key} item={t} value={tags[t.key] ?? ''} onChange={(v) => setTags((x) => ({ ...x, [t.key]: v }))} />)}</div>
      </Section>
      <Section title="Anúncios e remarketing" description="Pixels e tags de conversão das plataformas de anúncio.">
        <div className="grid gap-4 sm:grid-cols-2">{marketing.map((t) => <Field key={t.key} item={t} value={tags[t.key] ?? ''} onChange={(v) => setTags((x) => ({ ...x, [t.key]: v }))} />)}</div>
      </Section>
      {settings.catalog.verifications.length > 0 && (
        <Section title="Verificação do site (Search Console, Bing, Meta, Pinterest)" description={`Os buscadores leem direto do servidor: ${origin}/robots.txt e ${origin}/sitemap.xml (envie o sitemap no Search Console e no Bing).`}>
          <div className="grid gap-4 sm:grid-cols-2">
            {settings.catalog.verifications.map((t) => <Field key={t.key} item={t} value={verifications[t.key] ?? ''} onChange={(v) => setVerifications((x) => ({ ...x, [t.key]: v }))} />)}
          </div>
        </Section>
      )}
      <Section title="Privacidade (LGPD)" description="As ferramentas só carregam depois que o visitante aceita os cookies no banner. Informe a sua política de privacidade.">
        <TextField label="Endereço da política de privacidade (https)" placeholder="https://seusite.com.br/privacidade" value={policy} onChange={(e) => setPolicy(e.target.value.trim())} />
      </Section>
      <div><Button type="submit" variant="primary" loading={save.isPending}>Salvar</Button></div>
    </form>
  )
}

/** Marketing e rastreamento: IDs das ferramentas e verificações do nível do usuário (ADR 0031). */
export default function MarketingPage() {
  const settings = useQuery({ queryKey: ['marketing'], queryFn: getMarketing })
  return (
    <>
      <PageHeader title="Marketing e rastreamento"
        description={settings.data ? `Google, Meta, TikTok, Microsoft, LinkedIn e Pinterest — carregados ${WHERE[settings.data.level]}. Nunca dentro do sistema logado.` : undefined}
        breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Marketing' }]} />
      {settings.isLoading ? <LoadingState /> : settings.isError || !settings.data ? <ErrorState onRetry={() => void settings.refetch()} /> : <Form settings={settings.data} />}
    </>
  )
}
