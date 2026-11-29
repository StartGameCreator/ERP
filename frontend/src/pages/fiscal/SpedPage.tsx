import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { downloadSpedFile, generateSped, getSpedSettings, listSpedFiles, saveSpedSettings } from '../../features/fiscal/api'
import type { SpedAccountant, SpedCodeKey, SpedFile, SpedKind, SpedSettings } from '../../features/fiscal/api'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const previousMonth = () => {
  const d = new Date()
  d.setDate(1)
  d.setMonth(d.getMonth() - 1)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}
const monthLabel = (p: string) => p.split('-').reverse().join('/')
const KIND_LABEL: Record<SpedKind, string> = { icms_ipi: 'EFD ICMS/IPI', contribuicoes: 'EFD-Contribuições' }
const CODE_LABEL: Record<SpedCodeKey, string> = {
  icms_rec: 'Código de receita do ICMS (E116)', fcp_rec: 'Código de receita do FCP', st_rec: 'Código de receita do ICMS-ST (E250)',
  difal_rec: 'Código de receita do DIFAL (E316)', ciap_adjustment: 'Código de ajuste do CIAP (E111)',
}
const fail = (title: string) => (e: unknown) => toast.error(title, Object.values(toApiError(e).details).flat()[0] ?? toApiError(e).message)

/** Resultado das checagens internas de um arquivo. */
function Report({ file }: { file: SpedFile }) {
  const { errors, warnings } = file.report
  if (errors.length === 0 && warnings.length === 0) return <p className="text-sm text-success">Nenhum problema encontrado nas checagens internas.</p>
  return (
    <div className="flex flex-col gap-2 text-sm">
      {errors.length > 0 && (
        <ul aria-label="Erros" className="list-disc pl-5 text-danger">{errors.map((e) => <li key={e}>{e}</li>)}</ul>
      )}
      {warnings.length > 0 && (
        <ul aria-label="Avisos" className="list-disc pl-5 text-warning">{warnings.map((w) => <li key={w}>{w}</li>)}</ul>
      )}
    </div>
  )
}

function GenerateSection({ settings, canManage }: { settings: SpedSettings; canManage: boolean }) {
  const queryClient = useQueryClient()
  const [kind, setKind] = useState<SpedKind>('icms_ipi')
  const [period, setPeriod] = useState(previousMonth())
  const [branchId, setBranchId] = useState(settings.establishments[0]?.branch_id ?? '')
  const [inventoryDate, setInventoryDate] = useState('')
  const [last, setLast] = useState<SpedFile | null>(null)
  const generate = useMutation({
    mutationFn: () => generateSped({ kind, period, ...(kind === 'icms_ipi' ? { branch_id: branchId, ...(inventoryDate ? { inventory_date: inventoryDate } : {}) } : {}) }),
    onSuccess: (file) => {
      setLast(file)
      void queryClient.invalidateQueries({ queryKey: ['sped', 'files'] })
      if (file.status === 'ok') toast.success('Arquivo gerado', 'Baixe e valide no PVA da Receita Federal.')
      else toast.error('Arquivo gerado com erros', 'Corrija os itens apontados antes de levar ao PVA.')
    },
    onError: fail('Não foi possível gerar o arquivo'),
  })

  return (
    <Section title="Gerar arquivo" description="A EFD ICMS/IPI é uma por estabelecimento (inscrição estadual); a EFD-Contribuições é uma para a empresa toda.">
      <form className="grid gap-3 sm:grid-cols-4" onSubmit={(e) => { e.preventDefault(); generate.mutate() }}>
        <SelectField label="Arquivo" value={kind} onChange={(e) => setKind(e.target.value as SpedKind)}
          options={[{ value: 'icms_ipi', label: KIND_LABEL.icms_ipi }, { value: 'contribuicoes', label: KIND_LABEL.contribuicoes }]} />
        <TextField label="Mês" type="month" value={period} onChange={(e) => setPeriod(e.target.value)} required />
        {kind === 'icms_ipi' && (
          <>
            <SelectField label="Estabelecimento" value={branchId} onChange={(e) => setBranchId(e.target.value)}
              options={settings.establishments.map((b) => ({ value: b.branch_id, label: `${b.name} (${b.uf})` }))} />
            <TextField label="Inventário (bloco H)" type="date" value={inventoryDate} onChange={(e) => setInventoryDate(e.target.value)}
              hint="Opcional. Ex.: 31/12 do ano anterior, no arquivo de fevereiro." />
          </>
        )}
        <div className="sm:col-span-4">
          <Button type="submit" variant="primary" disabled={!canManage} loading={generate.isPending}>Gerar arquivo</Button>
        </div>
      </form>
      {last && (
        <div className="mt-4 flex flex-col gap-2 rounded-md border border-line p-3" data-testid="last-file">
          <div className="flex flex-wrap items-center gap-2">
            <strong>{KIND_LABEL[last.kind]} — {monthLabel(last.period)}{last.branch ? ` — ${last.branch.name}` : ''}</strong>
            <Badge tone={last.status === 'ok' ? 'success' : 'danger'}>{last.status === 'ok' ? 'Sem erros' : 'Com erros'}</Badge>
            <span className="text-xs text-muted">{last.lines} linhas</span>
            <Button variant="secondary" size="sm" onClick={() => void downloadSpedFile(last)}>Baixar</Button>
          </div>
          <Report file={last} />
        </div>
      )}
    </Section>
  )
}

