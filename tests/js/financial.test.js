import { describe, expect, it } from 'vitest'
import { firstError, lineEstimateMinor, money, toMinor } from '../../resources/js/shared/financial.js'

describe('toMinor', () => {
  it('converts plain amounts exactly', () => {
    expect(toMinor('12.5')).toBe(1250)
    expect(toMinor('0.07')).toBe(7)
    expect(toMinor('100')).toBe(10000)
    expect(toMinor(' 19.99 ')).toBe(1999)
  })
  it('rejects anything else', () => {
    for (const bad of ['', 'abc', '-1', '1.234', '1,5', '1e3', null]) expect(toMinor(bad)).toBeNull()
  })
})

describe('helpers', () => {
  it('formats money with the currency code', () => {
    expect(money(123456, 'ZAR')).toContain('1')
    expect(money(100, 'XXX9')).toContain('1.00')
  })
  it('estimates a line', () => {
    expect(lineEstimateMinor('2.5', 1000)).toBe(2500)
    expect(lineEstimateMinor('x', 1000)).toBe(0)
  })
  it('picks the first validation error, else the message', () => {
    expect(firstError({ errors: { a: ['bad a'] } })).toBe('bad a')
    expect(firstError({ message: 'nope' })).toBe('nope')
    expect(firstError(null)).toBe('Something went wrong.')
  })
})
