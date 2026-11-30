import { useQuery } from '@tanstack/react-query'
import { useDebounced } from '../../lib/useDebounced'
import { listPeople } from '../masterdata/api'
import { listBranches } from '../tenancy/api'

/** Filiais ativas da empresa (para escolher onde vende/compra/movimenta). */
export function useBranches() {
  return useQuery({ queryKey: ['branches', 'options'], queryFn: async () => (await listBranches({ per_page: 100, status: 'active' })).rows, staleTime: 60_000 })
}

/** Pessoas com um papel (cliente/fornecedor), por busca. */
export function usePeople(role: 'customer' | 'supplier', q = '') {
  const search = useDebounced(q)
  return useQuery({ queryKey: ['people', 'options', role, search], queryFn: async () => (await listPeople({ role, q: search })).rows })
}
