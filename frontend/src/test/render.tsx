import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render } from '@testing-library/react'
import type { ReactElement } from 'react'
import { MemoryRouter } from 'react-router-dom'
import type { User } from '../lib/types'
import { useAuthStore } from '../stores/authStore'
import { fakeUser } from './fixtures'

interface Options {
  user?: User
  route?: string
}

/** Renderiza com React Query, roteador e usuário autenticado (para testar telas completas). */
export function renderWithProviders(ui: ReactElement, options: Options = {}) {
  useAuthStore.setState({ user: options.user ?? fakeUser, status: 'authenticated' })
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[options.route ?? '/']}>{ui}</MemoryRouter>
    </QueryClientProvider>,
  )
}
