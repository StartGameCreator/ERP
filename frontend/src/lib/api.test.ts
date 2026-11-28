import { AxiosError } from 'axios'
import type { InternalAxiosRequestConfig } from 'axios'
import { describe, expect, it } from 'vitest'
import { ApiError, toApiError } from './api'

function axiosFailure(status: number, data: unknown): AxiosError {
  const config = { headers: {} } as InternalAxiosRequestConfig
  return new AxiosError('falha', 'ERR_BAD_REQUEST', config, null, {
    status,
    statusText: '',
    headers: {},
    config,
    data,
  })
}

describe('cliente HTTP', () => {
  it('converte o envelope de erro da API em ApiError', () => {
    const err = toApiError(
      axiosFailure(422, {
        success: false,
        error: { code: 'VALIDATION_ERROR', message: 'Dados inválidos.', details: { email: ['E-mail inválido.'] } },
      }),
    )
    expect(err).toBeInstanceOf(ApiError)
    expect(err.code).toBe('VALIDATION_ERROR')
    expect(err.status).toBe(422)
    expect(err.details.email).toEqual(['E-mail inválido.'])
  })

  it('aceita details vazio (lista) sem quebrar', () => {
    const err = toApiError(axiosFailure(401, { success: false, error: { code: 'UNAUTHENTICATED', message: 'x', details: [] } }))
    expect(err.details).toEqual({})
  })

  it('erro de rede vira NETWORK_ERROR', () => {
    const config = { headers: {} } as InternalAxiosRequestConfig
    const err = toApiError(new AxiosError('Network Error', 'ERR_NETWORK', config))
    expect(err.code).toBe('NETWORK_ERROR')
  })
})
