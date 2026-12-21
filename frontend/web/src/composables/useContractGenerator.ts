import { ref } from 'vue'
import { useAuth } from './useAuth'

const BASE_URL = (import.meta.env.VITE_AI_API_URL as string) || '/api/ai'

export interface GenerateContractParams {
  businessPartner: string
  category: string
  itemCode: string
  description: string
  serialNo: string
  sbuNumber: string
  region: string
  startDate: string
  endDate: string
  sbsiBranch?: string
  prsActivityId?: number | ''
  contractValue?: string | number | null
  noMonetaryValue?: boolean
  contractAmount?: string
  paymentTerms?: string
  placeOfExecution?: string
  firstPartySignatoryName?: string
  firstPartySignatoryTitle?: string
  secondPartySignatoryName?: string
  secondPartySignatoryTitle?: string
}

export interface GeneratedContractData {
  title: string
  summary: string
  html_content: string
  contract_value?: number | null
  no_monetary_value?: boolean
  source?: 'gemini' | 'template_engine' | 'client_fallback'
}

function parsePositiveAmount(val: string | number | null | undefined): number | null {
  if (val === null || val === undefined || val === '') return null
  const num = typeof val === 'number' ? val : Number(String(val).replace(/[,\s₱]|PHP/gi, ''))
  return Number.isFinite(num) && num > 0 ? Math.round(num * 100) / 100 : null
}

