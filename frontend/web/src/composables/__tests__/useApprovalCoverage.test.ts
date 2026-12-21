import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useApprovalCoverage } from '../useApprovalCoverage'

describe('useApprovalCoverage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    localStorage.clear()
  })

  it('fetches stuck tasks and saves a fallback rule', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          data: [{
            task_id: 5,
            instance_id: 2,
            contract_id: 'CNT-001',
            contract_db_id: 1,
            bp_name: 'Acme Corp',
            auth_role_id: 4,
            role_name: 'Manager',
            status: 'on_hold',
            stuck_reason: 'empty_role',
            waiting_hours: 12,
            is_stale: false,
            assigned_override_user_id: null,
            override_reason: null,
            escalated_at: null,
            escalation_reason: null,
            created_at: null,
          }],
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          data: { id: 1, auth_role_id: 4, fallback_role_id: 9, fallback_role_name: 'CEO', is_active: true },
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({
          data: [{ id: 1, auth_role_id: 4, fallback_role_id: 9, fallback_role_name: 'CEO', is_active: true }],
        }),
      })

    vi.stubGlobal('fetch', fetchMock)

    const { stuckTasks, fallbacks, fetchStuckTasks, saveFallback } = useApprovalCoverage()
    await fetchStuckTasks()
    expect(stuckTasks.value).toHaveLength(1)
    expect(stuckTasks.value[0]?.stuck_reason).toBe('empty_role')

    await saveFallback(4, {
      role_name_snapshot: 'Manager',
      fallback_role_id: 9,
      fallback_role_name: 'CEO',
      reason: 'Manager vacant this quarter',
    })
    expect(fallbacks.value).toHaveLength(1)
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/contract/workflows/coverage/fallbacks/4',
      expect.objectContaining({
        method: 'PUT',
        body: expect.stringContaining('"reason":"Manager vacant this quarter"'),
      }),
    )
  })

  it('requires remark when deleting a fallback rule', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({ message: 'Removed' }) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ data: [] }) })
    vi.stubGlobal('fetch', fetchMock)

    const { deleteFallback } = useApprovalCoverage()
    await deleteFallback(4, 'Primary manager returned from leave')

    expect(fetchMock).toHaveBeenNthCalledWith(
      1,
      '/api/contract/workflows/coverage/fallbacks/4',
      expect.objectContaining({
        method: 'DELETE',
        body: JSON.stringify({ reason: 'Primary manager returned from leave' }),
      }),
    )
  })

  it('surfaces backend validation error when reassign fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      json: async () => ({ message: 'Separation of Duties prevents assigning the contract creator.' }),
    }))

    const { reassignTask } = useApprovalCoverage()
    await expect(reassignTask('CNT-001', 5, 10, 'Backup review')).rejects.toThrow(
      'Separation of Duties prevents assigning the contract creator.',
    )
  })
})
