import { describe, expect, it } from 'vitest'
import { compareSnapshotToCurrent, computeVersionDiff } from '../versionHistoryDiff'

describe('versionHistoryDiff', () => {
  const v1 = {
    version: 1,
    businessPartner: 'Acme Corp',
    category: 'Service Agreement',
    itemCode: 'ITM-0001',
    description: 'Old Desc',
    serialNo: 'SN-2026-0001',
    sbuNumber: '',
    region: 'Luzon',
    startDate: '2026-01-01',
    endDate: '2027-01-01',
    docs: [{ id: 'doc-1', name: 'old.pdf' }],
  }

  const current = {
    version: 2,
    businessPartner: 'Acme Corp',
    category: 'Service Agreement',
    itemCode: 'ITM-0001',
    description: 'New Desc',
    serialNo: 'SN-2026-0001',
    sbuNumber: 'SBU-001',
    region: 'Luzon',
    startDate: '2026-01-01',
    endDate: '2027-01-01',
    docs: [{ id: 'doc-1', name: 'old.pdf' }, { id: 'doc-2', name: 'amendment.pdf' }],
  }

  it('tracks added and removed documents plus missing field placeholders between versions', () => {
    const diff = computeVersionDiff(current, [v1], 2)
    expect(diff.hasBaseline).toBe(true)
    expect(diff.fields).toEqual([
      { field: 'Description', old: 'Old Desc', new: 'New Desc' },
      { field: 'SBU Number', old: '(missing)', new: 'SBU-001' },
    ])
    expect(diff.docs.added).toEqual(['amendment.pdf'])
    expect(diff.docs.removed).toEqual([])
  })

  it('summarizes initial baseline docs cleanly on Version 1', () => {
    const diff = computeVersionDiff(v1, [v1], 2)
    expect(diff.hasBaseline).toBe(false)
    expect(diff.docs.added).toEqual(['old.pdf'])
  })

  it('highlights outdated fields, missing storage files, and doc changes against Current', () => {
    const snapWithMissing = {
      ...v1,
      docs: [{ id: 'doc-1', name: 'old.pdf', fileAvailable: false }],
    }
    const cmp = compareSnapshotToCurrent(snapWithMissing, {
      ...current,
      docs: [{ id: 'doc-2', name: 'amendment.pdf' }],
    })
    expect(cmp.outdatedFields.map(f => f.field)).toEqual(['Description', 'SBU Number'])
    expect(cmp.addedInCurrentDocs).toEqual(['amendment.pdf'])
    expect(cmp.removedFromCurrentDocs).toEqual(['old.pdf'])
    expect(cmp.missingStorageDocs).toEqual(['old.pdf'])
  })
})
