import { ref } from 'vue'
import { useAuth } from './useAuth'
import { onDomainSync } from './useRealtimeSync'

// Shared reactive singleton so every contract type dropdown stays in sync when
// types are created, used as templates, archived/deactivated, or reactivated.
const sharedContractTypes = ref<string[]>([])
const sharedLoading = ref(false)
const sharedError = ref<string | null>(null)
let syncRegistered = false
let inFlightFetch: Promise<string[]> | null = null

// Contract "types" are stored as contract-management's `contract_categories`
// lookup table. Only active categories are returned by /lookups/categories.
export function useContractTypes() {
  const { state: authState } = useAuth()

  const fetchContractTypes = async (force = false): Promise<string[]> => {
    if (!force && inFlightFetch) return inFlightFetch

    sharedLoading.value = true
    sharedError.value = null

    const req = (async () => {
      try {
        const apiBase = import.meta.env.VITE_CONTRACT_API_URL as string
        const sessionId = localStorage.getItem('session_id')
        const res = await fetch(`${apiBase}/lookups/categories`, {
          credentials: 'same-origin',
          headers: {
            'Authorization': `Bearer ${authState.token || ''}`,
            'Accept': 'application/json',
            ...(sessionId ? { 'X-Session-ID': sessionId } : {}),
          },
        })

        if (!res.ok) throw new Error('Failed to fetch contract types')

        const json = await res.json()
        sharedContractTypes.value = (json.data || []) as string[]
        return sharedContractTypes.value
      } catch (err) {
        sharedError.value = err instanceof Error ? err.message : 'Failed to fetch contract types'
        return sharedContractTypes.value
      } finally {
        sharedLoading.value = false
        inFlightFetch = null
      }
    })()

    inFlightFetch = req
    return req
  }

  if (!syncRegistered) {
    syncRegistered = true
    onDomainSync(['workflows'], () => {
      void fetchContractTypes(true)
    })
  }

  return {
    loading: sharedLoading,
    error: sharedError,
    contractTypes: sharedContractTypes,
    fetchContractTypes,
  }
}
