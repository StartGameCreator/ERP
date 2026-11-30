import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { defineFiscalProfile, getFiscalProfile, getFiscalSettings, saveCreditRate, saveFiscalSettings, type FiscalProfile, type FiscalProfileInput, type FiscalSettings, type Presumption, type Regime } from '../../features/fiscal/api'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (d: string) => new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR')
const ANNEXES = ['I', 'II', 'III', 'IV', 'V']
const PIS_COFINS: Record<FiscalProfile['pis_cofins_regime'], string> = { mei: 'MEI (no DAS)', simples: 'No DAS do Simples', cumulative: 'Cumulativo', non_cumulative: 'Não cumulativo' }
const IRPJ: Record<FiscalProfile['irpj_period'], string> = { none: 'No DAS', quarterly: 'Trimestral', annual_estimate: 'Anual por estimativa mensal' }

/** Resumo do que o regime implica (calculado pelo servidor; aqui só exibido). */
function Summary({ p }: { p: FiscalProfile }) {
  const items: Array<[string, string]> = [
    ['Regime', p.regime_label],
    ['Vigência', p.valid_until ? `${date(p.valid_from)} a ${date(p.valid_until)}` : `Desde ${date(p.valid_from)}`],
    ['CRT na NF-e', String(p.crt)],
    ['PIS/COFINS', PIS_COFINS[p.pis_cofins_regime]],
    ['IRPJ/CSLL', IRPJ[p.irpj_period] + (p.estimate_method ? ` (${p.estimate_method === 'balance' ? 'balancete de suspensão/redução' : 'receita bruta'})` : '')],
  ]
  if (p.simples_annexes?.length) items.push(['Anexos do Simples', p.simples_annexes.join(', ') + (p.simples_sublimit_exceeded ? ' · sublimite excedido' : '')])
  if (p.main_cnae) items.push(['CNAE principal', p.main_cnae])
  return (
    <dl className="grid gap-3 sm:grid-cols-2" aria-label="Resumo do regime">
      {items.map(([k, v]) => (
        <div key={k}>
          <dt className="text-xs text-[var(--muted)]">{k}</dt>
          <dd className="text-sm font-medium">{v}</dd>
        </div>
      ))}
    </dl>
  )
}

function nextMonthStart(): string {
  const d = new Date()
  const next = new Date(d.getFullYear(), d.getMonth() + 1, 1)
  return `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-01`
}

function DefineForm({ regimes, hasCurrent }: { regimes: Record<Regime, string>; hasCurrent: boolean }) {
  const client = useQueryClient()
  const [regime, setRegime] = useState<Regime>('simples')
  const [validFrom, setValidFrom] = useState(() => (hasCurrent ? nextMonthStart() : `${new Date().getFullYear()}-01-01`))
  const [annexes, setAnnexes] = useState<string[]>(['I'])
  const [sublimit, setSublimit] = useState(false)
  const [period, setPeriod] = useState<'quarterly' | 'annual_estimate'>('annual_estimate')
  const [method, setMethod] = useState<'revenue' | 'balance'>('revenue')
  const [cnae, setCnae] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})

  const save = useMutation({
    mutationFn: () => {
      const input: FiscalProfileInput = { regime, valid_from: validFrom, main_cnae: cnae.replace(/\D/g, '') || undefined }
      if (regime === 'simples') Object.assign(input, { simples_annexes: annexes, simples_sublimit_exceeded: sublimit })
      if (regime === 'real') Object.assign(input, { irpj_period: period, estimate_method: period === 'annual_estimate' ? method : undefined })
      return defineFiscalProfile(input)
    },
    onSuccess: () => { setErrors({}); void client.invalidateQueries({ queryKey: ['fiscal', 'profile'] }); toast.success('Regime tributário definido') },
    onError: (e: unknown) => {
      const err = toApiError(e)
      setErrors(Object.fromEntries(Object.entries(err.details).map(([k, v]) => [k, v[0] ?? ''])))
      toast.error('Não foi possível salvar', Object.values(err.details)[0]?.[0] ?? err.message)
    },
  })

  return (
    <form noValidate className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      <div className="grid gap-4 sm:grid-cols-3">
        <SelectField label="Regime" value={regime} onChange={(e) => setRegime(e.target.value as Regime)} options={Object.entries(regimes).map(([value, label]) => ({ value, label }))} />
        <TextField label="Vale a partir de" type="date" value={validFrom} onChange={(e) => setValidFrom(e.target.value)} error={errors.valid_from} />
        <TextField label="CNAE principal" inputMode="numeric" placeholder="0000000" value={cnae} onChange={(e) => setCnae(e.target.value)} error={errors.main_cnae} />
      </div>
      {regime === 'simples' && (
        <fieldset className="flex flex-col gap-2">
          <legend className="text-sm font-medium">Anexos do Simples Nacional das atividades</legend>
          <div className="flex flex-wrap gap-4">
            {ANNEXES.map((a) => (
              <CheckboxField key={a} label={`Anexo ${a}`} checked={annexes.includes(a)} onChange={(e) => setAnnexes((cur) => (e.target.checked ? [...cur, a] : cur.filter((x) => x !== a)))} />
            ))}
          </div>
          {errors.simples_annexes && <p role="alert" className="text-sm text-[var(--danger)]">{errors.simples_annexes}</p>}
          <CheckboxField label="Receita acima do sublimite estadual/municipal (ICMS e ISS fora do DAS — CRT 2)" checked={sublimit} onChange={(e) => setSublimit(e.target.checked)} />
        </fieldset>
      )}
      {regime === 'real' && (
        <div className="grid gap-4 sm:grid-cols-2">
          <SelectField label="Apuração do IRPJ/CSLL" value={period} onChange={(e) => setPeriod(e.target.value as typeof period)} error={errors.irpj_period}
            options={[{ value: 'annual_estimate', label: 'Anual, com estimativa mensal' }, { value: 'quarterly', label: 'Trimestral' }]} />
          {period === 'annual_estimate' && (
            <SelectField label="Base da estimativa mensal" value={method} onChange={(e) => setMethod(e.target.value as typeof method)} error={errors.estimate_method}
              options={[{ value: 'revenue', label: 'Receita bruta × presunção' }, { value: 'balance', label: 'Balancete de suspensão/redução' }]} />
          )}
        </div>
      )}
      <p className="text-sm text-[var(--muted)]">
        O CRT da nota e o regime do PIS/COFINS são definidos pelo regime. {hasCurrent && 'O regime atual será encerrado na véspera da nova vigência; o histórico é mantido.'}
      </p>
      <div><Button type="submit" variant="primary" loading={save.isPending}>Definir regime</Button></div>
    </form>
  )
}

