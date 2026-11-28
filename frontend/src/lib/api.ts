import axios from 'axios'
import type { AxiosRequestConfig } from 'axios'
import type { ApiErrorBody, ApiMeta, ApiSuccess } from './types'
import { useAuthStore } from '../stores/authStore'

export class ApiError extends Error {
  code: string
  status: number
  details: Record<string, string[]>

  constructor(message: string, code: string, status: number, details: Record<string, string[]> = {}) {
    super(message)
    this.name = 'ApiError'
    this.code = code
    this.status = status
    this.details = details
  }
}

function normalizeDetails(details: unknown): Record<string, string[]> {
  if (typeof details !== 'object' || details === null || Array.isArray(details)) return {}
  const out: Record<string, string[]> = {}
  for (const [key, value] of Object.entries(details as Record<string, unknown>)) {
    out[key] = Array.isArray(value) ? value.map(String) : [String(value)]
  }
  return out
}

/** Converte qualquer falha (axios, rede, desconhecida) em ApiError. */
export function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) return error
  if (axios.isAxiosError(error)) {
    const body = error.response?.data as Partial<ApiErrorBody> | undefined
    if (body?.error) {
      return new ApiError(body.error.message, body.error.code, error.response?.status ?? 0, normalizeDetails(body.error.details))
    }
    if (!error.response) return new ApiError('Sem conexão com o servidor.', 'NETWORK_ERROR', 0)
    return new ApiError('Erro inesperado.', 'HTTP_ERROR', error.response.status)
  }
  return new ApiError('Erro inesperado.', 'UNKNOWN', 0)
}

export const http = axios.create({
  baseURL: '/api/v1',
  withCredentials: true,
  withXSRFToken: true,
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
})

http.interceptors.response.use(
  (response) => response,
  (error: unknown) => {
    const apiError = toApiError(error)
    // Sessão expirada: derruba o estado local; o guard de rotas redireciona ao login.
    if (apiError.status === 401 && apiError.code === 'UNAUTHENTICATED') {
      useAuthStore.getState().clear()
    }
    return Promise.reject(apiError)
  },
)

export async function request<T>(config: AxiosRequestConfig): Promise<{ data: T; meta: ApiMeta }> {
  const response = await http.request<ApiSuccess<T>>(config)
  return { data: response.data.data, meta: response.data.meta }
}

/** Obtém o cookie XSRF-TOKEN do Sanctum (necessário antes de login/POST em modo SPA). */
export async function ensureCsrfCookie(): Promise<void> {
  await axios.get('/sanctum/csrf-cookie', { withCredentials: true })
}
