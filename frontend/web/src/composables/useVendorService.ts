import { useAuth } from './useAuth'
import type { Partner, AddPartnerForm, SuggestedVendor, PartnerClassTier } from '@/types/partner'

const BASE_URL = import.meta.env.VITE_VENDOR_API_URL as string

function makeHeaders(): HeadersInit {
  const { state } = useAuth()
  return {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
    ...(state.token ? { 'Authorization': `Bearer ${state.token}` } : {}),
  }
}

function mapPartner(d: any): Partner {
  const rawCode = d.bp_code || `BP-${String(d.partner_id).padStart(4, '0')}`
  const code = String(rawCode).replace(/^(BP-)+/i, 'BP-')
  return {
    id:            code,
    db_id:         d.partner_id,
    name:          d.partner_name   ?? '',
    industry:      d.industry       ?? '',
    region:        (d.region        ?? null) as Partner['region'],
    classTier:     (d.class_tier    ?? 'Class C') as PartnerClassTier,
    status:        (d.status        ?? 'Active') as Partner['status'],
    contactPerson: d.contact_person ?? '',
    email:         d.email          ?? '',
    phone:         d.contact_number ?? '',
    address:       d.address        ?? '',
    bpCode:        code,
    tinId:         d.tin_id         ?? null,
    tinNumber:     d.tin_id         ?? null,
  }
}

function mapSupplier(d: any): Partner {
  return {
    id:            d.supplier_id,
    db_id:         d.supplier_id,
    name:          d.supplier_name  ?? '',
    industry:      d.industry       ?? '',
    region:        (d.region        ?? null) as Partner['region'],
    classTier:     (d.class_tier    ?? 'Class C') as PartnerClassTier,
    status:        (d.status        ?? 'Active') as Partner['status'],
    contactPerson: d.contact_person ?? '',
    email:         d.email          ?? '',
    phone:         d.contact_number ?? '',
    address:       d.address        ?? '',
    bpCode:        null,
    tinNumber:     d.tin_number     ?? null,
    isAccredited:  Boolean(d.is_accredited),
    isFlagged:     Boolean(d.is_flagged),
    defaultExpenseCategory: d.default_expense_category ?? null,
  }
}

function toUrl(path: string): URL {
  const origin = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
  return new URL(path, origin)
}

async function fetchAllPages(firstUrl: string): Promise<any[]> {
  let url: string | null = firstUrl
  const all: any[] = []
  while (url) {
    const res = await fetch(url, { headers: makeHeaders() })
    if (!res.ok) throw new Error(`Request failed: ${res.status}`)
    const json = await res.json()
    all.push(...(json.data ?? []))
    if (json.next_page_url) {
      try {
        const next = toUrl(json.next_page_url)
        const cleanPath = next.pathname.replace(/^\/api/, '')
        url = toUrl(`${BASE_URL}${cleanPath}${next.search}`).toString()
      } catch {
        url = null
      }
    } else {
      url = null
    }
  }
  return all
}

async function fetchPartners(region?: string): Promise<Partner[]> {
  const url = toUrl(`${BASE_URL}/partners`)
  if (region) url.searchParams.set('region', region)
  const rows = await fetchAllPages(url.toString())
  return rows.map(mapPartner)
}

async function createPartner(form: AddPartnerForm): Promise<{ partner: Partner; warnings: any[] }> {
  const res = await fetch(`${BASE_URL}/partners`, {
    method: 'POST',
    headers: makeHeaders(),
    body: JSON.stringify({
      bp_code:        `BP-${Date.now()}`,
      tin_id:         form.tinNumber || null,
      partner_name:   form.name,
      industry:       form.industry,
      contact_person: form.contactPerson,
      contact_number: form.phone,
      email:          form.email,
      address:        form.address,
      region:         form.region || null,
      class_tier:     form.classTier || 'Class C',
      status:         form.status,
    }),
  })
  const json = await res.json()
  if (!res.ok) throw json
  return { partner: mapPartner(json.data), warnings: json.warnings ?? [] }
}

async function updatePartner(id: number, form: AddPartnerForm, bpCode: string | null): Promise<{ partner: Partner; warnings: any[] }> {
  const res = await fetch(`${BASE_URL}/partners/${id}`, {
    method: 'PUT',
    headers: makeHeaders(),
    body: JSON.stringify({
      bp_code:        bpCode ?? `BP-${Date.now()}`,
      tin_id:         form.tinNumber || null,
      partner_name:   form.name,
      industry:       form.industry,
      contact_person: form.contactPerson,
      contact_number: form.phone,
      email:          form.email,
      address:        form.address,
      region:         form.region || null,
      class_tier:     form.classTier || 'Class C',
      status:         form.status,
    }),
  })
  const json = await res.json()
  if (!res.ok) throw json
  return { partner: mapPartner(json.data), warnings: json.warnings ?? [] }
}

async function fetchPartnerById(id: number | string): Promise<Partner> {
  const cleanId = String(id).replace(/^(BP-)+/i, 'BP-')
  const res = await fetch(`${BASE_URL}/partners/${cleanId}`, { headers: makeHeaders() })
  const json = await res.json()
  if (!res.ok) throw json
  return mapPartner(json.data)
}

