import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField } from '../../components/ui/FormField'
import { PageHeader } from '../../components/ui/PageHeader'
import { Section } from '../../components/ui/Section'
import { createTestCertificate, getEmitter, saveEmitter, uploadCertificate } from '../../features/fiscal/api'
import type { Emitter } from '../../features/fiscal/api'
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
  const [d, setD] = useState({ nfe_series: String(emitter.nfe_series), nfe_next_number: String(emitter.nfe_next_number), nfce_series: String(emitter.nfce_series), nfce_next_number: String(emitter.nfce_next_number), csc_id: emitter.csc_id ?? '', csc_token: '' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: keyof typeof d, v: string) => setD((s) => ({ ...s, [k]: v }))
  const save = useMutation({
    mutationFn: () => saveEmitter(branchId, {
      nfe_series: Number(d.nfe_series), nfe_next_number: Number(d.nfe_next_number), nfce_series: Number(d.nfce_series), nfce_next_number: Number(d.nfce_next_number),
      csc_id: d.csc_id.trim() || null, ...(d.csc_token.trim() ? { csc_token: d.csc_token.trim() } : {}),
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
      {field('csc_id', 'Identificador do CSC (NFC-e)', { inputMode: 'numeric' })}
      <div className="sm:col-span-2">{field('csc_token', emitter.has_csc ? 'CSC (deixe vazio para manter o atual)' : 'CSC (código de segurança da SEFAZ)', { type: 'password', autoComplete: 'off' })}</div>
      {canManage && <div className="flex items-end"><Button type="submit" variant="primary" loading={save.isPending}>Salvar</Button></div>}
    </form>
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
            <Section title="Séries, numeração e CSC">
              <Numbering key={`${branchId}-${emitter.data.nfe_next_number}-${emitter.data.nfce_next_number}`} branchId={branchId} emitter={emitter.data} canManage={canManage} />
            </Section>
          </>
        )}
      </div>
    </>
  )
}
