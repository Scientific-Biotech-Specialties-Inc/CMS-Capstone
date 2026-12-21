import type { jsPDF } from 'jspdf'

export interface PdfLayoutContext {
  pdf: jsPDF
  pageWidth: number
  pageHeight: number
  marginX: number
  topContentY: number
  maxContentY: number
  contentWidth: number
  drawChromeForPage: (pageNum: number) => void
}

function splitCellLines(cell: Element): string[] {
  const clone = cell.cloneNode(true) as HTMLElement
  clone.querySelectorAll('br').forEach(br => br.replaceWith('\n'))
  clone.querySelectorAll('div, p, li').forEach((block) => {
    block.prepend(document.createTextNode('\n'))
  })

  return (clone.textContent || '')
    .split(/\r?\n/)
    .map(s => s.replace(/\s+/g, ' ').trim())
    .filter(s => s !== '' && !/^_+$/.test(s))
}

function isSignatureTable(el: Element): boolean {
  if (el.classList.contains('crms-signature-table') || el.getAttribute('data-signature-block') === 'true') {
    return true
  }
  const text = (el.textContent || '').toUpperCase()
  return (text.includes('FIRST PARTY') && text.includes('SECOND PARTY'))
    || (text.includes('SIGNATURE') && el.querySelectorAll('tr').length <= 3)
}

export function renderSignatureTableToPdf(
  ctx: PdfLayoutContext,
  el: Element,
  currentY: number,
): number {
  const { pdf, marginX, contentWidth, maxContentY } = ctx
  const rows = Array.from(el.querySelectorAll('tr'))
  const headerCells = rows[0] ? Array.from(rows[0].querySelectorAll('th, td')) : []
  const bodyCells = rows[1] ? Array.from(rows[1].querySelectorAll('td, th')) : headerCells

  const colW = contentWidth / 2
  const padX = 8
  const innerW = colW - padX * 2

  const headerTextLeft = headerCells[0] ? splitCellLines(headerCells[0]) : ['FIRST PARTY: SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)']
  const headerTextRight = headerCells[1] ? splitCellLines(headerCells[1]) : ['SECOND PARTY']

  pdf.setFont('helvetica', 'bold')
  pdf.setFontSize(8.5)
  const wrappedHLeft = headerTextLeft.flatMap(l => pdf.splitTextToSize(l, innerW) as string[])
  const wrappedHRight = headerTextRight.flatMap(l => pdf.splitTextToSize(l, innerW) as string[])
  const headerH = Math.max(wrappedHLeft.length, wrappedHRight.length) * 11 + 12

  const bodyLinesLeft = bodyCells[0] ? splitCellLines(bodyCells[0]) : ['Signature over Printed Name', 'Authorized Representative', 'Date: ___________________']
  const bodyLinesRight = bodyCells[1] ? splitCellLines(bodyCells[1]) : ['Signature over Printed Name', 'Authorized Representative', 'Date: ___________________']

  const signaturePadTop = 48
  const textLineHeight = 11.5
  const leftWrappedCount = bodyLinesLeft.reduce((sum, l) => sum + (pdf.splitTextToSize(l, innerW) as string[]).length, 0)
  const rightWrappedCount = bodyLinesRight.reduce((sum, l) => sum + (pdf.splitTextToSize(l, innerW) as string[]).length, 0)
  const bodyH = signaturePadTop + Math.max(leftWrappedCount, rightWrappedCount) * textLineHeight + 16

  if (currentY + headerH + bodyH > maxContentY) {
    return maxContentY + 1 // signal page split if near bottom; caller keeps remaining space clean
  }

  // Header row background + borders
  pdf.setFillColor(248, 250, 252)
  pdf.setDrawColor(203, 213, 225)
  pdf.rect(marginX, currentY, colW, headerH, 'FD')
  pdf.rect(marginX + colW, currentY, colW, headerH, 'FD')

  pdf.setFont('helvetica', 'bold')
  pdf.setFontSize(8.2)
  pdf.setTextColor(30, 41, 59)
  let hy = currentY + 13
  for (const line of wrappedHLeft) {
    pdf.text(line, marginX + padX, hy)
    hy += 11
  }
  hy = currentY + 13
  for (const line of wrappedHRight) {
    pdf.text(line, marginX + colW + padX, hy)
    hy += 11
  }

  currentY += headerH

  // Signature cells with blank 48pt vertical signing area + signature line + name below
  pdf.setDrawColor(203, 213, 225)
  pdf.rect(marginX, currentY, colW, bodyH)
  pdf.rect(marginX + colW, currentY, colW, bodyH)

  const sigLineY = currentY + signaturePadTop
  pdf.setDrawColor(100, 116, 139)
  pdf.setLineWidth(0.75)
  pdf.line(marginX + padX, sigLineY, marginX + colW - padX, sigLineY)
  pdf.line(marginX + colW + padX, sigLineY, marginX + contentWidth - padX, sigLineY)

  const renderMetaLines = (lines: string[], startX: number) => {
    let ly = sigLineY + 12
    lines.forEach((rawLine, idx) => {
      const isCaption = rawLine.toLowerCase().includes('signature over printed name')
      const isName = idx === 1 || (!rawLine.includes(':') && !isCaption && idx <= 2)
      pdf.setFont('helvetica', isName ? 'bold' : isCaption ? 'italic' : 'normal')
      pdf.setFontSize(isCaption ? 7.5 : 8.5)
      pdf.setTextColor(isCaption ? 100 : 30, isCaption ? 116 : 41, isCaption ? 139 : 59)
      const wrapped = pdf.splitTextToSize(rawLine, innerW) as string[]
      for (const w of wrapped) {
        pdf.text(w, startX, ly)
        ly += textLineHeight
      }
    })
  }

  renderMetaLines(bodyLinesLeft, marginX + padX)
  renderMetaLines(bodyLinesRight, marginX + colW + padX)

  return currentY + bodyH + 10
}

