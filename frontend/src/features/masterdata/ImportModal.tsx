import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useId, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { toast } from '../../stores/toastStore'
import { downloadTemplate, runImport } from './api'
import type { ImportEntity, ImportResult } from './api'

const LABELS: Record<ImportEntity, { title: string; file: string; queryKey: string }> = {
  people: { title: 'Importar pessoas', file: 'modelo-pessoas.csv', queryKey: 'people' },
  products: { title: 'Importar produtos e serviços', file: 'modelo-produtos.csv', queryKey: 'products' },
}

/** Importação CSV em dois passos: prévia (nada é gravado) e confirmação (tudo ou nada). */
export function ImportModal({ entity, open, onClose }: { entity: ImportEntity; open: boolean; onClose: () => void }) {
  return open ? <ImportFlow entity={entity} onClose={onClose} /> : null
}

function ImportFlow({ entity, onClose }: { entity: ImportEntity; onClose: () => void }) {
  const client = useQueryClient()
  const inputId = useId()
  const [file, setFile] = useState<File | null>(null)
  const [preview, setPreview] = useState<ImportResult | null>(null)
  const label = LABELS[entity]

  const template = useMutation({
    mutationFn: () => downloadTemplate(entity),
    onSuccess: (blob) => {
      const url = URL.createObjectURL(blob)
      const link = document.createElement('a')
      link.href = url
      link.download = label.file
      link.click()
      URL.revokeObjectURL(url)
    },
    onError: (e: unknown) => toast.error('Não foi possível baixar o modelo', toApiError(e).message),
  })
  const check = useMutation({
    mutationFn: (f: File) => runImport(entity, f, false),
    onSuccess: setPreview,
    onError: (e: unknown) => toast.error('Arquivo recusado', toApiError(e).details.file?.[0] ?? toApiError(e).message),
  })
  const confirm = useMutation({
    mutationFn: () => runImport(entity, file!, true),
    onSuccess: (result) => {
      void client.invalidateQueries({ queryKey: [label.queryKey] })
      toast.success('Importação concluída', `${result.imported} registro(s) importado(s).`)
      onClose()
    },
    onError: (e: unknown) => toast.error('Nada foi importado', toApiError(e).message),
  })

  const ready = preview !== null && preview.errors.length === 0 && preview.valid > 0

  return (
    <Modal
      open
      onClose={onClose}
      title={label.title}
      size="lg"
      footer={
        <>
          <Button onClick={onClose}>Fechar</Button>
          <Button variant="primary" disabled={!ready} loading={confirm.isPending} onClick={() => confirm.mutate()}>
            {ready ? `Importar ${preview.valid} registro(s)` : 'Importar'}
          </Button>
        </>
      }
    >
      <ol className="flex list-decimal flex-col gap-4 pl-5 text-sm">
        <li>
          Baixe o modelo, preencha no Excel ou similar e salve como CSV.{' '}
          <Button size="sm" variant="ghost" loading={template.isPending} onClick={() => template.mutate()}>
            Baixar modelo
          </Button>
        </li>
        <li className="flex flex-col gap-2">
          <label htmlFor={inputId}>Escolha o arquivo para conferir (nada é gravado nesta etapa):</label>
          <input
            id={inputId}
            type="file"
            accept=".csv,text/csv"
            onChange={(e) => {
              const chosen = e.target.files?.[0] ?? null
              setFile(chosen)
              setPreview(null)
              if (chosen) check.mutate(chosen)
            }}
            className="text-sm file:mr-3 file:h-9 file:cursor-pointer file:rounded-ctl file:border file:border-line file:bg-surface file:px-3 file:text-sm"
          />
        </li>
      </ol>

      {check.isPending && <p className="mt-4 text-sm text-muted">Conferindo o arquivo…</p>}
      {preview && (
        <div className="mt-4 flex flex-col gap-3" aria-live="polite">
          <p className="text-sm">
            {preview.total} linha(s) · <strong className="text-success">{preview.valid} válida(s)</strong>
            {preview.errors.length > 0 && <> · <strong className="text-danger">{preview.errors.length} erro(s)</strong></>}
          </p>
          {preview.errors.length > 0 && (
            <>
              <p role="alert" className="text-sm text-danger">Corrija os erros e envie o arquivo de novo. Com erro, nada é importado.</p>
              <div className="max-h-64 overflow-y-auto rounded-ctl border border-line">
                <table className="w-full text-left text-xs">
                  <caption className="sr-only">Erros da importação</caption>
                  <thead className="bg-surface-2 text-muted">
                    <tr>
                      <th scope="col" className="px-3 py-2">Linha</th>
                      <th scope="col" className="px-3 py-2">Coluna</th>
                      <th scope="col" className="px-3 py-2">Problema</th>
                    </tr>
                  </thead>
                  <tbody>
                    {preview.errors.map((err, i) => (
                      <tr key={i} className="border-t border-line">
                        <td className="px-3 py-1.5">{err.line}</td>
                        <td className="px-3 py-1.5 font-mono">{err.column}</td>
                        <td className="px-3 py-1.5">{err.message}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </div>
      )}
    </Modal>
  )
}
