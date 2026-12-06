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
  const { PDFDocument, StandardFonts, degrees, rgb } = await import('pdf-lib')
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
      `Contract:${sanitizePdfText(certificate.contractCode)}`,
      `SignedAt:${signedAtIso}`,
      ...(draftSha256 ? [`DraftSHA256:${draftSha256}`] : []),
    ])

    // Append tamper-evident 1-page Certificate of Electronic Signature
    const certPage = pdf.addPage([595.28, 841.89]) // A4 portrait
    const fontBold = await pdf.embedFont(StandardFonts.HelveticaBold)
    const fontRegular = await pdf.embedFont(StandardFonts.Helvetica)
    const fontMono = await pdf.embedFont(StandardFonts.Courier)

    const navy = rgb(37 / 255, 37 / 255, 120 / 255) // #252578
    const accent = rgb(46 / 255, 133 / 255, 216 / 255) // #2E85D8
    const slateDark = rgb(30 / 255, 41 / 255, 59 / 255)
    const slateMuted = rgb(100 / 255, 116 / 255, 139 / 255)
    const borderLight = rgb(226 / 255, 232 / 255, 240 / 255)

    // Top brand header band
    certPage.drawRectangle({ x: 0, y: 760, width: 595.28, height: 81.89, color: navy })
    certPage.drawText('CERTIFICATE OF ELECTRONIC SIGNATURE', {
      x: 48,
      y: 804,
      size: 16,
      font: fontBold,
      color: rgb(1, 1, 1),
    })
    certPage.drawText('SBSI Contract Management System  |  Tamper-Evident Audit Record', {
      x: 48,
      y: 782,
      size: 9.5,
      font: fontRegular,
      color: rgb(219 / 255, 234 / 255, 254 / 255),
    })

    let cursorY = 720
    const drawField = (label: string, value: string, mono = false) => {
      certPage.drawText(label.toUpperCase(), {
        x: 48,
        y: cursorY,
        size: 8,
        font: fontBold,
        color: slateMuted,
      })
      cursorY -= 15
      certPage.drawText(sanitizePdfText(value || '-'), {
        x: 48,
        y: cursorY,
        size: mono ? 8.5 : 11,
        font: mono ? fontMono : fontRegular,
        color: slateDark,
      })
      cursorY -= 12
      certPage.drawLine({
        start: { x: 48, y: cursorY },
        end: { x: 547.28, y: cursorY },
        thickness: 0.75,
        color: borderLight,
      })
      cursorY -= 20
    }

    drawField('Contract Reference', certificate.contractTitle
      ? `${certificate.contractCode} - ${certificate.contractTitle}`
      : certificate.contractCode)
    drawField('Signer Full Legal Name', certificate.signerName)
    if (certificate.signerEmail || certificate.signerRole) {
      drawField(
        'Verified Account Identity',
        [certificate.signerEmail, certificate.signerRole].filter(Boolean).join('  |  '),
      )
    }
    drawField('Signing Method', 'In-App Electronic Signature (CMS Verified Session)')
    drawField('Signed Timestamp (UTC)', signedAtIso, true)
    drawField('Signature Placement', `Page ${placement.page} (x=${placement.x.toFixed(3)}, y=${placement.y.toFixed(3)})`, true)
    if (draftSha256) {
      drawField('Unsigned Approved Draft SHA-256', draftSha256, true)
    }

    // Legal Binding Disclosure Box
    const boxTop = cursorY + 4
    const boxHeight = 96
    certPage.drawRectangle({
      x: 48,
      y: boxTop - boxHeight,
      width: 499.28,
      height: boxHeight,
      color: rgb(248 / 255, 250 / 255, 252 / 255),
      borderColor: accent,
      borderWidth: 1,
    })
    certPage.drawText('LEGAL BINDING DISCLOSURE (RA 8792 - PHILIPPINE E-COMMERCE ACT)', {
      x: 62,
      y: boxTop - 20,
      size: 8.5,
      font: fontBold,
      color: navy,
    })
    certPage.drawText(
      'The signer explicitly consented to execute this contract electronically. Upon server sealing,',
      { x: 62, y: boxTop - 38, size: 9, font: fontRegular, color: slateDark },
    )
    certPage.drawText(
      'the final PDF is cryptographically hashed (SHA-256) and sealed (HMAC-SHA256) by the SBSI',
      { x: 62, y: boxTop - 52, size: 9, font: fontRegular, color: slateDark },
    )
    certPage.drawText(
      'Contract Management System. Any post-signing modification invalidates the integrity seal.',
      { x: 62, y: boxTop - 66, size: 9, font: fontRegular, color: slateDark },
    )
    certPage.drawText(
      'Post-signing changes require a formal Contract Amendment.',
      { x: 62, y: boxTop - 82, size: 8.5, font: fontBold, color: slateMuted },
    )

    // Footer
    certPage.drawText(
      'Verify this document inside SBSI CMS Document Viewer to confirm live SHA-256 & HMAC-SHA256 integrity.',
      { x: 48, y: 40, size: 8, font: fontRegular, color: slateMuted },
    )
  }

  const bytes = await pdf.save()
  return new File([new Uint8Array(bytes)], 'signed-contract.pdf', { type: 'application/pdf' })
}