export function renderTableToPdf(
  ctx: PdfLayoutContext,
  el: Element,
  currentY: number,
): number {
  if (isSignatureTable(el)) {
    return renderSignatureTableToPdf(ctx, el, currentY)
  }

  const { pdf, marginX, contentWidth, maxContentY } = ctx
  const rows = Array.from(el.querySelectorAll('tr'))
  const padX = 6
  const lineHeight = 11

  for (const row of rows) {
    const cells = Array.from(row.querySelectorAll('td, th'))
    if (cells.length === 0) continue

    const colWidths = cells.length === 2
      ? [contentWidth * 0.38, contentWidth * 0.62]
      : Array.from({ length: cells.length }, () => contentWidth / cells.length)

    const wrappedPerCell = cells.map((cell, idx) => {
      pdf.setFont('helvetica', idx === 0 || cell.tagName.toLowerCase() === 'th' ? 'bold' : 'normal')
      pdf.setFontSize(8.5)
      const txt = (cell.textContent || '').replace(/\s+/g, ' ').trim()
      return pdf.splitTextToSize(txt, colWidths[idx] - padX * 2) as string[]
    })

    const maxLines = Math.max(1, ...wrappedPerCell.map(lines => lines.length))
    const rowHeight = maxLines * lineHeight + 9

    if (currentY + rowHeight > maxContentY) break

    let cursorX = marginX
    cells.forEach((cell, idx) => {
      const colW = colWidths[idx]
      const isHeaderOrLabel = (cells.length === 2 && idx === 0) || cell.tagName.toLowerCase() === 'th'
      if (isHeaderOrLabel) {
        pdf.setFillColor(248, 250, 252)
        pdf.setDrawColor(203, 213, 225)
        pdf.rect(cursorX, currentY, colW, rowHeight, 'FD')
        pdf.setFont('helvetica', 'bold')
      } else {
        pdf.setDrawColor(203, 213, 225)
        pdf.rect(cursorX, currentY, colW, rowHeight)
        pdf.setFont('helvetica', 'normal')
      }

      pdf.setFontSize(8.5)
      pdf.setTextColor(30, 41, 59)
      let cellY = currentY + 12
      for (const line of wrappedPerCell[idx]) {
        pdf.text(line, cursorX + padX, cellY)
        cellY += lineHeight
      }
      cursorX += colW
    })

    currentY += rowHeight
  }

  return currentY + 8
}

