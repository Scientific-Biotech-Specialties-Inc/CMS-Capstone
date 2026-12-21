const RELOAD_GUARD_KEY = 'cms_chunk_reload_guard'
const RELOAD_COOLDOWN_MS = 15_000

const CHUNK_ERROR_PATTERNS = [
  'failed to fetch dynamically imported module',
  'importing a module script failed',
  'error loading dynamically imported module',
  'unable to preload css',
  'chunkloaderror',
]

export function isChunkLoadError(err: unknown): boolean {
  const message =
    err instanceof Error
      ? `${err.name} ${err.message}`
      : typeof err === 'string'
        ? err
        : String(err ?? '')
  const normalized = message.toLowerCase()
  return CHUNK_ERROR_PATTERNS.some(pattern => normalized.includes(pattern))
}

export function attemptChunkRecovery(
  targetUrl: string,
  navigate: (url: string) => void = url => window.location.assign(url),
  now: number = Date.now(),
): boolean {
  try {
    const raw = sessionStorage.getItem(RELOAD_GUARD_KEY)
    if (raw) {
      const parsed = JSON.parse(raw) as { url?: string; ts?: number }
      if (parsed.url === targetUrl && typeof parsed.ts === 'number' && now - parsed.ts < RELOAD_COOLDOWN_MS) {
        return false
      }
    }
    sessionStorage.setItem(RELOAD_GUARD_KEY, JSON.stringify({ url: targetUrl, ts: now }))
  } catch {
    // Ignore storage failures (private mode / quota) and avoid infinite loops if unsure
  }

  navigate(targetUrl)
  return true
}
