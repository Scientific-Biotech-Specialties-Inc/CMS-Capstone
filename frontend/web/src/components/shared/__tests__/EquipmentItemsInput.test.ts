import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import EquipmentItemsInput from '../EquipmentItemsInput.vue'
import type { EquipmentItem } from '@/types/contract'

describe('EquipmentItemsInput', () => {
  it('renders a single row with item details, equipment fields, and an add button', () => {
    const items: EquipmentItem[] = [{
      itemCode: '',
      description: '',
      serialNo: '',
      sbuNumber: '',
      equipmentName: '',
      brand: '',
      model: '',
    }]
    const wrapper = mount(EquipmentItemsInput, {
      props: { modelValue: items },
    })

    // 3 PrefixedNumberInput (prefix + value = 6 inputs) + Description + Equipment Name + Brand + Model = 10 inputs
    expect(wrapper.findAll('input')).toHaveLength(10)
    expect(wrapper.find('button[aria-label="Add another equipment item"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label^="Remove equipment row"]').exists()).toBe(false)
  })

  it('emits an appended empty row with item code, description, serial, and SBU fields', async () => {
    const items: EquipmentItem[] = [{
      itemCode: 'ITM-0010',
      description: 'Hematology analyzer',
      serialNo: 'SN-2026-0010',
      sbuNumber: 'SBU-001',
      equipmentName: 'Analyzer',
      brand: 'Sysmex',
      model: 'XN-1000',
    }]
    const wrapper = mount(EquipmentItemsInput, {
      props: { modelValue: items },
    })

    await wrapper.find('button[aria-label="Add another equipment item"]').trigger('click')

    const emitted = wrapper.emitted('update:modelValue')
    expect(emitted).toBeTruthy()
    expect(emitted![0][0]).toEqual([
      items[0],
      {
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
      },
    ])
    expect(wrapper.emitted('add-row')).toHaveLength(1)
  })

  it('locks PRS-populated fields while keeping fields returned empty editable', async () => {
    const items: EquipmentItem[] = [{
      productId: 54,
      itemCode: 'ITM-0054',
      description: 'Lab supplies',
      serialNo: '',
      sbuNumber: 'SBU-006',
      equipmentName: 'ABD Lab Supplies',
      brand: 'ABD',
      model: 'Various',
      fromPrs: true,
      lockedFields: ['itemCode', 'description', 'sbuNumber', 'equipmentName', 'brand', 'model'],
    }]
    const wrapper = mount(EquipmentItemsInput, {
      props: { modelValue: items },
    })

    expect(wrapper.text()).toContain('Synced from PRS')

    // Serial No was empty from PRS so its suffix input remains editable
    const serialInput = wrapper.find('input[placeholder="2026-0041"]')
    expect(serialInput.attributes('disabled')).toBeUndefined()

    // Populated PRS fields are disabled/locked
    expect(wrapper.find('input[placeholder="0041"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('input[placeholder="001"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('input[placeholder="e.g. Clinical diagnostics system"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('input[placeholder="e.g., Sysmex XN-1000 Hematology Analyzer"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('input[placeholder="e.g., Sysmex"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('input[placeholder="e.g., XN-1000"]').attributes('disabled')).toBeDefined()

    // Clicking Clear PRS resets and unlocks the row
    const clearBtn = wrapper.findAll('button').find(b => b.text().includes('Clear PRS'))
    expect(clearBtn).toBeDefined()
    await clearBtn!.trigger('click')
    expect(wrapper.emitted('clear-prs')?.[0]).toEqual([0])
    expect((wrapper.emitted('update:modelValue')![0][0] as EquipmentItem[])[0]).toEqual({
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
    })
  })

  it('shows remove buttons for multiple rows and removes the clicked row', async () => {
    const items: EquipmentItem[] = [
      { itemCode: 'ITM-0001', description: 'A', serialNo: 'SN-2026-0001', sbuNumber: 'SBU-001', equipmentName: 'Analyzer A', brand: 'Sysmex', model: 'XN-1000' },
      { itemCode: 'ITM-0002', description: 'B', serialNo: 'SN-2026-0002', sbuNumber: 'SBU-002', equipmentName: 'Analyzer B', brand: 'Roche', model: 'Cobas 6000' },
    ]
    const wrapper = mount(EquipmentItemsInput, {
      props: { modelValue: items },
    })

    const removeButtons = wrapper.findAll('button[aria-label^="Remove equipment row"]')
    expect(removeButtons).toHaveLength(2)

    await removeButtons[0].trigger('click')

    const emitted = wrapper.emitted('update:modelValue')
    expect(emitted).toBeTruthy()
    expect(emitted![0][0]).toEqual([items[1]])
    expect(wrapper.emitted('remove-row')?.[0]).toEqual([0])
  })
})