/** Parâmetros de cálculo (módulo fiscal): Tema 69 e alíquota mensal de crédito do Simples. */
const PRESUMPTION_FIELDS: Array<[keyof Presumption, string]> = [['goods_irpj', 'Mercadorias — IRPJ'], ['goods_csll', 'Mercadorias — CSLL'], ['services_irpj', 'Serviços — IRPJ'], ['services_csll', 'Serviços — CSLL']]

/** Presunção do IRPJ/CSLL (Lucro Presumido): padrão legal ajustável pela empresa/contador. */
function PresumptionForm({ settings, canManage }: { settings: FiscalSettings; canManage: boolean }) {
  const client = useQueryClient()
  const [values, setValues] = useState(() => Object.fromEntries(PRESUMPTION_FIELDS.map(([k]) => [k, settings.presumption[k].replace('.', ',')])) as Record<keyof Presumption, string>)
  const save = useMutation({
    mutationFn: () => saveFiscalSettings({ exclude_icms_from_pis_cofins: settings.exclude_icms_from_pis_cofins, presumption: Object.fromEntries(PRESUMPTION_FIELDS.map(([k]) => [k, values[k].replace(',', '.')])) as Presumption }),
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['fiscal', 'settings'] }); toast.success('Presunção atualizada') },
    onError: (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message),
  })
  return (
    <fieldset className="flex flex-col gap-2">
      <legend className="text-sm font-medium">Presunção do IRPJ/CSLL (%) {settings.presumption_customized && <Badge tone="warning">Ajustada pela empresa</Badge>}</legend>
      <p className="text-xs text-muted">Padrão: mercadorias 8% / 12%; serviços 32% / 32%. Ajuste só com orientação do contador (ex.: revenda de combustível 1,6%).</p>
      <form noValidate className="grid gap-3 sm:grid-cols-5 sm:items-end" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        {PRESUMPTION_FIELDS.map(([k, label]) => (
          <TextField key={k} label={label} inputMode="decimal" disabled={!canManage} value={values[k]} onChange={(e) => setValues((v) => ({ ...v, [k]: e.target.value }))} />
        ))}
        {canManage && <Button type="submit" loading={save.isPending}>Salvar presunção</Button>}
      </form>
    </fieldset>
  )
}

