export interface SignaturePlacement {
  page: number
  x: number
  y: number
  width?: number
}

export const SIGNATURE_MIN_WIDTH = 0.08
export const SIGNATURE_DEFAULT_WIDTH = 0.20
export const SIGNATURE_MAX_WIDTH = 0.35
export const SIGNATURE_PAGE_WIDTH = 0.25

export async function signDraftPdf(draft: ArrayBuffer, signatureImage: string, placement: SignaturePlacement): Promise<File> {
  const { PDFDocument, degrees } = await import('pdf-lib')

  let pdf: Awaited<ReturnType<typeof PDFDocument.load>>
  try {
    pdf = await PDFDocument.load(draft)
  } catch {
    throw new Error('This draft PDF is password-protected or uses an unsupported format for in-app signing. Return to the contract and use "Upload Signed PDF" instead.')
  }

  const pageIndex = placement.page - 1
  if (pageIndex < 0 || pageIndex >= pdf.getPageCount()) {
    throw new Error('The selected signature page is out of range for this PDF. Re-place your signature and try again.')
  }

  const page = pdf.getPage(pageIndex)
  const box = page.getCropBox()
  const rotation = (page.getRotation().angle % 360 + 360) % 360
  const sideways = rotation === 90 || rotation === 270
  const viewWidth = sideways ? box.height : box.width
  const viewHeight = sideways ? box.width : box.height

  let signature: Awaited<ReturnType<typeof pdf.embedPng>>
  try {
    signature = await pdf.embedPng(signatureImage)
  } catch {
    throw new Error('Your signature image could not be embedded. Please clear and draw or upload a valid PNG signature.')
  }

  const width = viewWidth * (placement.width ?? SIGNATURE_PAGE_WIDTH)
  const height = width * signature.height / signature.width
  if (height > viewHeight) throw new Error('This signature image is too tall for the selected page.')

  const left = Math.max(0, Math.min(placement.x * viewWidth, viewWidth - width))
  const bottom = Math.max(0, Math.min((1 - placement.y) * viewHeight - height, viewHeight - height))
  const origin = rotation === 90 ? { x: box.width - bottom, y: left }
    : rotation === 180 ? { x: box.width - left, y: box.height - bottom }
      : rotation === 270 ? { x: bottom, y: box.height - left }
        : { x: left, y: bottom }

  try {
    page.drawImage(signature, { x: box.x + origin.x, y: box.y + origin.y, width, height, rotate: degrees(rotation) })
    const bytes = await pdf.save()
    return new File([new Uint8Array(bytes)], 'signed-contract.pdf', { type: 'application/pdf' })
  } catch {
    throw new Error('Could not generate the signed PDF file. Please try again or use "Upload Signed PDF".')
  }
}
