import type { UploadedDoc } from '@/types/contract'

export interface FieldDiffItem {
  field: string
  old: string
  new: string
}

export interface DocDiffSummary {
  added: string[]
  removed: string[]
  currentEmpty: boolean
}

export interface VersionDiffResult {
  hasBaseline: boolean
  fields: FieldDiffItem[]
  docs: DocDiffSummary
}

export interface SnapshotComparison {
  outdatedFields: FieldDiffItem[]
  addedInCurrentDocs: string[]
  removedFromCurrentDocs: string[]
  missingDocsInSnapshot: boolean
  missingStorageDocs: string[]
}

const TRACKED_FIELDS = [
  { key: 'businessPartner', label: 'Business Partner' },
  { key: 'category', label: 'Category' },
  { key: 'itemCode', label: 'Item Code' },
  { key: 'description', label: 'Description' },
  { key: 'serialNo', label: 'Serial No' },
  { key: 'sbuNumber', label: 'SBU Number' },
  { key: 'region', label: 'Region' },
  { key: 'startDate', label: 'Start Date' },
  { key: 'endDate', label: 'End Date' },
] as const

function docIdentity(doc: Partial<UploadedDoc>): string {
  return String(doc.id || doc.name || '').trim()
}

export function computeDocDiff(
  prevDocs: Partial<UploadedDoc>[] = [],
  nextDocs: Partial<UploadedDoc>[] = [],
): DocDiffSummary {
  const prevMap = new Map<string, string>()
  for (const d of prevDocs) {
    const id = docIdentity(d)
    if (id) prevMap.set(id, d.name || id)
  }

  const nextMap = new Map<string, string>()
  for (const d of nextDocs) {
    const id = docIdentity(d)
    if (id) nextMap.set(id, d.name || id)
  }

  const added: string[] = []
  for (const [id, name] of nextMap) {
    if (!prevMap.has(id)) added.push(name)
  }

  const removed: string[] = []
  for (const [id, name] of prevMap) {
    if (!nextMap.has(id)) removed.push(name)
  }

  return { added, removed, currentEmpty: nextDocs.length === 0 }
}

export function computeFieldDiffs(
  prevState: Record<string, any> | null,
  nextState: Record<string, any>,
): FieldDiffItem[] {
  if (!prevState) return []
  const diffs: FieldDiffItem[] = []
  for (const f of TRACKED_FIELDS) {
    const oldVal = String(prevState[f.key] ?? '').trim()
    const newVal = String(nextState[f.key] ?? '').trim()
    if (oldVal !== newVal) {
      diffs.push({
        field: f.label,
        old: oldVal || '(missing)',
        new: newVal || '(missing)',
      })
    }
  }
  return diffs
}

export function computeVersionDiff(
  target: Record<string, any>,
  snapshots: Record<string, any>[],
  activeVersion: number,
): VersionDiffResult {
  const sorted = [...snapshots].sort((a, b) => a.version - b.version)
  let prevState: Record<string, any> | null = null

  if (target.version === activeVersion) {
    if (sorted.length > 0) prevState = sorted[sorted.length - 1]
  } else {
    const idx = sorted.findIndex(s => s.version === target.version)
    if (idx > 0) prevState = sorted[idx - 1]
  }

  if (!prevState) {
    return {
      hasBaseline: false,
      fields: [],
      docs: {
        added: ((target.docs as Partial<UploadedDoc>[]) ?? []).map(d => d.name || docIdentity(d)).filter(Boolean),
        removed: [],
        currentEmpty: !target.docs || target.docs.length === 0,
      },
    }
  }

  return {
    hasBaseline: true,
    fields: computeFieldDiffs(prevState, target),
    docs: computeDocDiff(prevState.docs ?? [], target.docs ?? []),
  }
}

export function compareSnapshotToCurrent(
  snapshot: Record<string, any>,
  current: Record<string, any>,
): SnapshotComparison {
  const outdatedFields = computeFieldDiffs(snapshot, current)
  const docDiff = computeDocDiff(snapshot.docs ?? [], current.docs ?? [])
  const missingStorageDocs = ((snapshot.docs as UploadedDoc[]) ?? [])
    .filter(d => d.fileAvailable === false)
    .map(d => d.name)

  return {
    outdatedFields,
    addedInCurrentDocs: docDiff.added,
    removedFromCurrentDocs: docDiff.removed,
    missingDocsInSnapshot: !snapshot.docs || snapshot.docs.length === 0,
    missingStorageDocs,
  }
}
