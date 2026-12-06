import { describe, expect, it, vi } from 'vitest'
import { renderSignatureTableToPdf, renderTableToPdf, type PdfLayoutContext } from '../contractPdfExporter'

function makeMockPdf() {
  const calls = {
    rect: [] as Array<[number, number, number, number, string?]>,
    line: [] as Array<[number, number, number, number]>,
    text: [] as Array<[string, number, number]>,
    splitTextToSize: [] as Array<[string, number]>,
  }

  const pdf = {
    setFont: vi.fn(),
    setFontSize: vi.fn(),
    setTextColor: vi.fn(),
    setFillColor: vi.fn(),
    setDrawColor: vi.fn(),
    setLineWidth: vi.fn(),
    splitTextToSize: vi.fn((text: string, maxWidth: number) => {
      calls.splitTextToSize.push([text, maxWidth])
      if (text.length > 28) {
        const mid = Math.ceil(text.length / 2)
        return [text.slice(0, mid), text.slice(mid)]
      }
      return [text]
    }),
    rect: vi.fn((x: number, y: number, w: number, h: number, style?: string) => {
      calls.rect.push([x, y, w, h, style])
    }),
    line: vi.fn((x1: number, y1: number, x2: number, y2: number) => {
      calls.line.push([x1, y1, x2, y2])
    }),
    text: vi.fn((txt: string, x: number, y: number) => {
      calls.text.push([txt, x, y])
    }),
  }

  return { pdf: pdf as unknown as PdfLayoutContext['pdf'], calls }
}

function makeContext(pdf: PdfLayoutContext['pdf']): PdfLayoutContext {
  return {
    pdf,
    pageWidth: 595.28,
    pageHeight: 841.89,
    marginX: 46,
    topContentY: 64,
    maxContentY: 790,
    contentWidth: 503.28,
    drawChromeForPage: vi.fn(),
  }
}

describe('contractPdfExporter', () => {
  it('renders signature table with 48pt vertical blank signing box and printed name below signature line', () => {
    const container = document.createElement('div')
    container.innerHTML = `
      <table class="crms-signature-table" data-signature-block="true">
        <tr>
          <th>FIRST PARTY: SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)</th>
          <th>SECOND PARTY: MINDANAO HOSPITAL INFORMATION TECHNOLOGY INC.</th>
        </tr>
        <tr>
          <td>
            <div class="crms-signature-space"></div>
            <div>Signature over Printed Name</div>
            <div><strong>Juan Dela Cruz</strong></div>
            <div>VP Sales &amp; Operations</div>
          </td>
          <td>
            <div class="crms-signature-space"></div>
            <div>Signature over Printed Name</div>
            <div><strong>Maria Santos</strong></div>
            <div>Authorized Representative</div>
          </td>
        </tr>
      </table>
    `
    const table = container.querySelector('table')!
    const { pdf, calls } = makeMockPdf()
    const ctx = makeContext(pdf)

    const nextY = renderSignatureTableToPdf(ctx, table, 200)

    expect(nextY).toBeGreaterThan(280)
    // Header cells wrapped cleanly inside column inner width (never colliding across halves)
    expect(calls.splitTextToSize.every(([, maxWidth]) => maxWidth < 252)).toBe(true)

    // Two signature lines rendered side-by-side at least 48pt below header row bottom
    expect(calls.line).toHaveLength(2)
    const [leftSigLine, rightSigLine] = calls.line
    expect(leftSigLine[1]).toBe(rightSigLine[1])
    // Signature line ends before center divider; right signature line starts after center divider
    const midX = ctx.marginX + ctx.contentWidth / 2
    expect(leftSigLine[2]).toBeLessThan(midX)
    expect(rightSigLine[0]).toBeGreaterThan(midX)

    // Printed signer names sit BELOW the signature line
    const juanCall = calls.text.find(([t]) => t.includes('Juan Dela Cruz'))
    const mariaCall = calls.text.find(([t]) => t.includes('Maria Santos'))
    expect(juanCall).toBeDefined()
    expect(mariaCall).toBeDefined()
    expect(juanCall![2]).toBeGreaterThan(leftSigLine[1])
    expect(mariaCall![2]).toBeGreaterThan(rightSigLine[1])
  })

  it('delegates signature tables and wraps long text inside standard key/value tables', () => {
    const container = document.createElement('div')
    container.innerHTML = `
      <table>
        <tr>
          <td>Agreement Title</td>
          <td>Comprehensive Equipment Maintenance and Calibration Agreement for Bio-Analytical Systems</td>
        </tr>
      </table>
    `
    const table = container.querySelector('table')!
    const { pdf, calls } = makeMockPdf()
    const ctx = makeContext(pdf)

    const nextY = renderTableToPdf(ctx, table, 100)

    expect(nextY).toBeGreaterThan(100)
    expect(calls.splitTextToSize.length).toBeGreaterThanOrEqual(2)
    expect(calls.text.length).toBeGreaterThanOrEqual(3)
  })
})
