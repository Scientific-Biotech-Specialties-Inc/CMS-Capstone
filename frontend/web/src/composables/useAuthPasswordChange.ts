const AUTH_API = (import.meta.env.VITE_AUTH_API_URL as string | undefined) ?? '/api'

async function importRsaPublicKey(pem: string): Promise<CryptoKey> {
  const b64 = pem.replace(/-----[^-]+-----|\s+/g, '')
  const binary = atob(b64)
  const der = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i++) {
    der[i] = binary.charCodeAt(i)
  }
  return globalThis.crypto.subtle.importKey(
    'spki',
    der.buffer,
    { name: 'RSA-OAEP', hash: 'SHA-1' },
    false,
    ['encrypt'],
  )
}

async function rsaOaepEncrypt(plain: string, key: CryptoKey): Promise<string> {
  const encoded = new TextEncoder().encode(plain)
  const cipher = await globalThis.crypto.subtle.encrypt({ name: 'RSA-OAEP' }, key, encoded)
  const bytes = new Uint8Array(cipher)
  let binary = ''
  for (let i = 0; i < bytes.length; i++) {
    binary += String.fromCharCode(bytes[i]!)
  }
  return btoa(binary)
}

export async function fetchAuthMinPasswordLength(): Promise<number> {
  try {
    const res = await fetch(`${AUTH_API}/password-policy`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    })
    if (!res.ok) return 12
    const body = await res.json()
    const len = body?.policy?.min_length
    return typeof len === 'number' && len >= 8 ? len : 12
  } catch {
    return 12
  }
}

export async function submitAuthPasswordChange(
  token: string | null,
  data: { current: string; next: string },
): Promise<{ ok: boolean; message: string }> {
  const keyRes = await fetch(`${AUTH_API}/encryption-key`, {
    headers: { Accept: 'application/json' },
    credentials: 'same-origin',
  })
  if (!keyRes.ok) {
    return { ok: false, message: 'Failed to initialize secure encryption key.' }
  }
  const { public_key, key_id } = await keyRes.json()
  const cryptoKey = await importRsaPublicKey(public_key)

  const [encCurrent, encNext] = await Promise.all([
    rsaOaepEncrypt(data.current, cryptoKey),
    rsaOaepEncrypt(data.next, cryptoKey),
  ])

  const res = await fetch(`${AUTH_API}/me/password`, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Key-Id': key_id,
      'X-Key-Padding': 'oaep',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      'X-Session-ID': globalThis.localStorage?.getItem('session_id') || '',
    },
    body: JSON.stringify({
      current_password: encCurrent,
      new_password: encNext,
      new_password_confirmation: encNext,
    }),
  })

  const result = await res.json().catch(() => ({}))
  if (res.ok) {
    return { ok: true, message: result.message || 'Your security credentials have been updated successfully.' }
  }

  const errMsg = result.errors
    ? Object.values(result.errors).flat().join(' ')
    : (result.message || 'Could not update your password.')
  return { ok: false, message: errMsg }
}
