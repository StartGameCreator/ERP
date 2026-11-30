import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { activateContingency, createTestCertificate, deactivateContingency, getEmitter, saveEmitter, sefazStatus, uploadCertificate } from '../../features/fiscal/api'
import type { Emitter, SefazStatus } from '../../features/fiscal/api'
import { useBranches } from '../../features/trade/hooks'
import { toApiError } from '../../lib/api'
import { can } from '../../lib/permissions'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'

const date = (d: string | null) => (d ? new Date(`${d}T12:00:00`).toLocaleDateString('pt-BR') : '—')
const fail = (e: unknown) => toast.error('Não foi possível salvar', Object.values(toApiError(e).details)[0]?.[0] ?? toApiError(e).message)

function Certificate({ branchId, emitter, canManage }: { branchId: string; emitter: Emitter; canManage: boolean }) {
  const client = useQueryClient()
  const [file, setFile] = useState<File | null>(null)
  const [password, setPassword] = useState('')
  const done = (message: string) => { void client.invalidateQueries({ queryKey: ['fiscal', 'emitter', branchId] }); setPassword(''); setFile(null); toast.success(message) }
  const upload = useMutation({ mutationFn: () => uploadCertificate(branchId, file!, password), onSuccess: () => done('Certificado instalado'), onError: fail })
  const test = useMutation({ mutationFn: () => createTestCertificate(branchId), onSuccess: () => done('Certificado de teste gerado'), onError: fail })
  const cert = emitter.certificate
  return (
    <div className="flex flex-col gap-4">
      {cert ? (
        <dl aria-label="Certificado instalado" className="grid gap-3 sm:grid-cols-3">
          <div className="sm:col-span-3"><dt className="text-xs text-muted">Titular</dt><dd className="font-medium">{cert.subject}</dd></div>
          <div><dt className="text-xs text-muted">CNPJ</dt><dd>{cert.cnpj ?? 'não identificado'}</dd></div>
          <div><dt className="text-xs text-muted">Válido até</dt><dd>{date(cert.valid_until)}</dd></div>
          <div><dt className="text-xs text-muted">Situação</dt><dd>{cert.expiring ? <Badge tone="warning">Vence em {cert.days_left} dias</Badge> : <Badge tone="success">Válido</Badge>}</dd></div>
        </dl>
      ) : (
        <p className="text-sm text-muted">Nenhum certificado A1 instalado nesta filial.</p>
      )}
      {canManage && (
        <form noValidate className="flex flex-wrap items-end gap-3" onSubmit={(e) => { e.preventDefault(); upload.mutate() }}>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Arquivo do certificado A1 (.pfx)</span>
            <input type="file" accept=".pfx,.p12" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
          </label>
          <TextField label="Senha do certificado" type="password" autoComplete="off" value={password} onChange={(e) => setPassword(e.target.value)} />
          <Button type="submit" variant="primary" disabled={!file || !password} loading={upload.isPending}>Instalar certificado</Button>
          {emitter.environment === 2 && <Button onClick={() => test.mutate()} loading={test.isPending}>Gerar certificado de teste</Button>}
        </form>
      )}
      {emitter.environment === 2 && <p className="text-xs text-muted">O certificado de teste permite gerar, assinar e validar notas sem um A1 real; a SEFAZ não o aceita para autorização.</p>}
    </div>
  )
}

