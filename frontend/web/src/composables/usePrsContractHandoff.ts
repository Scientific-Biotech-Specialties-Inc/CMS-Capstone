import { ref } from 'vue'
import type { LocationQuery } from 'vue-router'
import { useAuth } from './useAuth'

export const MAX_EQUIPMENT_ITEMS = 20

export interface EquipmentFormRow {
  equipmentName: string
  brand: string
  model: string
}

export interface ProductPlacementTargetForm {
  productId?: number
  itemCode: string
  sbuNumber: string
  description: string
  serialNo: string
  equipmentItems: EquipmentFormRow[]
}

export function isEquipmentRowEmpty(item?: Partial<EquipmentFormRow> | null): boolean {
  if (!item) return true
  return !String(item.equipmentName ?? '').trim()
    && !String(item.brand ?? '').trim()
    && !String(item.model ?? '').trim()
}

export function findFirstEmptyEquipmentRowIndex(items: readonly EquipmentFormRow[]): number {
  return items.findIndex(item => isEquipmentRowEmpty(item))
}

export function catalogProductToEquipmentItem(
  p: CatalogProduct,
  fallback: EquipmentFormRow = { equipmentName: '', brand: '', model: '' }
): EquipmentFormRow {
  return {
    equipmentName: p.productName,
    brand: (p.brand || p.manufacturer) ? (p.brand ?? p.manufacturer ?? '') : fallback.brand,
    model: p.model ? p.model : fallback.model,
  }
}

export function applyCatalogProductToForm(
  form: ProductPlacementTargetForm,
  product: CatalogProduct,
  mode: 'fill-empty' | 'append' | 'replace-first'
): { index: number } {
  const applyPrimaryScalars = (overwriteExisting: boolean) => {
    if (overwriteExisting || !form.productId) {
      form.productId = product.productId
    }
    if (overwriteExisting || !String(form.itemCode || '').trim()) {
      form.itemCode = product.productCode
    }
    if (overwriteExisting || !String(form.sbuNumber || '').trim()) {
      form.sbuNumber = product.sbuNumber
    }
    if (overwriteExisting || !String(form.description || '').trim()) {
      form.description = product.description || product.productName
    }
    if (product.serialNumber && (overwriteExisting || !String(form.serialNo || '').trim())) {
      form.serialNo = product.serialNumber
    }
  }

  if (mode === 'fill-empty') {
    const emptyIdx = findFirstEmptyEquipmentRowIndex(form.equipmentItems)
    const targetIdx = emptyIdx >= 0 ? emptyIdx : 0
    const existing = form.equipmentItems[targetIdx] ?? { equipmentName: '', brand: '', model: '' }
    const nextItems = [...form.equipmentItems]
    nextItems[targetIdx] = catalogProductToEquipmentItem(product, existing)
    form.equipmentItems = nextItems
    applyPrimaryScalars(targetIdx === 0)
    return { index: targetIdx }
  }

  if (mode === 'append') {
    if (form.equipmentItems.length >= MAX_EQUIPMENT_ITEMS) {
      return { index: -1 }
    }
    const nextItems = [...form.equipmentItems, catalogProductToEquipmentItem(product)]
    form.equipmentItems = nextItems
    applyPrimaryScalars(false)
    return { index: nextItems.length - 1 }
  }

  const existingFirst = form.equipmentItems[0] ?? { equipmentName: '', brand: '', model: '' }
  const nextItems = [...form.equipmentItems]
  nextItems[0] = catalogProductToEquipmentItem(product, existingFirst)
  form.equipmentItems = nextItems
  applyPrimaryScalars(true)
  return { index: 0 }
}

export interface CatalogProduct {
  id: number
  productId: number
  productName: string
  productCode: string
  serialNumber: string | null
  sbu: number | null
  sbuNumber: string
  category: string | null
  manufacturer: string | null
  brand: string | null
  model: string | null
  description: string | null
  isActive: boolean
}