function SettingsSection({ settings, canManage }: { settings: SpedSettings; canManage: boolean }) {
  const queryClient = useQueryClient()
  const empty: SpedAccountant = { name: '', cpf: '', crc: '', email: '', city_ibge: '', phone: '' }
  const [accountant, setAccountant] = useState<SpedAccountant>(settings.accountant ?? empty)
  const [codes, setCodes] = useState(settings.codes)
  const [account, setAccount] = useState(settings.inventory_account ?? '')
  const [establishments, setEstablishments] = useState(settings.establishments)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const save = useMutation({
    mutationFn: () => saveSpedSettings({
      accountant: Object.fromEntries(Object.entries(accountant).map(([k, v]) => [k, v === '' ? null : v])) as unknown as SpedAccountant,
      inventory_account: account || null, codes,
      establishments: establishments.map(({ branch_id, efd_profile, efd_activity }) => ({ branch_id, efd_profile, efd_activity })),
    }),
    onSuccess: (saved) => { setErrors({}); queryClient.setQueryData(['sped', 'settings'], saved); toast.success('Configurações do SPED salvas') },
    onError: (e) => {
      const details = toApiError(e).details
      setErrors(Object.fromEntries(Object.entries(details).map(([k, v]) => [k, v[0]])))
      fail('Não foi possível salvar')(e)
    },
  })
  const field = (k: keyof SpedAccountant, label: string, extra: Record<string, unknown> = {}) => (
    <TextField label={label} value={String(accountant[k] ?? '')} error={errors[`accountant.${k}`]} disabled={!canManage}
      onChange={(e) => setAccountant({ ...accountant, [k]: e.target.value })} {...extra} />
  )

  return (
    <Section title="Configurações do SPED" description="Dados do contador (registro 0100), códigos que variam por estado e o perfil da EFD de cada estabelecimento.">
      <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <fieldset className="grid gap-3 sm:grid-cols-3">
          <legend className="mb-2 text-sm font-semibold">Contador</legend>
          {field('name', 'Nome')}{field('cpf', 'CPF')}{field('crc', 'CRC')}
          {field('email', 'E-mail', { type: 'email' })}{field('phone', 'Telefone')}{field('city_ibge', 'Município (código IBGE)')}
        </fieldset>
        {Object.entries(codes).map(([uf, values]) => (
          <fieldset key={uf} className="grid gap-3 sm:grid-cols-3">
            <legend className="mb-2 text-sm font-semibold">Códigos da UF {uf}</legend>
            {(Object.keys(CODE_LABEL) as SpedCodeKey[]).map((k) => (
              <TextField key={k} label={`${CODE_LABEL[k]} — ${uf}`} value={values[k] ?? ''} disabled={!canManage}
                hint={values[k] ? undefined : 'Confira na tabela da SEFAZ'} onChange={(e) => setCodes({ ...codes, [uf]: { ...values, [k]: e.target.value } })} />
            ))}
          </fieldset>
        ))}
        <TextField label="Conta contábil do estoque (H010)" value={account} disabled={!canManage} onChange={(e) => setAccount(e.target.value)} />
        <fieldset className="flex flex-col gap-2">
          <legend className="mb-2 text-sm font-semibold">Estabelecimentos</legend>
          {establishments.map((b, i) => (
            <div key={b.branch_id} className="grid gap-3 sm:grid-cols-3">
              <span className="self-center text-sm">{b.name} ({b.uf})</span>
              <SelectField label={`Perfil da EFD — ${b.name}`} value={b.efd_profile} disabled={!canManage}
                onChange={(e) => setEstablishments(establishments.map((x, j) => (j === i ? { ...x, efd_profile: e.target.value as 'A' | 'B' | 'C' } : x)))}
                options={['A', 'B', 'C'].map((p) => ({ value: p, label: `Perfil ${p}` }))} />
              <SelectField label={`Atividade — ${b.name}`} value={String(b.efd_activity)} disabled={!canManage}
                onChange={(e) => setEstablishments(establishments.map((x, j) => (j === i ? { ...x, efd_activity: Number(e.target.value) as 0 | 1 } : x)))}
                options={[{ value: '1', label: 'Outros (comércio, serviços)' }, { value: '0', label: 'Industrial ou equiparado (apura IPI)' }]} />
            </div>
          ))}
        </fieldset>
        {canManage && <div><Button type="submit" variant="primary" loading={save.isPending}>Salvar configurações</Button></div>}
      </form>
    </Section>
  )
}

