import { ref, watch, type Ref } from 'vue'
import { useRoute, useRouter, type LocationQuery } from 'vue-router'

export interface QueryParamSpec<T extends string | number> {
  key: string
  default: T
  allowed?: readonly T[]
  parse?: (raw: string) => T | null
}

// Coalesce multiple synchronous ref updates in the same tick into one router.replace
// so switching a filter while resetting page=1 never races stale query objects.
let pendingPatch: Record<string, string | undefined> | null = null
let pendingRouter: ReturnType<typeof useRouter> | null = null
let pendingRoute: ReturnType<typeof useRoute> | null = null
let flushScheduled = false

function scheduleQueryPatch(
  router: ReturnType<typeof useRouter>,
  route: ReturnType<typeof useRoute>,
  key: string,
  value: string | undefined,
) {
  pendingRouter = router
  pendingRoute = route
  if (!pendingPatch) pendingPatch = {}
  pendingPatch[key] = value

  if (flushScheduled) return
  flushScheduled = true

  queueMicrotask(() => {
    flushScheduled = false
    const patch = pendingPatch
    const r = pendingRouter
    const currentRoute = pendingRoute
    pendingPatch = null
    if (!patch || !r || !currentRoute) return

    const nextQuery: LocationQuery = { ...currentRoute.query }
    let changed = false
    for (const [k, v] of Object.entries(patch)) {
      const current = nextQuery[k]
      const currentStr = Array.isArray(current) ? current[0] : (current ?? undefined)
      if (v === undefined) {
        if (k in nextQuery) {
          delete nextQuery[k]
          changed = true
        }
      } else if (currentStr !== v) {
        nextQuery[k] = v
        changed = true
      }
    }

    if (changed) {
      void r.replace({ query: nextQuery })
    }
  })
}

function readRawParam(query: LocationQuery, key: string): string | undefined {
  const val = query[key]
  if (Array.isArray(val)) return val[0] ?? undefined
  return typeof val === 'string' ? val : undefined
}

export function useUrlStringParam<T extends string>(
  key: string,
  defaultValue: T,
  allowed: readonly T[],
): Ref<T>
export function useUrlStringParam<T extends string = string>(
  key: string,
  defaultValue: string,
): Ref<T>
export function useUrlStringParam<T extends string = string>(
  key: string,
  defaultValue: string,
  allowed?: readonly T[],
): Ref<T> {
  const route = useRoute()
  const router = useRouter()

  const parse = (raw: string | undefined): T => {
    if (raw === undefined || raw === '') return defaultValue as T
    if (allowed && !allowed.includes(raw as T)) return defaultValue as T
    return raw as T
  }

  const state = ref<T>(parse(readRawParam(route.query, key))) as Ref<T>

  watch(state, (val) => {
    scheduleQueryPatch(router, route, key, val === defaultValue || val === '' ? undefined : String(val))
  }, { flush: 'sync' })

  watch(
    () => readRawParam(route.query, key),
    (raw) => {
      if (pendingPatch && key in pendingPatch) return
      const parsed = parse(raw)
      if (state.value !== parsed) state.value = parsed
    },
    { flush: 'sync' },
  )

  return state
}

export function useUrlNumberParam(
  key: string,
  defaultValue = 1,
  min = 1,
): Ref<number> {
  const route = useRoute()
  const router = useRouter()

  const parse = (raw: string | undefined): number => {
    if (!raw) return defaultValue
    const n = Number(raw)
    if (!Number.isInteger(n) || n < min) return defaultValue
    return n
  }

  const state = ref<number>(parse(readRawParam(route.query, key)))

  watch(state, (val) => {
    const normalized = Number.isInteger(val) && val >= min ? val : defaultValue
    scheduleQueryPatch(router, route, key, normalized === defaultValue ? undefined : String(normalized))
  }, { flush: 'sync' })

  watch(
    () => readRawParam(route.query, key),
    (raw) => {
      if (pendingPatch && key in pendingPatch) return
      const parsed = parse(raw)
      if (state.value !== parsed) state.value = parsed
    },
    { flush: 'sync' },
  )

  return state
}
