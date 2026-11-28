import { QueryClient } from '@tanstack/react-query'
import { toApiError } from './api'

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      refetchOnWindowFocus: false,
      retry: (failureCount, error) => {
        const status = toApiError(error).status
        if ([401, 403, 404, 422].includes(status)) return false
        return failureCount < 2
      },
    },
  },
})
