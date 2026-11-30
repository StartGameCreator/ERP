import { useQuery } from '@tanstack/react-query'
import { useEffect, useMemo, useState } from 'react'
import { Outlet, useLocation } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { hasAnyTag, loadTags, needsAnalyticsConsent, needsMarketingConsent, readConsent, saveConsent, track } from '../../lib/marketing'
import type { Consent } from '../../lib/marketing'
import { getPublicMarketing } from './api'

/** Banner de cookies (LGPD): aceitar tudo, só o necessário ou escolher por categoria. */
function ConsentBanner({ analytics, marketing, policyUrl, onDecide }: { analytics: boolean; marketing: boolean; policyUrl?: string; onDecide: (c: Consent) => void }) {
  const [custom, setCustom] = useState(false)
  const [a, setA] = useState(true)
  const [m, setM] = useState(true)
  return (
    <div role="dialog" aria-label="Cookies e privacidade" className="fixed inset-x-0 bottom-0 z-50 border-t border-line bg-surface p-4 shadow-dialog sm:inset-x-auto sm:bottom-4 sm:right-4 sm:max-w-md sm:rounded-card sm:border">
      <p className="text-sm">
        Usamos cookies necessários para o site funcionar e, com a sua permissão, cookies de{' '}
        {[analytics && 'estatística (para entender o uso do site)', marketing && 'marketing (para medir e mostrar anúncios relevantes)'].filter(Boolean).join(' e ')}.{' '}
        {policyUrl && <a href={policyUrl} target="_blank" rel="noreferrer" className="text-accent underline">Política de privacidade</a>}
      </p>
      {custom && (
        <div className="mt-3 flex flex-col gap-2 text-sm">
          {analytics && <label className="flex items-center gap-2"><input type="checkbox" checked={a} onChange={(e) => setA(e.target.checked)} /> Estatística (Google Analytics, Microsoft Clarity)</label>}
          {marketing && <label className="flex items-center gap-2"><input type="checkbox" checked={m} onChange={(e) => setM(e.target.checked)} /> Marketing (Google Ads, Meta, TikTok, Microsoft, LinkedIn, Pinterest)</label>}
        </div>
      )}
      <div className="mt-3 flex flex-wrap gap-2">
        {custom ? (
          <Button size="sm" variant="primary" onClick={() => onDecide(saveConsent(analytics && a, marketing && m))}>Salvar escolhas</Button>
        ) : (
          <>
            <Button size="sm" variant="primary" onClick={() => onDecide(saveConsent(true, true))}>Aceitar todos</Button>
            <Button size="sm" onClick={() => onDecide(saveConsent(false, false))}>Só os necessários</Button>
            <Button size="sm" variant="ghost" onClick={() => setCustom(true)}>Personalizar</Button>
          </>
        )}
      </div>
    </div>
  )
}

/**
 * Liga as ferramentas de marketing configuradas a uma página pública: busca os IDs (do dono do domínio, ou da empresa
 * quando slug é a página de agendamento), pede o consentimento e carrega só o que foi permitido; conta as páginas vistas.
 */
export function PublicMarketing({ slug }: { slug?: string }) {
  const location = useLocation()
  const config = useQuery({ queryKey: ['public-marketing', slug ?? ''], queryFn: () => getPublicMarketing(slug), staleTime: 10 * 60_000, retry: false })
  const [consent, setConsent] = useState<Consent | null>(() => readConsent())
  const tags = useMemo(() => config.data?.tags ?? {}, [config.data])
  const active = hasAnyTag(tags) && consent !== null

  useEffect(() => {
    if (active) loadTags(tags, consent)
  }, [active, consent, tags])
  useEffect(() => {
    if (active) track('page_view', { path: location.pathname })
  }, [active, location.pathname])

  if (!config.data || !hasAnyTag(tags) || consent !== null) return null
  return <ConsentBanner analytics={needsAnalyticsConsent(tags)} marketing={needsMarketingConsent(tags)} policyUrl={config.data.consent.policy_url} onDecide={setConsent} />
}

/** Layout das páginas públicas do domínio (login, recuperação de senha, convite). */
export function PublicMarketingLayout() {
  return (
    <>
      <Outlet />
      <PublicMarketing />
    </>
  )
}