function Numbering({ branchId, emitter, canManage }: { branchId: string; emitter: Emitter; canManage: boolean }) {
  const client = useQueryClient()
  const [d, setD] = useState({ nfe_series: String(emitter.nfe_series), nfe_next_number: String(emitter.nfe_next_number), nfce_series: String(emitter.nfce_series), nfce_next_number: String(emitter.nfce_next_number), csc_id: emitter.csc_id ?? '', csc_token: '', nfse_series: String(emitter.nfse_series ?? 1), nfse_next_number: String(emitter.nfse_next_number ?? 1) })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: keyof typeof d, v: string) => setD((s) => ({ ...s, [k]: v }))
  const save = useMutation({
    mutationFn: () => saveEmitter(branchId, {
      nfe_series: Number(d.nfe_series), nfe_next_number: Number(d.nfe_next_number), nfce_series: Number(d.nfce_series), nfce_next_number: Number(d.nfce_next_number),
      csc_id: d.csc_id.trim() || null, ...(d.csc_token.trim() ? { csc_token: d.csc_token.trim() } : {}),
      nfse_series: Number(d.nfse_series), nfse_next_number: Number(d.nfse_next_number),
    }),
    onSuccess: () => { setErrors({}); set('csc_token', ''); void client.invalidateQueries({ queryKey: ['fiscal', 'emitter', branchId] }); toast.success('Configuração salva') },
    onError: (e: unknown) => { setErrors(Object.fromEntries(Object.entries(toApiError(e).details).map(([k, v]) => [k, v[0] ?? '']))); fail(e) },
  })
  const field = (k: keyof typeof d, label: string, extra: Record<string, unknown> = {}) => (
    <TextField label={label} value={d[k]} error={errors[k]} disabled={!canManage} onChange={(e) => set(k, e.target.value)} {...extra} />
  )
  return (
    <form noValidate className="grid gap-4 sm:grid-cols-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
      {field('nfe_series', 'Série NF-e', { inputMode: 'numeric' })}
      {field('nfe_next_number', 'Próximo número NF-e', { inputMode: 'numeric' })}
      {field('nfce_series', 'Série NFC-e', { inputMode: 'numeric' })}
      {field('nfce_next_number', 'Próximo número NFC-e', { inputMode: 'numeric' })}
      {field('nfse_series', 'Série da DPS (NFS-e)', { inputMode: 'numeric' })}
      {field('nfse_next_number', 'Próximo número da DPS', { inputMode: 'numeric' })}
      {field('csc_id', 'Identificador do CSC (NFC-e)', { inputMode: 'numeric' })}
      <div className="sm:col-span-2">{field('csc_token', emitter.has_csc ? 'CSC (deixe vazio para manter o atual)' : 'CSC (código de segurança da SEFAZ)', { type: 'password', autoComplete: 'off' })}</div>
      {canManage && <div className="flex items-end"><Button type="submit" variant="primary" loading={save.isPending}>Salvar</Button></div>}
    </form>
  )
}

const CONTINGENCY_LABEL: Record<number, string> = { 4: 'EPEC (registro no Ambiente Nacional)', 6: 'SVC-AN (SEFAZ Virtual do Ambiente Nacional)', 7: 'SVC-RS (SEFAZ Virtual do RS)' }