async function deletePartner(id: number): Promise<void> {
  const res = await fetch(`${BASE_URL}/partners/${id}`, {
    method: 'DELETE',
    headers: makeHeaders(),
  })
  if (!res.ok) {
    const json = await res.json().catch(() => ({}))
    throw json
  }
}

async function fetchSuppliers(region?: string): Promise<Partner[]> {
  const url = toUrl(`${BASE_URL}/suppliers`)
  if (region) url.searchParams.set('region', region)
  const rows = await fetchAllPages(url.toString())
  return rows.map(mapSupplier)
}

async function createSupplier(form: AddPartnerForm): Promise<{ partner: Partner; warnings: any[] }> {
  const res = await fetch(`${BASE_URL}/suppliers`, {
    method: 'POST',
    headers: makeHeaders(),
    body: JSON.stringify({
      supplier_name:  form.name,
      tin_number:     form.tinNumber || null,
      industry:       form.industry,
      contact_person: form.contactPerson,
      contact_number: form.phone,
      email:          form.email,
      address:        form.address,
      region:         form.region || null,
      class_tier:     form.classTier || 'Class C',
      status:         form.status,
    }),
  })
  const json = await res.json()
  if (!res.ok) throw json
  return { partner: mapSupplier(json.data), warnings: json.warnings ?? [] }
}

async function updateSupplier(id: number, form: AddPartnerForm): Promise<{ partner: Partner; warnings: any[] }> {
  const res = await fetch(`${BASE_URL}/suppliers/${id}`, {
    method: 'PUT',
    headers: makeHeaders(),
    body: JSON.stringify({
      supplier_name:  form.name,
      tin_number:     form.tinNumber || null,
      industry:       form.industry,
      contact_person: form.contactPerson,
      contact_number: form.phone,
      email:          form.email,
      address:        form.address,
      region:         form.region || null,
      class_tier:     form.classTier || 'Class C',
      status:         form.status,
    }),
  })
  const json = await res.json()
  if (!res.ok) throw json
  return { partner: mapSupplier(json.data), warnings: json.warnings ?? [] }
}

async function fetchSupplierById(id: number): Promise<Partner> {
  const res = await fetch(`${BASE_URL}/suppliers/${id}`, { headers: makeHeaders() })
  const json = await res.json()
  if (!res.ok) throw json
  return mapSupplier(json.data)
}

async function deleteSupplier(id: number): Promise<void> {
  const res = await fetch(`${BASE_URL}/suppliers/${id}`, {
    method: 'DELETE',
    headers: makeHeaders(),
  })
  if (!res.ok) {
    const json = await res.json().catch(() => ({}))
    throw json
  }
}

function mapSuggestedVendor(d: any): SuggestedVendor {
  return {
    suggestedVendorId: Number(d.suggested_vendor_id),
    vendorName: d.vendor_name ?? '',
    tinNumber: d.tin_number ?? null,
    industry: d.industry ?? null,
    contactPerson: d.contact_person ?? null,
    contactNumber: d.contact_number ?? null,
    email: d.email ?? null,
    address: d.address ?? null,
    region: d.region ?? null,
    defaultExpenseCategory: d.default_expense_category ?? null,
    sourceSystem: d.source_system ?? 'SERMS',
    sourceReceiptId: d.source_receipt_id ?? null,
    status: d.status ?? 'Pending',
    createdAt: d.created_at ?? null,
  }
}

async function fetchSuggestedVendors(status: string = 'Pending'): Promise<SuggestedVendor[]> {
  const res = await fetch(`${BASE_URL}/suggested-vendors?status=${encodeURIComponent(status)}`, {
    headers: makeHeaders(),
  })
  if (!res.ok) throw new Error(`Request failed: ${res.status}`)
  const json = await res.json()
  return (json.data ?? []).map(mapSuggestedVendor)
}

async function approveSuggestedVendor(id: number, isAccredited: boolean = true, email?: string): Promise<void> {
  const payload: Record<string, unknown> = { is_accredited: isAccredited }
  if (email !== undefined && email.trim() !== '') {
    payload.email = email.trim()
  }
  const res = await fetch(`${BASE_URL}/suggested-vendors/${id}/approve`, {
    method: 'POST',
    headers: makeHeaders(),
    body: JSON.stringify(payload),
  })
  if (!res.ok) {
    const json = await res.json().catch(() => ({}))
    throw json
  }
}

async function rejectSuggestedVendor(id: number, rejectionReason?: string): Promise<void> {
  const res = await fetch(`${BASE_URL}/suggested-vendors/${id}/reject`, {
    method: 'POST',
    headers: makeHeaders(),
    body: JSON.stringify({ rejection_reason: rejectionReason ?? null }),
  })
  if (!res.ok) {
    const json = await res.json().catch(() => ({}))
    throw json
  }
}

export function useVendorService() {
  return {
    fetchPartners,
    fetchPartnerById,
    createPartner,
    updatePartner,
    deletePartner,
    fetchSuppliers,
    fetchSupplierById,
    createSupplier,
    updateSupplier,
    deleteSupplier,
    fetchSuggestedVendors,
    approveSuggestedVendor,
    rejectSuggestedVendor,
  }
}
