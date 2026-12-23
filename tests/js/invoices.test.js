import { describe, expect, it } from 'vitest'
import { invoiceActions } from '../../resources/js/shared/financial.js'

describe('invoiceActions', () => {
  it('offers approve and cancel on a draft', () => {
    const a = invoiceActions('draft')
    expect(a.approve).toBe(true); expect(a.cancel).toBe(true); expect(a.send).toBe(false)
  })
  it('offers send on an approved invoice', () => {
    expect(invoiceActions('approved').send).toBe(true)
  })
  it('offers email-again but not cancel once payments exist', () => {
    const a = invoiceActions('part_paid', 5000)
    expect(a.resend).toBe(true); expect(a.cancel).toBe(false)
  })
  it('offers nothing to change on paid or cancelled', () => {
    for (const s of ['paid', 'cancelled']) {
      const a = invoiceActions(s, s === 'paid' ? 100 : 0)
      expect(a.approve || a.send || a.resend || a.cancel).toBe(false)
    }
  })
})