function formatPhp(num: number): string {
  return `PHP ${num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

export function useContractGenerator() {
  const isGenerating = ref(false)
  const error = ref<string | null>(null)
  const result = ref<GeneratedContractData | null>(null)

  async function generate(params: GenerateContractParams): Promise<GeneratedContractData> {
    isGenerating.value = true
    error.value = null

    const place = params.placeOfExecution?.trim() || params.sbsiBranch?.trim() || `${params.region || 'Metro Manila'}, Philippines`

    const isNonMonetary = Boolean(params.noMonetaryValue)
    const parsedValue = isNonMonetary ? null : parsePositiveAmount(params.contractValue ?? params.contractAmount)
    if (!isNonMonetary && parsedValue === null) {
      error.value = 'A positive numeric Contract Value (PHP) is required before generating a contract, or check "No fixed monetary value".'
      isGenerating.value = false
      throw new Error(error.value)
    }

    const nonMonetaryLabel = 'No fixed monetary value (MOU / Rate Card basis — no monetary consideration specified)'

    const payload = {
      business_partner: params.businessPartner,
      category: params.category,
      item_code: params.itemCode,
      description: params.description,
      serial_number: params.serialNo,
      sbu_number: params.sbuNumber,
      region: params.region,
      start_date: params.startDate,
      end_date: params.endDate,
      prs_activity_id: params.prsActivityId ? Number(params.prsActivityId) : null,
      no_monetary_value: isNonMonetary,
      contract_value: isNonMonetary ? null : parsedValue,
      contract_amount: isNonMonetary ? nonMonetaryLabel : formatPhp(parsedValue!),
      payment_terms: params.paymentTerms?.trim() || null,
      place_of_execution: place,
      first_party_signatory_name: params.firstPartySignatoryName?.trim() || null,
      first_party_signatory_title: params.firstPartySignatoryTitle?.trim() || null,
      second_party_signatory_name: params.secondPartySignatoryName?.trim() || null,
      second_party_signatory_title: params.secondPartySignatoryTitle?.trim() || null,
    }

    try {
      const { state } = useAuth()
      const res = await fetch(`${BASE_URL}/contracts/generate`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          Authorization: `Bearer ${state.token}`,
        },
        body: JSON.stringify(payload),
      })

      const json = await res.json().catch(() => ({}))

      if (res.ok && json.data) {
        result.value = {
          title: json.data.title || `${params.category} - ${params.businessPartner}`,
          summary: json.data.summary || '',
          html_content: json.data.html_content || '',
          contract_value: isNonMonetary ? null : parsedValue,
          no_monetary_value: isNonMonetary,
          source: json.source || 'gemini',
        }
        isGenerating.value = false
        return result.value
      }

      if (res.status === 422 && json?.message) {
        error.value = json.message
        isGenerating.value = false
        throw new Error(json.message)
      }

      console.warn('Backend contract generation returned error, using client fallback:', json.message)
    } catch (err) {
      if (error.value) throw err
      console.warn('Network issue reaching AI service, using client fallback generator:', err)
    }

    const fallback = generateClientFallback(params, place, parsedValue, isNonMonetary)
    result.value = fallback
    isGenerating.value = false
    return fallback
  }

  function resolveLabels(category: string) {
    const norm = (category || '').toLowerCase()
    if (norm.includes('supply')) {
      return { title: 'COMMERCIAL SUPPLY CONTRACT', name: 'Supply Contract', p1: 'PURCHASER', p2: 'SUPPLIER' }
    }
    if (norm.includes('lease')) {
      return { title: 'EQUIPMENT LEASE AGREEMENT', name: 'Equipment Lease', p1: 'LESSEE', p2: 'LESSOR' }
    }
    if (norm.includes('maintenance')) {
      return { title: 'EQUIPMENT MAINTENANCE & SERVICING AGREEMENT', name: 'Equipment Maintenance', p1: 'CLIENT', p2: 'MAINTENANCE PROVIDER' }
    }
    if (norm.includes('partnership')) {
      return { title: 'STRATEGIC PARTNERSHIP & COLLABORATION AGREEMENT', name: 'Partnership Agreement', p1: 'FIRST PARTNER', p2: 'SECOND PARTNER' }
    }
    const clean = (category || '').trim() || 'Service Agreement'
    const t = clean.toLowerCase() === 'service agreement'
      ? 'COMMERCIAL SERVICES AGREEMENT'
      : `${clean.toUpperCase()}${/\b(agreement|contract)$/i.test(clean) ? '' : ' AGREEMENT'}`
    return { title: t, name: clean, p1: 'CLIENT', p2: 'CONTRACTOR' }
  }

  function generateClientFallback(params: GenerateContractParams, place: string, numericValue: number | null, isNonMonetary = false): GeneratedContractData {
    const bp = resolveLabels(params.category)
    const payTerms = params.paymentTerms?.trim() || (isNonMonetary
      ? 'Not applicable — governed by future purchase orders or rate-card schedules'
      : 'Net 30 days from verified invoice receipt')
    const amount = isNonMonetary
      ? 'No fixed monetary value (MOU / Rate Card basis — no monetary consideration specified)'
      : formatPhp(numericValue ?? 0)
    const paymentClause = isNonMonetary
      ? `<li><strong>Consideration &amp; Non-Monetary Basis:</strong> This Agreement carries no fixed monetary value (MOU / Rate Card basis — no monetary consideration specified). Future billable engagements require separate signed schedules (${payTerms}).</li>`
      : `<li><strong>Payment &amp; Warranty:</strong> Invoices are payable within 30 days (${payTerms}) and cannot be unilaterally altered without written consent. All equipment/reagents carry FDA Philippines registration and 12-month defect repair/replacement warranty.</li>`
    const sig1Name = params.firstPartySignatoryName?.trim() || 'Authorized SBSI Representative'
    const sig1Title = params.firstPartySignatoryTitle?.trim() || 'Authorized Corporate Signatory'
    const sig2Name = params.secondPartySignatoryName?.trim() || 'Authorized Partner Representative'
    const sig2Title = params.secondPartySignatoryTitle?.trim() || 'Authorized Representative'

    const html = `
<h1 style="text-align: center;"><strong>${bp.title}</strong></h1>
<p style="text-align: center;"><strong>CONTRACT NO. SBSI-${params.sbuNumber}-${params.itemCode}</strong></p>
<hr />
<p>This <strong>${bp.name}</strong> is entered into as of <strong>${params.startDate}</strong> at ${place}, by and between:</p>
<p><strong>SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)</strong>, a corporation duly organized under Philippine law (First Party / ${bp.p1}); and</p>
<p><strong>${params.businessPartner}</strong>, an authorized business entity operating in <strong>${params.region}, Philippines</strong> (Second Party / ${bp.p2}).</p>

