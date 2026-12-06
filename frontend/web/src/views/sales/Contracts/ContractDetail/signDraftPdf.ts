export interface SignaturePlacement {
  page: number
  x: number
  y: number
  width?: number
}

export interface SignatureCertificateMeta {
  contractCode: string
  contractTitle?: string
  signerName: string
  signerEmail?: string
  signerRole?: string
  signedAtIso?: string
  consentText?: string
}

export const SIGNATURE_MIN_WIDTH = 0.08
export const SIGNATURE_DEFAULT_WIDTH = 0.20
export const SIGNATURE_MAX_WIDTH = 0.35
export const SIGNATURE_PAGE_WIDTH = 0.25

async function sha256Hex(buffer: ArrayBuffer): Promise<string> {
  if (typeof crypto !== 'undefined' && crypto.subtle) {
    const digest = await crypto.subtle.digest('SHA-256', buffer)
    return Array.from(new Uint8Array(digest))
      .map(b => b.toString(16).padStart(2, '0'))
      .join('')
  }
  return ''
}

function sanitizePdfText(value: string): string {
  // Standard PDF WinAnsi fonts reject non-Latin-1 code points; replace safely so save() never throws.
  return value.replace(/[^\x20-\x7E]/g, ' ').replace(/\s+/g, ' ').trim()
}

export async function signDraftPdf(
  draft: ArrayBuffer,
  signatureImage: string,
  placement: SignaturePlacement,
  certificate?: SignatureCertificateMeta,
): Promise<File> {
  const { PDFDocument, degrees } = await import('pdf-lib')
  const pdf = await PDFDocument.load(draft)
  const page = pdf.getPage(placement.page - 1)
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

  page.drawImage(signature, { x: box.x + origin.x, y: box.y + origin.y, width, height, rotate: degrees(rotation) })

  const signedAtIso = certificate?.signedAtIso ?? new Date().toISOString()
  const draftSha256 = await sha256Hex(draft)

  // Embed provenance & digital-signature metadata into the PDF dictionary
  pdf.setProducer('SBSI Contract Management System')
  pdf.setCreator('SBSI CMS Electronic Signing Workspace')
  pdf.setModificationDate(new Date(signedAtIso))
  if (certificate) {
    pdf.setTitle(sanitizePdfText(`${certificate.contractCode} - Signed Contract`))
    pdf.setSubject('Legally Binding Electronically Signed Contract (RA 8792)')
    pdf.setAuthor(sanitizePdfText(certificate.signerName))
    pdf.setKeywords([
      'SBSI-CMS',
      'Legally-Binding',
      'RA-8792',
      'Method:In-App-Electronic-Signature',
      `Contract:${sanitizePdfText(certificate.contractCode)}`,
      `Signer:${sanitizePdfText(certificate.signerName)}`,
      ...(certificate.signerEmail ? [`SignerEmail:${sanitizePdfText(certificate.signerEmail)}`] : []),
      ...(certificate.signerRole ? [`SignerRole:${sanitizePdfText(certificate.signerRole)}`] : []),
      `SignedAt:${signedAtIso}`,
      `SignaturePlacement:Page${placement.page}(${placement.x.toFixed(3)},${placement.y.toFixed(3)})`,
      ...(draftSha256 ? [`DraftSHA256:${draftSha256}`] : []),
    ])
  }

  const bytes = await pdf.save()
  return new File([new Uint8Array(bytes)], 'signed-contract.pdf', { type: 'application/pdf' })
}
