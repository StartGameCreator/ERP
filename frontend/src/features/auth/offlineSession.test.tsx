import { renderHook, waitFor } from '@testing-library/react'
import { AxiosError } from 'axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { tenantUser } from '../../test/fixtures'
import { useAuthStore } from '../../stores/authStore'
import { fetchMe } from './api'
import { useAuthBootstrap } from './useAuthBootstrap'

vi.mock('./api', async (original) => ({ ...(await original<typeof import('./api')>()), fetchMe: vi.fn() }))

describe('sessão do caixa off-line', () => {
  beforeEach(() => { localStorage.clear(); useAuthStore.setState({ user: null, status: 'unknown', offline: false }) })

  it('sem rede, entra com o último usuário deste aparelho', async () => {
    useAuthStore.getState().setUser(tenantUser(['pos.sell']))
    useAuthStore.setState({ user: null, status: 'unknown' })
    vi.mocked(fetchMe).mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
    renderHook(() => useAuthBootstrap())
    await waitFor(() => expect(useAuthStore.getState().status).toBe('authenticated'))
    expect(useAuthStore.getState().offline).toBe(true)
  })

  it('sessão recusada (não é falta de rede) ou sem usuário guardado: vai para o login', async () => {
    vi.mocked(fetchMe).mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
    renderHook(() => useAuthBootstrap())
    await waitFor(() => expect(useAuthStore.getState().status).toBe('anonymous'))
  })
})
