import { describe, expect, it, vi } from 'vitest'
import { formatTin, handleTinInput, onTinKeydown } from '../validation'

describe('TIN formatting helpers', () => {
  it('strips non-digits and inserts hyphens automatically', () => {
    expect(formatTin('003')).toBe('003')
    expect(formatTin('0033')).toBe('003-3')
    expect(formatTin('003a333b333c333')).toBe('003-333-333-333')
    expect(formatTin('003-333-333-123456789')).toBe('003-333-333-12345')
  })

  it('prevents non-digit keystrokes while allowing digits and navigation', () => {
    const preventLetter = { key: 'a', ctrlKey: false, metaKey: false, altKey: false, preventDefault: vi.fn() } as unknown as KeyboardEvent
    onTinKeydown(preventLetter)
    expect(preventLetter.preventDefault).toHaveBeenCalledTimes(1)

    const allowDigit = { key: '5', ctrlKey: false, metaKey: false, altKey: false, preventDefault: vi.fn() } as unknown as KeyboardEvent
    onTinKeydown(allowDigit)
    expect(allowDigit.preventDefault).not.toHaveBeenCalled()

    const allowBackspace = { key: 'Backspace', ctrlKey: false, metaKey: false, altKey: false, preventDefault: vi.fn() } as unknown as KeyboardEvent
    onTinKeydown(allowBackspace)
    expect(allowBackspace.preventDefault).not.toHaveBeenCalled()
  })

  it('updates input element value and assigns formatted string on input event', () => {
    let model = ''
    const target = { value: '123456789000' } as HTMLInputElement
    handleTinInput({ target } as unknown as Event, (v) => { model = v })
    expect(target.value).toBe('123-456-789-000')
    expect(model).toBe('123-456-789-000')
  })
})