export function renderPageElementsToPdf(ctx: PdfLayoutContext, elements: Element[]): void {
  const { pdf, pageWidth, marginX, topContentY, maxContentY, contentWidth } = ctx
  let currentY = topContentY

  for (const el of elements) {
    if (currentY > maxContentY) break
    const tag = el.tagName.toLowerCase()

    if (tag === 'h1') {
      const text = el.textContent?.trim() || ''
      const lines = pdf.splitTextToSize(text, contentWidth) as string[]
      pdf.setFont('helvetica', 'bold')
      pdf.setFontSize(13)
      pdf.setTextColor(17, 24, 39)
      for (const line of lines) {
        if (currentY > maxContentY) break
        pdf.text(line, pageWidth / 2, currentY, { align: 'center' })
        currentY += 16
      }
      currentY += 4
    } else if (tag === 'h2') {
      const text = el.textContent?.trim() || ''
      currentY += 4
      if (currentY > maxContentY) break
      const lines = pdf.splitTextToSize(text, contentWidth) as string[]
      pdf.setFont('helvetica', 'bold')
      pdf.setFontSize(10)
      pdf.setTextColor(30, 41, 59)
      for (const line of lines) {
        if (currentY > maxContentY) break
        pdf.text(line, marginX, currentY)
        currentY += 12
      }
      pdf.setDrawColor(226, 232, 240)
      pdf.line(marginX, currentY - 8, marginX + 180, currentY - 8)
      currentY += 4
    } else if (tag === 'h3') {
      const text = el.textContent?.trim() || ''
      const lines = pdf.splitTextToSize(text, contentWidth) as string[]
      pdf.setFont('helvetica', 'bold')
      pdf.setFontSize(9.5)
      pdf.setTextColor(30, 41, 59)
      for (const line of lines) {
        if (currentY > maxContentY) break
        pdf.text(line, marginX, currentY)
        currentY += 12
      }
      currentY += 2
    } else if (tag === 'hr') {
      pdf.setDrawColor(226, 232, 240)
      pdf.line(marginX, currentY, pageWidth - marginX, currentY)
      currentY += 10
    } else if (tag === 'table') {
      currentY = renderTableToPdf(ctx, el, currentY)
    } else if (tag === 'ol' || tag === 'ul') {
      const items = Array.from(el.querySelectorAll('li'))
      let itemIndex = 1
      for (const li of items) {
        if (currentY > maxContentY) break
        const bullet = tag === 'ol' ? `${itemIndex}. ` : '• '
        const text = li.textContent?.trim() || ''
        const lines = pdf.splitTextToSize(bullet + text, contentWidth - 12) as string[]
        pdf.setFont('helvetica', 'normal')
        pdf.setFontSize(9)
        pdf.setTextColor(30, 41, 59)
        for (const line of lines) {
          if (currentY > maxContentY) break
          pdf.text(line, marginX + 8, currentY)
          currentY += 11.5
        }
        itemIndex++
        currentY += 2
      }
      currentY += 4
    } else {
      const text = el.textContent?.trim() || ''
      if (text) {
        const isCentered = (el as HTMLElement).style?.textAlign === 'center'
        const lines = pdf.splitTextToSize(text, contentWidth) as string[]
        pdf.setFont('helvetica', 'normal')
        pdf.setFontSize(9)
        pdf.setTextColor(30, 41, 59)
        for (const line of lines) {
          if (currentY > maxContentY) break
          if (isCentered) {
            pdf.text(line, pageWidth / 2, currentY, { align: 'center' })
          } else {
            pdf.text(line, marginX, currentY)
          }
          currentY += 12
        }
        currentY += 4
      }
    }
  }
}
