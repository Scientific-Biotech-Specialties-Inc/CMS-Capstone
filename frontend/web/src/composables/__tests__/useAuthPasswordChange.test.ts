// @vitest-environment node
import { webcrypto } from 'node:crypto'
import { describe, it, expect, beforeEach, vi } from 'vitest'
import { fetchAuthMinPasswordLength, submitAuthPasswordChange } from '../useAuthPasswordChange'

describe('useAuthPasswordChange', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.stubGlobal('localStorage', { getItem: () => 'sess-1' })
  })

  it('fetches dynamic min_length from /password-policy with 12 fallback', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ policy: { min_length: 14 } }),
    }))
    expect(await fetchAuthMinPasswordLength()).toBe(14)

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('network')))
    expect(await fetchAuthMinPasswordLength()).toBe(12)
  })

  it('RSA-OAEP encrypts password fields and sends X-Key-Id and X-Key-Padding headers', async () => {
    const pair = await webcrypto.subtle.generateKey(
      {
        name: 'RSA-OAEP',
        modulusLength: 2048,
        publicExponent: new Uint8Array([1, 0, 1]),
        hash: 'SHA-1',
      },
      true,
      ['encrypt', 'decrypt'],
    )
    const spki = await webcrypto.subtle.exportKey('spki', pair.publicKey)
    const pem = `-----BEGIN PUBLIC KEY-----\n${Buffer.from(spki).toString('base64')}\n-----END PUBLIC KEY-----`

    const fetchMock = vi.fn()
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({ public_key: pem, key_id: 'key-123' }),
      })
      .mockResolvedValueOnce({
        ok: true,
        json: async () => ({ message: 'Password has been successfully updated.' }),
      })
    vi.stubGlobal('fetch', fetchMock)

    const result = await submitAuthPasswordChange('bearer-tok', {
      current: 'OldPass123!',
      next: 'NewSecurePass123!',
    })

    expect(result.ok).toBe(true)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    const [, init] = fetchMock.mock.calls[1]!
    const headers = init.headers as Record<string, string>
    expect(headers['X-Key-Id']).toBe('key-123')
    expect(headers['X-Key-Padding']).toBe('oaep')

    const body = JSON.parse(init.body as string)
    const decCurrent = await webcrypto.subtle.decrypt(
      { name: 'RSA-OAEP' },
      pair.privateKey,
      Buffer.from(body.current_password, 'base64'),
    )
    const decNext = await webcrypto.subtle.decrypt(
      { name: 'RSA-OAEP' },
      pair.privateKey,
      Buffer.from(body.new_password, 'base64'),
    )
    expect(new TextDecoder().decode(decCurrent)).toBe('OldPass123!')
    expect(new TextDecoder().decode(decNext)).toBe('NewSecurePass123!')
    expect(body.new_password_confirmation).toBe(body.new_password)
  })
})
