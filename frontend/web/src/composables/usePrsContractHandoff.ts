import { ref } from 'vue'
import type { LocationQuery } from 'vue-router'
import { useAuth } from './useAuth'

export const MAX_EQUIPMENT_ITEMS = 20

export type LockableEquipmentField =
  | 'itemCode'
  | 'description'
  | 'serialNo'
  | 'sbuNumber'
  | 'equipmentName'
  | 'brand'
  | 'model'

export interface EquipmentFormRow {
  productId?: number | null
  itemCode?: string
  description?: string
  serialNo?: string
  sbuNumber?: string
  equipmentName: string
  brand: string
  model: string
  fromPrs?: boolean
  lockedFields?: LockableEquipmentField[]
}

export interface ProductPlacementTargetForm {
  productId?: number
  itemCode: string
  sbuNumber: string
  description: string
  serialNo: string
  equipmentItems: EquipmentFormRow[]
}

export function createEmptyEquipmentRow(): EquipmentFormRow {
  return {
    productId: null,
    itemCode: '',
    description: '',
    serialNo: '',
    sbuNumber: '',
    equipmentName: '',
    brand: '',
    model: '',
    fromPrs: false,
    lockedFields: [],
  }
}

export function isEquipmentRowEmpty(item?: Partial<EquipmentFormRow> | null): boolean {
  if (!item) return true
  return !String(item.itemCode ?? '').trim()
    && !String(item.description ?? '').trim()
    && !String(item.serialNo ?? '').trim()
    && !String(item.sbuNumber ?? '').trim()
    && !String(item.equipmentName ?? '').trim()
    && !String(item.brand ?? '').trim()
    && !String(item.model ?? '').trim()
}

export function computeLockedFieldsForRow(row: Partial<EquipmentFormRow>): LockableEquipmentField[] {
  const candidates: LockableEquipmentField[] = [
    'itemCode',
    'description',
    'serialNo',
    'sbuNumber',
    'equipmentName',
    'brand',
    'model',
  ]
  return candidates.filter(key => String(row[key] ?? '').trim() !== '')
}

export function isEquipmentFieldLocked(item: Partial<EquipmentFormRow> | null | undefined, field: LockableEquipmentField): boolean {
  if (!item?.fromPrs && !item?.productId) return false
  if (Array.isArray(item.lockedFields)) {
    return item.lockedFields.includes(field)
  }
  return String(item[field] ?? '').trim() !== ''
}

export function mapApiEquipmentItems(data: Record<string, any>): EquipmentFormRow[] {
  const rawList = Array.isArray(data.equipment_items) ? data.equipment_items : []
  if (rawList.length > 0) {
    return rawList.map((item: any, idx: number): EquipmentFormRow => {
      const productId = item?.product_id ?? item?.productId ?? (idx === 0 ? (data.product_id ?? null) : null)
      const fromPrs = Boolean(item?.from_prs ?? item?.fromPrs ?? (productId !== null && productId !== undefined))
      const row: EquipmentFormRow = {
        productId: productId !== null && productId !== undefined && productId !== '' ? Number(productId) : null,
        itemCode: String(item?.item_code ?? item?.itemCode ?? (idx === 0 ? (data.item_code ?? '') : '')),
        description: String(item?.description ?? (idx === 0 ? (data.description ?? '') : '')),
        serialNo: String(item?.serial_number ?? item?.serialNo ?? (idx === 0 ? (data.serial_number ?? '') : '')),
        sbuNumber: String(item?.sbu_number ?? item?.sbuNumber ?? (idx === 0 ? (data.sbu_number ?? '') : '')),
        equipmentName: String(item?.equipment_name ?? item?.equipmentName ?? (idx === 0 ? (data.equipment_name ?? '') : '')),
        brand: String(item?.brand ?? (idx === 0 ? (data.brand ?? '') : '')),
        model: String(item?.model ?? (idx === 0 ? (data.model ?? '') : '')),
        fromPrs,
      }
      const rawLocked = item?.locked_fields ?? item?.lockedFields
      if (Array.isArray(rawLocked)) {
        const keyMap: Record<string, LockableEquipmentField> = {
          item_code: 'itemCode',
          itemCode: 'itemCode',
          description: 'description',
          serial_number: 'serialNo',
          serialNo: 'serialNo',
          sbu_number: 'sbuNumber',
          sbuNumber: 'sbuNumber',
          equipment_name: 'equipmentName',
          equipmentName: 'equipmentName',
          brand: 'brand',
          model: 'model',
        }
        row.lockedFields = Array.from(new Set(
          rawLocked.map((k: string) => keyMap[k]).filter((k): k is LockableEquipmentField => Boolean(k))
        ))
      } else if (fromPrs) {
        row.lockedFields = computeLockedFieldsForRow(row)
      } else {
        row.lockedFields = []
      }
      return row
    })
  }

  if (data.item_code || data.description || data.serial_number || data.sbu_number || data.equipment_name || data.brand || data.model) {
    const productId = data.product_id ?? null
    const fromPrs = productId !== null && productId !== undefined
    const row: EquipmentFormRow = {
      productId: fromPrs ? Number(productId) : null,
      itemCode: String(data.item_code ?? ''),
      description: String(data.description ?? ''),
      serialNo: String(data.serial_number ?? ''),
      sbuNumber: String(data.sbu_number ?? ''),
      equipmentName: String(data.equipment_name ?? ''),
      brand: String(data.brand ?? ''),
      model: String(data.model ?? ''),
      fromPrs,
    }
    row.lockedFields = fromPrs ? computeLockedFieldsForRow(row) : []
    return [row]
  }

  return []
}

