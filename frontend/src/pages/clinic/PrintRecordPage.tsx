import { useQuery } from '@tanstack/react-query'
import { useParams } from 'react-router-dom'
import { Button } from '../../components/ui/Button'
import { ErrorState, LoadingState } from '../../components/ui/States'
import { getPrintable } from '../../features/clinic/api'
import type { PrescriptionItem } from '../../features/clinic/api'

const TITLE: Record<string, string> = { prescription: 'Receituário', certificate: 'Atestado', exam_request: 'Solicitação de exames' }
const longDate = (iso: string) => new Date(iso).toLocaleDateString('pt-BR', { day: '2-digit', month: 'long', year: 'numeric' })
const cpf = (d: string | null) => (d && d.length === 11 ? `${d.slice(0, 3)}.${d.slice(3, 6)}.${d.slice(6, 9)}-${d.slice(9)}` : d)

/** Documento clínico para imprimir (receita, atestado, pedido de exames), com cabeçalho da clínica e assinatura. */
export default function PrintRecordPage() {
  const { id = '' } = useParams()
  const record = useQuery({ queryKey: ['clinic', 'print', id], queryFn: () => getPrintable(id) })
  if (record.isLoading) return <LoadingState />
  if (record.isError || !record.data) return <ErrorState onRetry={() => void record.refetch()} />
  const r = record.data
  const a = r.company.address
  const city = a?.city ? `${a.city}${a.state ? `/${a.state}` : ''}` : ''
  return (
    <div className="min-h-dvh bg-canvas p-4 print:bg-white print:p-0">
      <div className="mx-auto mb-3 flex max-w-2xl justify-end gap-2 print:hidden">
        <Button variant="primary" onClick={() => window.print()}>Imprimir</Button>
      </div>
      <article className="mx-auto flex min-h-[26cm] max-w-2xl flex-col gap-6 bg-white p-10 text-[15px] leading-relaxed text-black shadow-dialog print:shadow-none">
        <header className="border-b border-black/30 pb-3 text-center">
          <p className="text-lg font-bold">{r.company.name}</p>
          <p className="text-xs">{[a?.street && `${a.street}${a.number ? `, ${a.number}` : ''}`, a?.district, city].filter(Boolean).join(' · ')}</p>
        </header>
        <h1 className="text-center text-xl font-semibold uppercase tracking-wide">{TITLE[r.kind] ?? r.kind_label}</h1>
        <p>Paciente: <strong>{r.patient.name}</strong>{r.patient.document ? ` · CPF ${cpf(r.patient.document)}` : ''}</p>
        <section className="flex-1">
          {r.kind === 'prescription' && (
            <ol className="flex list-decimal flex-col gap-3 pl-6">
              {(r.body.items as PrescriptionItem[]).map((i, n) => (
                <li key={n}><strong>{i.medication}</strong>{i.dosage && <span> ........ {i.dosage}</span>}{i.instructions && <span className="block">{i.instructions}</span>}</li>
              ))}
            </ol>
          )}
          {r.kind === 'exam_request' && <ul className="flex list-disc flex-col gap-1 pl-6">{(r.body.items as string[]).map((x, n) => <li key={n}>{x}</li>)}</ul>}
          {r.kind === 'certificate' && (
            <p>
              Atesto, para os devidos fins, que <strong>{r.patient.name}</strong> foi atendido(a) nesta data
              {r.body.days ? <>, necessitando de <strong>{r.body.days} dia(s)</strong> de afastamento de suas atividades a partir de {longDate(r.created_at)}</> : ''}.
              {r.body.cid && <> CID: {r.body.cid}.</>}
            </p>
          )}
          {r.body.text && <p className="mt-4 whitespace-pre-wrap">{r.body.text}</p>}
        </section>
        <footer className="flex flex-col items-center gap-1 pt-10 text-center">
          <p>{city ? `${city}, ` : ''}{longDate(r.created_at)}</p>
          <div className="mt-10 w-72 border-t border-black pt-1">
            <p className="font-semibold">{r.signature.name}</p>
            {r.signature.council && <p className="text-sm">{r.signature.council}</p>}
            {r.signature.specialty && <p className="text-sm">{r.signature.specialty}</p>}
          </div>
        </footer>
      </article>
    </div>
  )
}