/** Status da SEFAZ e contingência por modelo: NF-e (SVC ou EPEC) e NFC-e (off-line). */
function Contingency({ branchId, emitter, canManage }: { branchId: string; emitter: Emitter; canManage: boolean }) {
  const client = useQueryClient()
  const [status, setStatus] = useState<Partial<Record<55 | 65, SefazStatus>>>({})
  const [mode, setMode] = useState<'svc' | 'epec'>('svc')
  const [reason, setReason] = useState('')
  const done = (message: string) => { setReason(''); void client.invalidateQueries({ queryKey: ['fiscal', 'emitter', branchId] }); toast.success(message) }
  const check = useMutation({ mutationFn: (model: 55 | 65) => sefazStatus(branchId, model), onSuccess: (r, model) => setStatus((s) => ({ ...s, [model]: r })), onError: fail })
  const activate = useMutation({ mutationFn: (input: { model: 55 | 65; mode: 'svc' | 'epec' | 'offline' }) => activateContingency(branchId, { ...input, reason }), onSuccess: () => done('Contingência ativada'), onError: fail })
  const deactivate = useMutation({ mutationFn: (model: 55 | 65) => deactivateContingency(branchId, model), onSuccess: () => done('Emissão normal retomada'), onError: fail })
  const row = (model: 55 | 65, label: string, active: string | null) => (
    <div className="flex flex-col gap-2 rounded-md border border-line p-3">
      <div className="flex flex-wrap items-center gap-2">
        <strong>{label}</strong>
        {active ? <Badge tone="warning">Em contingência: {active}</Badge> : <Badge tone="success">Emissão normal</Badge>}
        <Button size="sm" loading={check.isPending && check.variables === model} onClick={() => check.mutate(model)}>Verificar SEFAZ</Button>
        {status[model] && (status[model]!.online ? <Badge tone="success">SEFAZ em operação</Badge> : <Badge tone="danger">SEFAZ sem resposta</Badge>)}
        {canManage && active && <Button size="sm" variant="primary" loading={deactivate.isPending} onClick={() => deactivate.mutate(model)}>Voltar à emissão normal ({label})</Button>}
      </div>
      {status[model]?.suggestion && <p className="text-sm text-warning">{status[model]!.suggestion}</p>}
    </div>
  )
  return (
    <div className="flex flex-col gap-3">
      {row(55, 'NF-e', emitter.contingency ? CONTINGENCY_LABEL[emitter.contingency.type] ?? String(emitter.contingency.type) : null)}
      {row(65, 'NFC-e', emitter.nfce_offline ? 'off-line' : null)}
      {canManage && (!emitter.contingency || !emitter.nfce_offline) && (
        <div className="grid gap-3 sm:grid-cols-4">
          <div className="sm:col-span-2"><TextField label="Justificativa da contingência" value={reason} onChange={(e) => setReason(e.target.value)} hint="Mínimo de 15 caracteres; vai impressa na nota." /></div>
          {!emitter.contingency && (
            <SelectField label="Contingência da NF-e" value={mode} onChange={(e) => setMode(e.target.value as 'svc' | 'epec')}
              options={[{ value: 'svc', label: 'SVC (SEFAZ virtual)' }, { value: 'epec', label: 'EPEC' }]} />
          )}
          <div className="flex flex-wrap items-end gap-2">
            {!emitter.contingency && <Button disabled={reason.trim().length < 15} loading={activate.isPending} onClick={() => activate.mutate({ model: 55, mode })}>Ativar na NF-e</Button>}
            {!emitter.nfce_offline && <Button disabled={reason.trim().length < 15} loading={activate.isPending} onClick={() => activate.mutate({ model: 65, mode: 'offline' })}>NFC-e off-line</Button>}
          </div>
        </div>
      )}
      <p className="text-xs text-muted">Se a SEFAZ não responder na hora da venda, a NFC-e já sai em contingência off-line sozinha. Notas em contingência são enviadas automaticamente quando a SEFAZ volta (NFC-e off-line: até 24 horas).</p>
    </div>
  )
}

/** Emissor por filial: certificado A1, séries e numeração, CSC da NFC-e. */
export default function EmitterSettingsPage() {
  const canManage = can(useAuthStore((s) => s.user), 'fiscal.manage')
  const branches = useBranches()
  const [selected, setSelected] = useState('')
  const branchId = selected || branches.data?.[0]?.id || ''
  const emitter = useQuery({ queryKey: ['fiscal', 'emitter', branchId], queryFn: () => getEmitter(branchId), enabled: branchId !== '' })
  return (
    <>
      <PageHeader title="Emissor de notas" description="Cada filial emite com o próprio CNPJ, certificado e numeração. Ambiente: homologação." breadcrumbs={[{ label: 'Dashboard', to: '/' }, { label: 'Fiscal' }, { label: 'Emissor de notas' }]} />
      <div className="flex max-w-4xl flex-col gap-6">
        <div className="max-w-sm">
          <SelectField label="Filial" value={branchId} onChange={(e) => setSelected(e.target.value)} options={(branches.data ?? []).map((b) => ({ value: b.id, label: b.name }))} />
        </div>
        {emitter.data && (
          <>
            <Section title="Certificado digital A1" description="Guardado criptografado; a senha nunca é exibida.">
              <Certificate key={`${branchId}-cert`} branchId={branchId} emitter={emitter.data} canManage={canManage} />
            </Section>
            <Section title="SEFAZ e contingência" description="Verifique o serviço e entre em contingência quando a SEFAZ da UF estiver fora do ar.">
              <Contingency key={`${branchId}-cont`} branchId={branchId} emitter={emitter.data} canManage={canManage} />
            </Section>
            <Section title="Séries, numeração e CSC">
              <Numbering key={`${branchId}-${emitter.data.nfe_next_number}-${emitter.data.nfce_next_number}`} branchId={branchId} emitter={emitter.data} canManage={canManage} />
            </Section>
          </>
        )}
      </div>
    </>
  )
}