export function findFirstEmptyEquipmentRowIndex(items: readonly EquipmentFormRow[]): number {
  return items.findIndex(item => isEquipmentRowEmpty(item))
}

export function findMatchingProductRowIndex(
  items: readonly EquipmentFormRow[],
  product: CatalogProduct
): number {
  const targetCode = String(product.productCode || '').trim().toLowerCase()
  const targetName = String(product.productName || '').trim().toLowerCase()

  return items.findIndex(item => {
    if (item.productId && item.productId === product.productId) return true
    const itemCode = String(item.itemCode || '').trim().toLowerCase()
    if (targetCode && itemCode && itemCode === targetCode) return true
    const equipName = String(item.equipmentName || '').trim().toLowerCase()
    if (targetName && equipName && equipName === targetName) return true
    return false
  })
}

export function isRowMissingPrsDetails(item: EquipmentFormRow): boolean {
  return !item.fromPrs
    || !item.productId
    || !String(item.itemCode || '').trim()
    || !String(item.description || '').trim()
    || !String(item.sbuNumber || '').trim()
}

export function hydrateEquipmentRowWithProduct(
  form: ProductPlacementTargetForm,
  rowIndex: number,
  product: CatalogProduct
): void {
  const existing = form.equipmentItems[rowIndex] ?? createEmptyEquipmentRow()
  const nextItems = [...form.equipmentItems]
  nextItems[rowIndex] = catalogProductToEquipmentItem(product, existing)
  form.equipmentItems = nextItems
  if (rowIndex === 0) {
    form.productId = product.productId
    form.itemCode = product.productCode
    form.sbuNumber = product.sbuNumber
    form.description = product.description || product.productName
    if (product.serialNumber) form.serialNo = product.serialNumber
  }
}

export function catalogProductToEquipmentItem(
  p: CatalogProduct,
  fallback: EquipmentFormRow = createEmptyEquipmentRow()
): EquipmentFormRow {
  const row: EquipmentFormRow = {
    productId: p.productId,
    itemCode: p.productCode || '',
    description: p.description || p.productName || '',
    serialNo: p.serialNumber ?? '',
    sbuNumber: p.sbuNumber || '',
    equipmentName: p.productName || '',
    brand: (p.brand || p.manufacturer) ? (p.brand ?? p.manufacturer ?? '') : (fallback.fromPrs ? '' : fallback.brand),
    model: p.model ? p.model : (fallback.fromPrs ? '' : fallback.model),
    fromPrs: true,
  }
  row.lockedFields = computeLockedFieldsForRow(row)
  return row
}

export interface EquipmentItemTouched {
  itemCode: boolean
  description: boolean
  serialNo: boolean
  sbuNumber: boolean
  brand: boolean
  model: boolean
}

export function createEquipmentTouchedRow(initial = false): EquipmentItemTouched {
  return {
    itemCode: initial,
    description: initial,
    serialNo: initial,
    sbuNumber: initial,
    brand: initial,
    model: initial,
  }
}

