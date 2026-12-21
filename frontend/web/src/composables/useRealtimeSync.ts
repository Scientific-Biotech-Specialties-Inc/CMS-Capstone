import { getCurrentInstance, onUnmounted, ref } from 'vue'

export type DomainResource =
  | 'contracts'
  | 'approvals'
  | 'execution'
  | 'amendments'
  | 'vendors'
  | 'documents'
  | 'workflows'
  | 'users'
  | 'playbook'
  | 'risk_assessment'
  | 'system'

export interface DomainSyncEvent {
  resource: DomainResource | string
  action: string
  entityId: string | number | null
  contractId: string | number | null
  actorId: number | null
  timestamp: string
}

type SyncListener = (event: DomainSyncEvent) => void

const listeners = new Set<SyncListener>()
const syncCounters = ref<Record<string, number>>({})
const lastEvent = ref<DomainSyncEvent | null>(null)

export function emitDomainSync(raw: any): DomainSyncEvent {
  const evt: DomainSyncEvent = {
    resource: String(raw?.resource ?? 'system'),
    action: String(raw?.action ?? 'updated'),
    entityId: raw?.entity_id ?? raw?.entityId ?? null,
    contractId: raw?.contract_id ?? raw?.contractId ?? null,
    actorId: raw?.actor_id ?? raw?.actorId ?? null,
    timestamp: String(raw?.timestamp ?? new Date().toISOString()),
  }

  lastEvent.value = evt
  syncCounters.value = {
    ...syncCounters.value,
    [evt.resource]: (syncCounters.value[evt.resource] ?? 0) + 1,
  }

  for (const listener of listeners) {
    try {
      listener(evt)
    } catch (err) {
      console.error('Domain sync listener failed:', err)
    }
  }

  return evt
}

export interface OnDomainSyncOptions {
  debounceMs?: number
  contractId?: string | number
}

/**
 * Subscribe a Vue view or composable to live `domain_sync` SSE events.
 * Automatically unsubscribes on component unmount and debounces bursts.
 */
export function onDomainSync(
  resources: Array<DomainResource | string> | '*',
  handler: (event: DomainSyncEvent) => void | Promise<void>,
  options: OnDomainSyncOptions = {},
): () => void {
  const debounceMs = options.debounceMs ?? 250
  const resourceSet = resources === '*' ? null : new Set<string>(resources)
  let timer: ReturnType<typeof setTimeout> | null = null
  let latestEvent: DomainSyncEvent | null = null

  const wrapped: SyncListener = (evt) => {
    if (resourceSet && !resourceSet.has(evt.resource)) return
    if (options.contractId !== undefined && evt.action !== 'workflow_restarted') {
      const target = String(options.contractId)
      const hasContractId = evt.contractId !== null
      const hasEntityId = evt.entityId !== null
      if (hasContractId || hasEntityId) {
        const matchesContract = hasContractId && String(evt.contractId) === target
        const matchesEntity = hasEntityId && String(evt.entityId) === target
        if (!matchesContract && !matchesEntity) {
          return
        }
      }
    }

    latestEvent = evt
    if (debounceMs <= 0) {
      void handler(evt)
      return
    }
    if (timer) clearTimeout(timer)
    timer = setTimeout(() => {
      timer = null
      if (latestEvent) {
        const toDispatch = latestEvent
        latestEvent = null
        void handler(toDispatch)
      }
    }, debounceMs)
  }

  listeners.add(wrapped)

  const unsubscribe = () => {
    if (timer) {
      clearTimeout(timer)
      timer = null
    }
    listeners.delete(wrapped)
  }

  if (getCurrentInstance()) {
    onUnmounted(unsubscribe)
  }

  return unsubscribe
}

export function useRealtimeSync() {
  return {
    syncCounters,
    lastEvent,
    emitDomainSync,
    onDomainSync,
  }
}

export const __testing = {
  clearListeners: () => { listeners.clear() },
}
