import { describe, expect, it } from 'vitest'
import { GlobalWorkerOptions } from 'vue-pdf-embed/dist/index.essential.mjs'
import VuePdfEmbed from '../pdfViewer'

describe('pdfViewer', () => {
  it('configures a non-data workerSrc URL for strict CSP', () => {
    expect(VuePdfEmbed).toBeTruthy()
    expect(GlobalWorkerOptions.workerSrc).toBeTruthy()
    expect(GlobalWorkerOptions.workerSrc.startsWith('data:')).toBe(false)
  })
})
