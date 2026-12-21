import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useNotifications, __testing } from '../useNotifications'
import { onDomainSync, __testing as syncTesting } from '../useRealtimeSync'
import { useToast } from '../useToast'

const refreshCachedInBackgroundMock = vi.fn()

vi.mock('../useAuth', () => ({
  useAuth: () => ({
    state: {
      token: 'test-jwt-token',
      user: { id: 7, role: 'Manager' },
    },
  }),
}))

vi.mock('../useApiCache', () => ({
  useApiCache: () => ({
    refreshCachedInBackground: refreshCachedInBackgroundMock,
  }),
}))

describe('useNotifications (real-time SSE)', () => {
  beforeEach(() => {
    __testing.resetNotificationState()
    refreshCachedInBackgroundMock.mockClear()
    const { toasts, remove } = useToast()
    while (toasts.length > 0) {
      remove(toasts[0]!.id)
    }
  })

  it('shares singleton notification state across consumers and pops a toast on real-time ingest', () => {
    const header = useNotifications()
    const page = useNotifications()
    const { toasts } = useToast()

    __testing.ingestRealtimeNotification({
      id: '101',
      contract_id: 55,
      notification_type: 'manager_approval_request',
      message: 'Contract CON-055 needs your approval.',
      notification_date: new Date().toISOString(),
      is_read: false,
      is_archived: false,
      is_favorite: false,
    })

    expect(header.notifications.value).toHaveLength(1)
    expect(page.notifications.value).toHaveLength(1)
    expect(header.unreadCount.value).toBe(1)
    expect(toasts).toHaveLength(1)
    expect(toasts[0]?.type).toBe('info')
    expect(toasts[0]?.description).toContain('CON-055')
    expect(refreshCachedInBackgroundMock).toHaveBeenCalledTimes(1)
  })

  it('shows warning toast for expiry reminders and deduplicates repeated IDs', () => {
    const { notifications } = useNotifications()
    const { toasts } = useToast()

    const payload = {
      id: '202',
      contract_id: 99,
      notification_type: 'expiry_30',
      message: 'Contract CON-099 expires in 30 days.',
      notification_date: new Date().toISOString(),
      is_read: false,
      is_archived: false,
      is_favorite: false,
    }

    __testing.ingestRealtimeNotification(payload)
    __testing.ingestRealtimeNotification(payload)

    expect(notifications.value).toHaveLength(1)
    expect(toasts).toHaveLength(1)
    expect(toasts[0]?.type).toBe('warning')
  })

  it('streams SSE events from fetch ReadableStream and updates notifications live', async () => {
    const encoder = new TextEncoder()
    let streamCalls = 0

    const fetchMock = vi.fn((input: RequestInfo | URL) => {
      const url = String(input)
      if (url.endsWith('/notifications/stream')) {
        streamCalls += 1
        const body = new ReadableStream({
          start(controller) {
            controller.enqueue(encoder.encode('event: connected\ndata: {"status":"ok"}\n\n'))
            if (streamCalls === 1) {
              controller.enqueue(
                encoder.encode(
                  'id: 2026-11-27T00:00:00Z\nevent: notification\ndata: {"id":"303","contract_id":12,"notification_type":"contract_status_updated","message":"Contract approved","notification_date":"2026-11-27T00:00:00Z"}\n\n'
                )
              )
            }
            controller.close()
          },
        })
        return Promise.resolve(
          new Response(body, {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          })
        )
      }
      return Promise.resolve(
        new Response(JSON.stringify({ data: [] }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' },
        })
      )
    })

    vi.stubGlobal('fetch', fetchMock)

    const { notifications, startNotificationStream, stopNotificationStream } = useNotifications()
    startNotificationStream()

    await vi.waitFor(() => {
      expect(notifications.value.some(n => n.id === '303')).toBe(true)
    })

    stopNotificationStream()
    vi.unstubAllGlobals()
  })

  it('triggers subsystem sync signals and cache refresh for SERMS and PRS notifications', () => {
    const { reimbursementSyncSeq, prsProductsSyncSeq } = useNotifications()

    __testing.ingestRealtimeNotification({
      id: '401',
      contract_id: 88,
      notification_type: 'serms_contract_draft',
      message: 'SERMS created draft CTR-088.',
      notification_date: new Date().toISOString(),
    })
    expect(refreshCachedInBackgroundMock).toHaveBeenCalledTimes(1)

    __testing.ingestRealtimeNotification({
      id: '402',
      contract_id: null,
      notification_type: 'serms_reimbursement_synced',
      message: 'SERMS synced 1 reimbursement record(s).',
      notification_date: new Date().toISOString(),
    })
    expect(reimbursementSyncSeq.value).toBe(1)

    __testing.ingestRealtimeNotification({
      id: '403',
      contract_id: null,
      notification_type: 'prs_products_synced',
      message: 'PRS synced 5 product(s).',
      notification_date: new Date().toISOString(),
    })
    expect(prsProductsSyncSeq.value).toBe(1)
  })

  it('dispatches domain_sync SSE frames to onDomainSync listeners and refreshes caches', async () => {
    const encoder = new TextEncoder()
    const vendorSyncHandler = vi.fn()
    onDomainSync(['vendors', 'contracts'], vendorSyncHandler, { debounceMs: 0 })

    let streamCalls = 0
    const fetchMock = vi.fn((input: RequestInfo | URL) => {
      const url = String(input)
      if (url.endsWith('/notifications/stream')) {
        streamCalls += 1
        const body = new ReadableStream({
          start(controller) {
            controller.enqueue(encoder.encode('event: connected\ndata: {"status":"ok"}\n\n'))
            if (streamCalls === 1) {
              controller.enqueue(
                encoder.encode(
                  'id: dom-1\nevent: domain_sync\ndata: {"resource":"contracts","action":"created","entity_id":77,"contract_id":77}\n\n'
                )
              )
            }
            controller.close()
          },
        })
        return Promise.resolve(
          new Response(body, {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          })
        )
      }
      return Promise.resolve(
        new Response(JSON.stringify({ data: [] }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' },
        })
      )
    })

    vi.stubGlobal('fetch', fetchMock)

    const { startNotificationStream, stopNotificationStream } = useNotifications()
    startNotificationStream()

    await vi.waitFor(() => {
      expect(vendorSyncHandler).toHaveBeenCalledTimes(1)
    })
    expect(vendorSyncHandler.mock.calls[0][0].contractId).toBe(77)
    expect(refreshCachedInBackgroundMock).toHaveBeenCalled()

    stopNotificationStream()
    syncTesting.clearListeners()
    vi.unstubAllGlobals()
  })
})
