import { QueryClientProvider } from '@tanstack/react-query'
import { RouterProvider } from 'react-router-dom'
import { queryClient } from './lib/queryClient'
import { router } from './router'
import { Toaster } from './components/ui/Toast'
import { useBrandBootstrap } from './features/brand/useBrandBootstrap'

function BrandBootstrap() {
  useBrandBootstrap()
  return null
}

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <BrandBootstrap />
      <RouterProvider router={router} />
      <Toaster />
    </QueryClientProvider>
  )
}
