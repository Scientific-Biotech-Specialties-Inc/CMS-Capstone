import { onMounted, onUnmounted, ref } from 'vue'

export type AntiScreenshotReason = 'shortcut' | 'blur' | 'visibility' | 'print' | null

export interface UseAntiScreenshotOptions {
  onBlockedAttempt?: (reason: 'shortcut' | 'print' | 'contextmenu') => void
}

function formatWatermarkTimestamp(date = new Date()): string {
  return date.toLocaleString('en-PH', {
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function isBlockedCaptureShortcut(event: KeyboardEvent): boolean {
  const key = (event.key || '').toLowerCase()
  const code = event.code || ''

  // PrintScreen (Windows / Linux)
  if (key === 'printscreen' || code === 'PrintScreen') {
    return true
  }

  // Print (Ctrl+P / Cmd+P)
  if ((event.ctrlKey || event.metaKey) && key === 'p') {
    return true
  }

  // Browser Web Capture / Snipping shortcuts (Ctrl+Shift+S, Win+Shift+S, Cmd+Shift+S/3/4/5)
  if ((event.ctrlKey || event.metaKey) && event.shiftKey && ['s', '3', '4', '5'].includes(key)) {
    return true
  }

  return false
}

export function useAntiScreenshot(options: UseAntiScreenshotOptions = {}) {
  const isShieldActive = ref(false)
  const shieldReason = ref<AntiScreenshotReason>(null)
  const watermarkTimestamp = ref(formatWatermarkTimestamp())

  let lastNotifyAt = 0
  let timestampTimer: ReturnType<typeof setInterval> | null = null

  function notifyThrottled(reason: 'shortcut' | 'print' | 'contextmenu') {
    const now = Date.now()
    if (now - lastNotifyAt < 2500) return
    lastNotifyAt = now
    options.onBlockedAttempt?.(reason)
  }

  function clearClipboardBestEffort() {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      navigator.clipboard.writeText('').catch(() => { /* clipboard permission may be denied */ })
    }
  }

  function triggerShortcutShield(event: KeyboardEvent) {
    if (!isBlockedCaptureShortcut(event)) return
    event.preventDefault()
    event.stopPropagation()
    isShieldActive.value = true
    shieldReason.value = 'shortcut'
    clearClipboardBestEffort()
    notifyThrottled('shortcut')
  }

  function onWindowBlur() {
    if (shieldReason.value === 'shortcut') return
    isShieldActive.value = true
    shieldReason.value = 'blur'
  }

  function onWindowFocus() {
    if (shieldReason.value === 'blur' || shieldReason.value === 'visibility') {
      isShieldActive.value = false
      shieldReason.value = null
    }
  }

  function onVisibilityChange() {
    if (typeof document === 'undefined') return
    if (document.hidden) {
      if (shieldReason.value !== 'shortcut') {
        isShieldActive.value = true
        shieldReason.value = 'visibility'
      }
    } else if (shieldReason.value === 'visibility' || shieldReason.value === 'blur') {
      isShieldActive.value = false
      shieldReason.value = null
    }
  }

  function onBeforePrint() {
    isShieldActive.value = true
    shieldReason.value = 'print'
    notifyThrottled('print')
  }

  function onAfterPrint() {
    if (shieldReason.value === 'print') {
      isShieldActive.value = false
      shieldReason.value = null
    }
  }

  function dismissShield() {
    isShieldActive.value = false
    shieldReason.value = null
  }

  function handleContextMenu(event: Event) {
    event.preventDefault()
    notifyThrottled('contextmenu')
  }

  function handleDragStart(event: Event) {
    event.preventDefault()
  }

  onMounted(() => {
    if (typeof window !== 'undefined') {
      window.addEventListener('keydown', triggerShortcutShield, true)
      window.addEventListener('keyup', triggerShortcutShield, true)
      window.addEventListener('blur', onWindowBlur)
      window.addEventListener('focus', onWindowFocus)
      window.addEventListener('beforeprint', onBeforePrint)
      window.addEventListener('afterprint', onAfterPrint)
    }
    if (typeof document !== 'undefined') {
      document.addEventListener('visibilitychange', onVisibilityChange)
    }
    timestampTimer = setInterval(() => {
      watermarkTimestamp.value = formatWatermarkTimestamp()
    }, 30_000)
  })

  onUnmounted(() => {
    if (typeof window !== 'undefined') {
      window.removeEventListener('keydown', triggerShortcutShield, true)
      window.removeEventListener('keyup', triggerShortcutShield, true)
      window.removeEventListener('blur', onWindowBlur)
      window.removeEventListener('focus', onWindowFocus)
      window.removeEventListener('beforeprint', onBeforePrint)
      window.removeEventListener('afterprint', onAfterPrint)
    }
    if (typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', onVisibilityChange)
    }
    if (timestampTimer) {
      clearInterval(timestampTimer)
      timestampTimer = null
    }
  })

  return {
    isShieldActive,
    shieldReason,
    watermarkTimestamp,
    dismissShield,
    handleContextMenu,
    handleDragStart,
  }
}
