// @vitest-environment node
import { describe, it, expect, beforeEach, vi } from 'vitest'
import { fetchAuthMinPasswordLength, submitAuthPasswordChange } from '../useAuthPasswordChange'

function toBase64(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer)
  let binary = ''
  for (let i = 0; i < bytes.length; i += 1) {
    binary += String.fromCharCode(bytes[i] ?? 0)
  }
  return btoa(binary)
}

function fromBase64(base64: string): ArrayBuffer {
  const binary = atob(base64)
  const bytes = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i += 1) {
    bytes[i] = binary.charCodeAt(i)
  }
  return bytes.buffer
}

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
    const pair = await globalThis.crypto.subtle.generateKey(
      {
        name: 'RSA-OAEP',
        modulusLength: 2048,
        publicExponent: new Uint8Array([1, 0, 1]),
        hash: 'SHA-1',
      },
      true,
      ['encrypt', 'decrypt'],
    )
    const spki = await globalThis.crypto.subtle.exportKey('spki', pair.publicKey)
    const pem = `-----BEGIN PUBLIC KEY-----\n${toBase64(spki)}\n-----END PUBLIC KEY-----`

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
    const decCurrent = await globalThis.crypto.subtle.decrypt(
      { name: 'RSA-OAEP' },
      pair.privateKey,
      fromBase64(body.current_password),
    )
    const decNext = await globalThis.crypto.subtle.decrypt(
      { name: 'RSA-OAEP' },
      pair.privateKey,
      fromBase64(body.new_password),
    )
    expect(new TextDecoder().decode(decCurrent)).toBe('OldPass123!')
    expect(new TextDecoder().decode(decNext)).toBe('NewSecurePass123!')
    expect(body.new_password_confirmation).toBe(body.new_password)
  })
})