function CalculationSettings({ settings, canManage, isSimples, isPresumido }: { settings: FiscalSettings; canManage: boolean; isSimples: boolean; isPresumido: boolean }) {
  const client = useQueryClient()
  const [period, setPeriod] = useState(() => new Date().toISOString().slice(0, 7))
  const [rate, setRate] = useState('')
  const onError = (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message)
  const refresh = () => void client.invalidateQueries({ queryKey: ['fiscal', 'settings'] })
  const toggle = useMutation({ mutationFn: (v: boolean) => saveFiscalSettings({ exclude_icms_from_pis_cofins: v }), onSuccess: () => { refresh(); toast.success('Parâmetro atualizado') }, onError })
  const credit = useMutation({ mutationFn: () => saveCreditRate({ period, rate: rate.replace(',', '.') }), onSuccess: () => { refresh(); setRate(''); toast.success('Alíquota de crédito salva') }, onError })
  return (
    <div className="flex flex-col gap-4">
      <CheckboxField
        label="Excluir o ICMS destacado da base de PIS/COFINS (Tema 69 do STF) — Presumido e Real"
        checked={settings.exclude_icms_from_pis_cofins}
        disabled={!canManage || toggle.isPending}
        onChange={(e) => toggle.mutate(e.target.checked)}
      />
      {isPresumido && <PresumptionForm key={JSON.stringify(settings.presumption)} settings={settings} canManage={canManage} />}
      {isSimples && (
        <div className="flex flex-col gap-2">
          <p className="text-sm font-medium">Crédito de ICMS do Simples ao comprador (CSOSN 101/201)</p>
          {canManage && (
            <form noValidate className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); credit.mutate() }}>
              <TextField label="Mês" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} />
              <TextField label="Alíquota de crédito (%)" inputMode="decimal" value={rate} onChange={(e) => setRate(e.target.value)} />
              <Button type="submit" disabled={!/^\d+([.,]\d{1,4})?$/.test(rate.trim())} loading={credit.isPending}>Salvar alíquota</Button>
            </form>
          )}
          <ul aria-label="Alíquotas de crédito por mês" className="text-sm">
            {settings.simples_credit_rates.map((r) => <li key={r.period}>{r.period.split('-').reverse().join('/')}: {Number(r.rate).toLocaleString('pt-BR')}%</li>)}
            {settings.simples_credit_rates.length === 0 && <li className="text-muted">Nenhuma alíquota informada.</li>}
          </ul>
        </div>
      )}
    </div>
  )
}

/** Regime tributário da empresa (com histórico por vigência). */
export default function FiscalProfilePage() {
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'fiscal.manage')
  const profile = useQuery({ queryKey: ['fiscal', 'profile'], queryFn: getFiscalProfile })
  const fiscalModule = Boolean(user?.modules.includes('fiscal'))
  const settings = useQuery({ queryKey: ['fiscal', 'settings'], queryFn: getFiscalSettings, enabled: fiscalModule })
  const d = profile.data
  return (
    <>
      <PageHeader title="Regime tributário" description="MEI, Simples Nacional, Lucro Presumido ou Lucro Real — com vigência e histórico." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Regime tributário' }]} />
      {profile.isLoading && <LoadingState />}
      {profile.isError && <ErrorState onRetry={() => void profile.refetch()} />}
      {d && (
        <div className="flex max-w-4xl flex-col gap-6">
          <Section title="Regime vigente">
            {d.current ? <Summary p={d.current} /> : <p className="text-sm text-[var(--muted)]">Nenhum regime definido. Defina o regime para que o sistema calcule os tributos.</p>}
          </Section>
          {canManage && (
            <Section title={d.current ? 'Mudar de regime' : 'Definir regime'} description="A vigência começa sempre no 1º dia de um mês.">
              <DefineForm regimes={d.regimes} hasCurrent={d.current !== null} />
            </Section>
          )}
          {settings.data && (
            <Section title="Parâmetros de cálculo" description="Usados no cálculo dos tributos dos pedidos de venda.">
              <CalculationSettings settings={settings.data} canManage={canManage} isSimples={d.current?.regime === 'simples' || d.current?.regime === 'mei'} isPresumido={d.current?.regime === 'presumido'} />
            </Section>
          )}
          {d.history.length > 0 && (
            <Section title="Histórico">
              <ul className="flex flex-col gap-2" aria-label="Histórico de regimes">
                {d.history.map((h) => (
                  <li key={h.id} className="flex items-center justify-between gap-2 text-sm">
                    <span>{h.regime_label}</span>
                    <span className="flex items-center gap-2 text-[var(--muted)]">
                      {h.valid_until ? `${date(h.valid_from)} a ${date(h.valid_until)}` : `desde ${date(h.valid_from)}`}
                      {!h.valid_until && <Badge tone="success">Vigente</Badge>}
                    </span>
                  </li>
                ))}
              </ul>
            </Section>
          )}
        </div>
      )}
    </>
  )
}
