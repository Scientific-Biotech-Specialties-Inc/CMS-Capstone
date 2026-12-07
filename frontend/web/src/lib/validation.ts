/**
 * Lightweight, pure validation rule factories for frontend forms (OWASP Step 6 / Item #15).
 */

export type ValidatorFn = (value: unknown) => string | null

export const required = (message = 'This field is required.'): ValidatorFn => {
  return (value: unknown) => {
    if (value === null || value === undefined) return message
    if (typeof value === 'string' && value.trim().length === 0) return message
    if (Array.isArray(value) && value.length === 0) return message
    return null
  }
}

export const email = (message = 'Please enter a valid email address.'): ValidatorFn => {
  const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
  return (value: unknown) => {
    if (!value || typeof value !== 'string') return null
    return emailRegex.test(value.trim()) ? null : message
  }
}

export const minLength = (min: number, message?: string): ValidatorFn => {
  const defaultMsg = `Must be at least ${min} characters.`
  return (value: unknown) => {
    if (!value || typeof value !== 'string') return null
    return value.trim().length >= min ? null : (message ?? defaultMsg)
  }
}

export const maxLength = (max: number, message?: string): ValidatorFn => {
  const defaultMsg = `Must not exceed ${max} characters.`
  return (value: unknown) => {
    if (!value || typeof value !== 'string') return null
    return value.length <= max ? null : (message ?? defaultMsg)
  }
}

export const pattern = (regex: RegExp, message: string): ValidatorFn => {
  return (value: unknown) => {
    if (!value || typeof value !== 'string') return null
    return regex.test(value) ? null : message
  }
}

export const phPhone = (message = 'Must be an 11-digit mobile number (e.g. 09171234567).'): ValidatorFn => {
  return pattern(/^09\d{9}$/, message)
}

export const tin = (message = 'Must be a valid TIN (e.g. 123-456-789 or 123-456-789-000).'): ValidatorFn => {
  return pattern(/^\d{3}-\d{3}-\d{3}(-\d{3,5})?$/, message)
}

const TIN_NAV_KEYS = new Set([
  'Backspace', 'Delete', 'Tab', 'Enter', 'Escape',
  'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End',
])

/** Formats raw input into digits-only 000-000-000-00000 TIN groups (up to 14 digits). */
export function formatTin(value: string): string {
  const digits = value.replace(/\D/g, '').slice(0, 14)
  if (digits.length <= 3) return digits
  if (digits.length <= 6) return `${digits.slice(0, 3)}-${digits.slice(3)}`
  if (digits.length <= 9) return `${digits.slice(0, 3)}-${digits.slice(3, 6)}-${digits.slice(6)}`
  return `${digits.slice(0, 3)}-${digits.slice(3, 6)}-${digits.slice(6, 9)}-${digits.slice(9)}`
}

/** Blocks non-numeric keystrokes on TIN inputs while keeping navigation and clipboard shortcuts. */
export function onTinKeydown(e: KeyboardEvent): void {
  if (e.ctrlKey || e.metaKey || e.altKey || TIN_NAV_KEYS.has(e.key) || /^\d$/.test(e.key)) return
  e.preventDefault()
}

/** Normalizes TIN input element value in place and returns the formatted string. */
export function handleTinInput(e: Event, assign: (formatted: string) => void): void {
  const el = e.target as HTMLInputElement
  const formatted = formatTin(el.value)
  el.value = formatted
  assign(formatted)
}