export default function SpedPage() {
  const user = useAuthStore((s) => s.user)
  const canManage = can(user, 'fiscal.manage')
  const settings = useQuery({ queryKey: ['sped', 'settings'], queryFn: getSpedSettings })
  const files = useQuery({ queryKey: ['sped', 'files'], queryFn: listSpedFiles })

  if (settings.isLoading) return <LoadingState />
  if (settings.isError || !settings.data) return <ErrorState onRetry={() => void settings.refetch()} />

  return (
    <div className="flex flex-col gap-6">
      <PageHeader title="SPED fiscal" description="Gere a EFD ICMS/IPI e a EFD-Contribuições a partir das notas e apurações. A validação, a assinatura e a transmissão são feitas no PVA da Receita Federal." />
      <GenerateSection settings={settings.data} canManage={canManage} />
      <Section title="Arquivos gerados">
        {files.isLoading ? <LoadingState /> : (files.data?.files ?? []).length === 0 ? <p className="text-sm text-muted">Nenhum arquivo gerado ainda.</p> : (
          <table className="w-full text-left text-sm">
            <caption className="sr-only">Arquivos SPED gerados</caption>
            <thead className="text-xs text-muted"><tr><th scope="col">Arquivo</th><th scope="col">Mês</th><th scope="col">Estabelecimento</th><th scope="col">Situação</th><th scope="col">Gerado em</th><th scope="col"><span className="sr-only">Ações</span></th></tr></thead>
            <tbody>
              {files.data?.files.map((f) => (
                <tr key={f.id} className="border-t border-line">
                  <td>{KIND_LABEL[f.kind]}</td><td>{monthLabel(f.period)}</td><td>{f.branch?.name ?? 'Empresa'}</td>
                  <td><Badge tone={f.status === 'ok' ? 'success' : 'danger'}>{f.status === 'ok' ? 'Sem erros' : `${f.report.errors.length} erro(s)`}</Badge></td>
                  <td>{new Date(f.created_at).toLocaleString('pt-BR')}</td>
                  <td className="text-right"><Button variant="ghost" size="sm" onClick={() => void downloadSpedFile(f)} aria-label={`Baixar ${KIND_LABEL[f.kind]} ${monthLabel(f.period)}`}>Baixar</Button></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </Section>
      <SettingsSection settings={settings.data} canManage={canManage} />
    </div>
  )
}
