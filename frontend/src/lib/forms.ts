import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'
import type { ApiError } from './api'

/** Mostra no formulário os erros de validação (422) devolvidos pela API. */
export function applyServerErrors<T extends FieldValues>(setError: UseFormSetError<T>, error: ApiError): void {
  for (const [field, messages] of Object.entries(error.details)) {
    setError(field as Path<T>, { type: 'server', message: messages[0] })
  }
}