export function validateEquipmentItemRow(
  item: Partial<EquipmentFormRow>,
  touched: Partial<EquipmentItemTouched>,
  serverErrors?: { itemCode?: string; serialNo?: string; sbuNumber?: string }
) {
  const itemCode = String(item.itemCode ?? '').trim()
  const description = String(item.description ?? '').trim()
  const serialNo = String(item.serialNo ?? '').trim()
  const sbuNumber = String(item.sbuNumber ?? '').trim()
  const brand = String(item.brand ?? '').trim()
  const model = String(item.model ?? '').trim()

  return {
    itemCode: touched.itemCode && !itemCode
      ? 'Item code is required.'
      : touched.itemCode && !/^ITM-\d{4}$/.test(itemCode)
      ? 'Item code must start with ITM- followed by 4 digits (e.g., ITM-0041).'
      : serverErrors?.itemCode || '',
    description: touched.description && !description ? 'Description is required.' : '',
    serialNo: touched.serialNo && !serialNo
      ? 'Serial number is required.'
      : touched.serialNo && !/^SN-\d{4}-\d{4}$/.test(serialNo)
      ? 'Serial number must be in the format SN-YYYY-xxxx (e.g., SN-2024-0041).'
      : serverErrors?.serialNo || '',
    sbuNumber: touched.sbuNumber && !sbuNumber
      ? 'SBU number is required.'
      : touched.sbuNumber && !/^SBU-\d{3}$/.test(sbuNumber)
      ? 'SBU number must start with SBU- followed by 3 digits (e.g., SBU-001).'
      : serverErrors?.sbuNumber || '',
    brand: touched.brand && !brand ? 'Brand is required.' : '',
    model: touched.model && !model ? 'Model is required.' : '',
  }
}

export function isEquipmentItemRowValid(item: Partial<EquipmentFormRow>): boolean {
  const itemCode = String(item.itemCode ?? '').trim()
  const description = String(item.description ?? '').trim()
  const serialNo = String(item.serialNo ?? '').trim()
  const sbuNumber = String(item.sbuNumber ?? '').trim()
  const brand = String(item.brand ?? '').trim()
  const model = String(item.model ?? '').trim()

  return Boolean(
    itemCode && /^ITM-\d{4}$/.test(itemCode)
    && description
    && serialNo && /^SN-\d{4}-\d{4}$/.test(serialNo)
    && sbuNumber && /^SBU-\d{3}$/.test(sbuNumber)
    && brand
    && model
  )
}

export function serializeEquipmentItemsForApi(items: readonly EquipmentFormRow[]) {
  const keyMap: Record<LockableEquipmentField, string> = {
    itemCode: 'item_code',
    description: 'description',
    serialNo: 'serial_number',
    sbuNumber: 'sbu_number',
    equipmentName: 'equipment_name',
    brand: 'brand',
    model: 'model',
  }
  return items.map(item => ({
    product_id: item.productId ?? null,
    item_code: String(item.itemCode ?? '').trim() || null,
    description: String(item.description ?? '').trim() || null,
    serial_number: String(item.serialNo ?? '').trim() || null,
    sbu_number: String(item.sbuNumber ?? '').trim() || null,
    equipment_name: String(item.equipmentName ?? '').trim() || null,
    brand: String(item.brand ?? '').trim() || null,
    model: String(item.model ?? '').trim() || null,
    from_prs: Boolean(item.fromPrs || item.productId),
    locked_fields: Array.isArray(item.lockedFields)
      ? item.lockedFields.map(f => keyMap[f]).filter(Boolean)
      : [],
  }))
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
    const equipmentItems: EquipmentFormRow[] = products.map(p => {
      const row: EquipmentFormRow = {
        productId: p.productId,
        itemCode: p.itemCode ?? '',
        description: p.description ?? '',
        serialNo: p.serialNo ?? '',
        sbuNumber: p.sbuNumber ?? '',
        equipmentName: p.equipmentName ?? '',
        brand: p.brand ?? '',
        model: p.model ?? '',
        fromPrs: true,
      }
      row.lockedFields = computeLockedFieldsForRow(row)
      return row
    })
    return { primary, equipmentItems }
  }

  return { fetchCatalogProduct, fetchCatalogProductsByIds, fetchPrsPrefill, fetchCatalogProducts, catalogError }
}