export function readPrsContractLink(query: LocationQuery) {
  const positiveId = (value: LocationQuery[string]) => {
    const id = typeof value === 'string' ? Number(value) : 0
    return Number.isSafeInteger(id) && id > 0 ? id : undefined
  }
  const parseIdList = (val: LocationQuery[string]): number[] => {
    const raw = Array.isArray(val) ? val.join(',') : (typeof val === 'string' ? val : '')
    return Array.from(new Set(
      raw.split(',')
        .map(s => Number(s.trim()))
        .filter(id => Number.isSafeInteger(id) && id > 0)
    ))
  }
  const singleProductId = positiveId(query.product_id)
  const productIds = Array.from(new Set([
    ...parseIdList(query.product_ids),
    ...(singleProductId ? [singleProductId] : []),
  ]))
  const sbu = typeof query.sbu === 'string' ? query.sbu.replace(/^SBU[- ]?/i, '') : ''

  return {
    prsActivityId: positiveId(query.prs_activity_id),
    productId: productIds[0],
    productIds,
    prsInstitutionId: positiveId(query.prs_institution_id),
    prsBranchId: positiveId(query.prs_branch_id),
    businessPartner: typeof query.bp_name === 'string' ? query.bp_name : undefined,
    sbuNumber: /^\d{1,3}$/.test(sbu) ? `SBU-${sbu.padStart(3, '0')}` : undefined,
    description: typeof query.description === 'string' ? query.description : undefined,
  }
}

export function usePrsContractHandoff() {
  const { state } = useAuth()
  const catalogError = ref('')

  async function fetchCatalogProduct(productId: number) {
    const response = await fetch(`${import.meta.env.VITE_CONTRACT_API_URL}/products/${productId}`, {
      headers: { Authorization: `Bearer ${state.token}`, Accept: 'application/json' },
    })
    if (!response.ok) throw new Error('Product lookup failed')
    const { data }: { data: Record<string, any> } = await response.json()
    return {
      productId: Number(data.product_id ?? data.id ?? productId),
      itemCode: String(data.item_code ?? data.product_code ?? ''),
      sbuNumber: String(data.sbu_number ?? ''),
      description: String(data.description ?? data.product_name ?? ''),
      serialNo: data.serial_number ? String(data.serial_number) : undefined,
      equipmentName: data.product_name ? String(data.product_name) : undefined,
      brand: data.brand || data.manufacturer ? String(data.brand ?? data.manufacturer) : undefined,
      model: data.model ? String(data.model) : undefined,
      productCategory: data.category ? String(data.category) : undefined,
    }
  }

  async function fetchCatalogProducts(search = ''): Promise<CatalogProduct[]> {
    catalogError.value = ''
    const base = import.meta.env.VITE_CONTRACT_API_URL
    const origin = typeof window !== 'undefined' ? window.location.origin : 'http://localhost'
    const url = new URL(`${base}/products`, origin)
    if (search.trim()) {
      url.searchParams.set('search', search.trim())
    }
    try {
      const response = await fetch(url.toString(), {
        headers: { Authorization: `Bearer ${state.token}`, Accept: 'application/json' },
      })
      if (!response.ok) {
        catalogError.value = 'Synced PRS product catalog is unavailable — you can still enter item details manually.'
        return []
      }
      const json = await response.json()
      return (json.data ?? []).map((d: Record<string, any>): CatalogProduct => ({
        id: Number(d.product_id ?? d.id),
        productId: Number(d.product_id ?? d.id),
        productName: String(d.product_name ?? ''),
        productCode: String(d.product_code ?? d.item_code ?? ''),
        serialNumber: d.serial_number ? String(d.serial_number) : null,
        sbu: d.sbu !== null && d.sbu !== undefined ? Number(d.sbu) : null,
        sbuNumber: String(d.sbu_number ?? ''),
        category: d.category ? String(d.category) : null,
        manufacturer: d.manufacturer ? String(d.manufacturer) : null,
        brand: d.brand ? String(d.brand) : null,
        model: d.model ? String(d.model) : null,
        description: d.description ? String(d.description) : null,
        isActive: Boolean(d.is_active ?? true),
      }))
    } catch {
      catalogError.value = 'PRS product catalog sync is unreachable — enter item details manually below.'
      return []
    }
  }

  async function fetchCatalogProductsByIds(productIds: number[]) {
    const uniqueIds = Array.from(new Set(productIds.filter(id => Number.isSafeInteger(id) && id > 0)))
    if (uniqueIds.length === 0) return []
    return Promise.all(uniqueIds.map(id => fetchCatalogProduct(id)))
  }

  async function fetchPrsPrefill(productIds: number[]) {
    const products = await fetchCatalogProductsByIds(productIds)
    if (products.length === 0) return null
    const primary = products[0]!
    const equipmentItems = products.map(p => ({
      equipmentName: p.equipmentName ?? '',
      brand: p.brand ?? '',
      model: p.model ?? '',
    }))
    return { primary, equipmentItems }
  }

  return { fetchCatalogProduct, fetchCatalogProductsByIds, fetchPrsPrefill, fetchCatalogProducts, catalogError }
}
