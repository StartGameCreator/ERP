import { useMutation, useQueries, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { CheckboxField, SelectField, TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { UFS } from '../../lib/br'
import { toast } from '../../stores/toastStore'
import { listCsts, saveRule, TAX_LABELS } from './api'
import type { FiscalOperation, FiscalRule, FiscalRuleInput, Tax } from './api'

type Field = { name: string; label: string; hint?: string; kind?: 'text' | 'check' | 'cst' | 'select'; cst?: 'icms' | 'csosn' | 'ipi' | 'pis_cofins'; options?: Array<{ value: string; label: string }> }

/** Campos do resultado de cada tributo (o servidor valida o formato). */
const RESULT_FIELDS: Record<Tax, Field[]> = {
  cfop: [{ name: 'code', label: 'CFOP', hint: '4 dígitos' }],
  icms: [
    { name: 'cst', label: 'CST (regime normal)', kind: 'cst', cst: 'icms' },
    { name: 'csosn', label: 'CSOSN (Simples/MEI)', kind: 'cst', cst: 'csosn' },
    { name: 'rate', label: 'Alíquota (%)', hint: '"auto" = tabela oficial (interna, 7/12% ou 4%)' },
    { name: 'base_reduction_pct', label: 'Redução da base (%)' },
    { name: 'deferral_pct', label: 'Diferimento (%)' },
    { name: 'fcp_rate', label: 'FCP (%)' },
    { name: 'destination_rate', label: 'Alíquota interna do destino p/ DIFAL (%)', hint: 'Vazio = modal do destino' },
    { name: 'exemption_reason', label: 'Motivo da desoneração (motDesICMS)' },
  ],
  icms_st: [
    { name: 'mva_pct', label: 'MVA original (%)' },
    { name: 'adjust_mva', label: 'Ajustar MVA nas interestaduais (Conv. ICMS 142/2018)', kind: 'check' },
    { name: 'internal_rate', label: 'Alíquota interna do destino (%)', hint: '"auto" = modal do destino' },
    { name: 'base_reduction_pct', label: 'Redução da base da ST (%)' },
    { name: 'fcp_st_rate', label: 'FCP-ST (%)' },
  ],
  ipi: [
    { name: 'cst', label: 'CST do IPI', kind: 'cst', cst: 'ipi' },
    { name: 'rate', label: 'Alíquota (%)' },
    { name: 'enquadramento', label: 'Código de enquadramento', hint: '3 dígitos (999 = tributação normal)' },
  ],
  pis_cofins: [
    { name: 'cst', label: 'CST PIS/COFINS', kind: 'cst', cst: 'pis_cofins' },
    { name: 'pis_rate', label: 'PIS (%)' },
    { name: 'cofins_rate', label: 'COFINS (%)' },
    { name: 'revenue_nature', label: 'Natureza da receita (CST 04 a 09)' },
  ],
  ibs_cbs: [
    { name: 'cst', label: 'CST CBS/IBS', hint: '3 dígitos' },
    { name: 'class_trib', label: 'cClassTrib', hint: '6 dígitos' },
    { name: 'cbs_rate', label: 'CBS (%)' },
    { name: 'ibs_uf_rate', label: 'IBS estadual (%)' },
    { name: 'ibs_mun_rate', label: 'IBS municipal (%)' },
  ],
  iss: [
    { name: 'rate', label: 'Alíquota do ISS (%)', hint: '2% a 5%; no Simples, a efetiva (usada só quando o tomador retém)' },
    { name: 'taxation', label: 'Tributação (tribISSQN)', kind: 'select', options: [{ value: '1', label: '1 – Tributável' }, { value: '2', label: '2 – Imunidade' }, { value: '3', label: '3 – Exportação' }, { value: '4', label: '4 – Não incidência' }] },
    { name: 'withholding', label: 'Retenção pelo tomador', kind: 'select', options: [{ value: 'never', label: 'Nunca' }, { value: 'company_customer', label: 'Quando o tomador é PJ (lei municipal)' }, { value: 'always', label: 'Sempre' }] },
    { name: 'base_reduction_pct', label: 'Redução da base (%)' },
  ],
}

const ANY = { value: '', label: 'Qualquer' }
const REGIMES = [ANY, { value: 'mei', label: 'MEI' }, { value: 'simples', label: 'Simples Nacional' }, { value: 'presumido', label: 'Lucro Presumido' }, { value: 'real', label: 'Lucro Real' }]
const UF_OPTIONS = [ANY, ...UFS.map((uf) => ({ value: uf, label: uf }))]

type Draft = Record<string, string | boolean>

function toDraft(rule: FiscalRule | null, tax: Tax): Draft {
  const conditions = ['operation_kind', 'operation_id', 'issuer_regime', 'uf_origin', 'uf_destination', 'scope', 'recipient_type', 'ncm_prefix', 'cest', 'item_nature', 'municipality', 'service_code'] as const
  const draft: Draft = {
    tax, name: rule?.name ?? '', valid_from: rule?.valid_from ?? new Date().toISOString().slice(0, 10), valid_until: rule?.valid_until ?? '',
    legal_act: rule?.legal_act ?? '', notes: rule?.notes ?? '', validated: rule?.validated ?? false, active: rule?.active ?? true,
    final_consumer: rule?.final_consumer === null || rule?.final_consumer === undefined ? '' : String(rule.final_consumer),
    product_origin: rule?.product_origin === null || rule?.product_origin === undefined ? '' : String(rule.product_origin),
  }
  for (const c of conditions) draft[c] = (rule?.[c] as string | null | undefined) ?? ''
  for (const f of RESULT_FIELDS[tax]) {
    const value = rule?.result[f.name]
    draft[`result.${f.name}`] = f.kind === 'check' ? value === true : value === undefined ? ((f.name === 'rate' && tax !== 'iss') || f.name === 'internal_rate' ? 'auto' : (f.options?.[0]?.value ?? '')) : String(value)
  }
  return draft
}

interface Props {
  rule: FiscalRule | null
  tax: Tax
  operations: FiscalOperation[]
  kinds: Record<string, string>
  /** Regra da plataforma vista por uma empresa: só leitura, com opção de criar uma exceção a partir dela. */
  readOnly: boolean
  onCopy?: () => void
  onClose: () => void
}

export function RuleFormModal({ rule, tax, operations, kinds, readOnly, onCopy, onClose }: Props) {
  const client = useQueryClient()
  const formId = useId()
  const [d, setD] = useState<Draft>(() => toDraft(rule, tax))
  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: string, v: string | boolean) => setD((s) => ({ ...s, [k]: v }))
  const text = (k: string) => (d[k] as string) ?? ''
  const fields = RESULT_FIELDS[tax]
  const cstTaxes = [...new Set(fields.filter((f) => f.cst).map((f) => f.cst!))]
  const cstQueries = useQueries({ queries: cstTaxes.map((t) => ({ queryKey: ['fiscal', 'csts', t], queryFn: () => listCsts(t), staleTime: Infinity })) })
  const cstOptions = (t: string) => cstQueries[cstTaxes.indexOf(t as never)]?.data ?? []

  const mutation = useMutation({
    mutationFn: () => {
      const result: Record<string, string | boolean> = {}
      for (const f of fields) {
        const v = d[`result.${f.name}`]
        if (f.kind === 'check') result[f.name] = v === true
        else if (typeof v === 'string' && v.trim() !== '') result[f.name] = v.trim().replace(',', '.')
      }
      const nullable = (k: string) => text(k).trim() || null
      const input: FiscalRuleInput = {
        tax, name: text('name').trim(), result, valid_from: text('valid_from'), valid_until: nullable('valid_until'),
        legal_act: nullable('legal_act'), notes: nullable('notes'), validated: d.validated === true, active: d.active === true,
        operation_kind: nullable('operation_kind'), operation_id: nullable('operation_id'), issuer_regime: nullable('issuer_regime') as FiscalRuleInput['issuer_regime'],
        uf_origin: nullable('uf_origin'), uf_destination: nullable('uf_destination'), scope: nullable('scope') as FiscalRuleInput['scope'],
        recipient_type: nullable('recipient_type') as FiscalRuleInput['recipient_type'], ncm_prefix: nullable('ncm_prefix')?.replace(/\D/g, '') ?? null,
        cest: nullable('cest')?.replace(/\D/g, '') ?? null, item_nature: nullable('item_nature') as FiscalRuleInput['item_nature'],
        municipality: nullable('municipality')?.replace(/\D/g, '') ?? null, service_code: nullable('service_code'),
        final_consumer: text('final_consumer') === '' ? null : text('final_consumer') === 'true',
        product_origin: text('product_origin') === '' ? null : Number(text('product_origin')),
      }
      return saveRule(input, rule?.id || undefined)
    },
    onSuccess: () => {
      void client.invalidateQueries({ queryKey: ['fiscal', 'rules'] })
      toast.success(rule?.id ? 'Regra atualizada' : 'Regra criada')
      onClose()
    },
    onError: (e: unknown) => {
      const error = toApiError(e)
      if (error.code === 'VALIDATION_ERROR') setErrors(Object.fromEntries(Object.entries(error.details).map(([k, v]) => [k, v[0] ?? ''])))
      else toast.error('Não foi possível salvar', error.message)
    },
  })

  const select = (name: string, label: string, options: Array<{ value: string; label: string }>) => (
    <SelectField label={label} value={text(name)} error={errors[name]} disabled={readOnly} onChange={(e) => set(name, e.target.value)} options={options} />
  )
  const input = (name: string, label: string, hint?: string) => (
    <TextField label={label} hint={hint} value={text(name)} error={errors[name]} disabled={readOnly} onChange={(e) => set(name, e.target.value)} />
  )
  const title = readOnly ? `Regra da plataforma — ${TAX_LABELS[tax]}` : `${rule?.id ? 'Editar' : 'Nova'} regra de ${TAX_LABELS[tax]}`

  return (
    <Modal
      open
      onClose={onClose}
      title={title}
      size="lg"
      footer={
        readOnly ? (
          <>
            <Button onClick={onClose}>Fechar</Button>
            {onCopy && <Button variant="primary" onClick={onCopy}>Criar exceção da empresa</Button>}
          </>
        ) : (
          <>
            <Button onClick={onClose}>Cancelar</Button>
            <Button type="submit" form={formId} variant="primary" loading={mutation.isPending}>Salvar</Button>
          </>
        )
      }
    >
      <form id={formId} noValidate className="flex flex-col gap-5" onSubmit={(e) => { e.preventDefault(); setErrors({}); mutation.mutate() }}>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="sm:col-span-2">{input('name', 'Nome da regra')}</div>
        </div>

        <fieldset className="grid gap-4 sm:grid-cols-3">
          <legend className="mb-2 text-sm font-medium">Quando aplicar (vazio = qualquer)</legend>
          {select('operation_kind', 'Tipo de operação', [ANY, ...Object.entries(kinds).map(([value, label]) => ({ value, label }))])}
          {select('operation_id', 'Natureza específica', [ANY, ...operations.map((o) => ({ value: o.id, label: o.name }))])}
          {select('issuer_regime', 'Regime do emitente', REGIMES)}
          {select('uf_origin', 'UF de origem', UF_OPTIONS)}
          {select('uf_destination', 'UF de destino', UF_OPTIONS)}
          {select('scope', 'Âmbito', [ANY, { value: 'state', label: 'Interna' }, { value: 'interstate', label: 'Interestadual' }])}
          {select('recipient_type', 'Destinatário', [ANY, { value: 'contributor', label: 'Contribuinte do ICMS' }, { value: 'exempt', label: 'Contribuinte isento' }, { value: 'non_contributor', label: 'Não contribuinte' }])}
          {select('final_consumer', 'Consumidor final', [ANY, { value: 'true', label: 'Sim' }, { value: 'false', label: 'Não' }])}
          {select('item_nature', 'Natureza do item', [ANY, { value: 'resale', label: 'Revenda' }, { value: 'production', label: 'Produção própria' }, { value: 'service', label: 'Serviço' }])}
          {tax === 'iss' ? (
            <>
              {input('municipality', 'Município de incidência (IBGE)', '7 dígitos — ex.: 5208707 Goiânia, 5300108 Brasília')}
              {input('service_code', 'Item da LC 116', 'Ex.: 17.01')}
            </>
          ) : (
            <>
              {input('ncm_prefix', 'NCM (ou início do NCM)', '2 a 8 dígitos')}
              {input('cest', 'CEST')}
              {select('product_origin', 'Origem da mercadoria', [ANY, ...Array.from({ length: 9 }, (_, i) => ({ value: String(i), label: String(i) }))])}
            </>
          )}
        </fieldset>

        <fieldset className="grid gap-4 sm:grid-cols-2">
          <legend className="mb-2 text-sm font-medium">Resultado — {TAX_LABELS[tax]}</legend>
          {errors.result && <p role="alert" className="text-xs text-danger sm:col-span-2">{errors.result}</p>}
          {fields.map((f) => {
            const key = `result.${f.name}`
            if (f.kind === 'check') return <div key={key} className="flex items-end sm:col-span-2"><CheckboxField label={f.label} disabled={readOnly} checked={d[key] === true} onChange={(e) => set(key, e.target.checked)} /></div>
            if (f.kind === 'select') return <div key={key}>{select(key, f.label, f.options ?? [])}</div>
            if (f.kind === 'cst') return <div key={key}>{select(key, f.label, [{ value: '', label: '—' }, ...cstOptions(f.cst!).map((c) => ({ value: c.code, label: `${c.code} – ${c.description}` }))])}</div>
            return <div key={key}>{input(key, f.label, f.hint)}</div>
          })}
        </fieldset>

        <fieldset className="grid gap-4 sm:grid-cols-2">
          <legend className="mb-2 text-sm font-medium">Vigência e fonte</legend>
          <TextField label="Vale de" type="date" value={text('valid_from')} error={errors.valid_from} disabled={readOnly} onChange={(e) => set('valid_from', e.target.value)} />
          <TextField label="Vale até" type="date" value={text('valid_until')} error={errors.valid_until} disabled={readOnly} onChange={(e) => set('valid_until', e.target.value)} />
          <div className="sm:col-span-2">{input('legal_act', 'Fonte legal', 'Lei, decreto, convênio, artigo')}</div>
          <div className="sm:col-span-2">{input('notes', 'Observações')}</div>
          <CheckboxField label="Conferida pelo contador" disabled={readOnly} checked={d.validated === true} onChange={(e) => set('validated', e.target.checked)} />
          <CheckboxField label="Ativa" disabled={readOnly} checked={d.active === true} onChange={(e) => set('active', e.target.checked)} />
        </fieldset>
      </form>
    </Modal>
  )
}