<h2><strong>1. SCOPE, SPECIFICATIONS &amp; TERM</strong></h2>
<table class="crms-quill-table" style="width: 100%; border-collapse: collapse; margin-top: 0.5rem; margin-bottom: 0.75rem;">
  <tbody>
    <tr><td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Deliverable Scope</td><td style="padding: 6px 10px; border: 1px solid #cbd5e1;">${params.description}</td></tr>
    <tr><td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Item / Serial / SBU</td><td style="padding: 6px 10px; border: 1px solid #cbd5e1;">${params.itemCode} / ${params.serialNo} / SBU ${params.sbuNumber}</td></tr>
    <tr><td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Region &amp; Period</td><td style="padding: 6px 10px; border: 1px solid #cbd5e1;">${params.region}, Philippines (${params.startDate} to ${params.endDate})</td></tr>
    <tr><td style="padding: 6px 10px; border: 1px solid #cbd5e1; font-weight: bold;">Value &amp; Payment</td><td style="padding: 6px 10px; border: 1px solid #cbd5e1;">${amount} (${payTerms})</td></tr>
  </tbody>
</table>
<p>No silent or indefinite auto-renewal applies; any extension or non-renewal requires sixty (60) days prior written notice. Relationship is non-exclusive.</p>

<div class="crms-page-break"></div>

<h2><strong>2. PLAYBOOK SLA, WARRANTY, LIABILITY &amp; DATA PRIVACY</strong></h2>
<ol>
  ${paymentClause}
  <li><strong>SLA &amp; Liability Cap:</strong> Support requests are acknowledged within 24 hours with escalation/credit remedies. Aggregate liability is capped at 12 months fees except gross negligence, willful misconduct, or confidentiality breach, with mutual indemnification.</li>
  <li><strong>Data Privacy &amp; IP (RA 10173):</strong> Both Parties safeguard data per RA 10173 (72-hour breach notice, bounded retention) and retain ownership of background IP.</li>
</ol>

<div class="crms-page-break"></div>

<h2><strong>3. TERMINATION, FORCE MAJEURE, GOVERNING LAW &amp; SIGNATURES</strong></h2>
<p>Termination for material breach requires a 30-day written cure period; convenience termination requires 60 days written notice. Mutual Force Majeure excuses events beyond reasonable control. Governed by Philippine law with ADR under RA 9285 in ${place}.</p>
<table class="crms-signature-table" data-signature-block="true" style="width: 100%; border: 1px solid #cbd5e1; margin-top: 1.5rem; border-collapse: collapse;">
  <tbody>
    <tr>
      <th style="padding: 10px 12px; border: 1px solid #cbd5e1; text-align: left; width: 50%;">FIRST PARTY (${bp.p1})<br />SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)</th>
      <th style="padding: 10px 12px; border: 1px solid #cbd5e1; text-align: left; width: 50%;">SECOND PARTY (${bp.p2})<br />${params.businessPartner}</th>
    </tr>
    <tr>
      <td style="padding: 12px; border: 1px solid #cbd5e1; vertical-align: bottom; width: 50%;">
        <div class="crms-signature-space" style="height: 64px;">&nbsp;</div>
        <div>________________________________________</div>
        <div><em>Signature over Printed Name</em></div>
        <div><strong>${sig1Name}</strong></div>
        <div>${sig1Title}</div>
        <div>Scientific Biotech Specialties, Inc. (SBSI)</div>
        <div>Date: ________________________</div>
      </td>
      <td style="padding: 12px; border: 1px solid #cbd5e1; vertical-align: bottom; width: 50%;">
        <div class="crms-signature-space" style="height: 64px;">&nbsp;</div>
        <div>________________________________________</div>
        <div><em>Signature over Printed Name</em></div>
        <div><strong>${sig2Name}</strong></div>
        <div>${sig2Title}</div>
        <div>${params.businessPartner}</div>
        <div>Date: ________________________</div>
      </td>
    </tr>
  </tbody>
</table>`

    return {
      title: `${bp.title} - ${params.businessPartner}`,
      summary: `Playbook-aligned ${bp.name} between Scientific Biotech Specialties, Inc. (SBSI) and ${params.businessPartner}.`,
      html_content: html,
      contract_value: isNonMonetary ? null : numericValue,
      no_monetary_value: isNonMonetary,
      source: 'client_fallback',
    }
  }

  return {
    isGenerating,
    error,
    result,
    generate,
  }
}
