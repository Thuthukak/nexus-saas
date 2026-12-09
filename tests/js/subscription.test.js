import { describe, expect, it } from 'vitest'
import { changeWarnings, money, percent, tone, usageText } from '../../resources/js/shared/subscription.js'

describe('subscription helpers', () => {
  it('formats minor units as currency', () => {
    expect(money(69900, 'ZAR')).toContain('699')
    expect(money(1550, 'USD')).toContain('15.50')
    expect(money(null, 'USD')).toBe('-')
  })

  it('computes percent used, treating a missing limit as unlimited', () => {
    expect(percent(1, 2)).toBe(50)
    expect(percent(3, 2)).toBe(100)
    expect(percent(0, 0)).toBe(0)
    expect(percent(1, 0)).toBe(100)
    expect(percent(5, null)).toBeNull()
    expect(percent(null, 5)).toBeNull()
  })

  it('picks a tone at 80% and 100%', () => {
    expect([tone(null), tone(79), tone(80), tone(99), tone(100)]).toEqual(['ok', 'ok', 'warn', 'warn', 'full'])
  })

  it('describes usage in words', () => {
    expect(usageText(3, 10)).toBe('3 of 10')
    expect(usageText(3, null)).toBe('3 (unlimited)')
    expect(usageText(null, 10)).toBe('not available')
    expect(usageText(5000, 10000, (n) => `R${n / 100}`)).toBe('R50 of R100')
  })

  it('lists what a change will do before the tenant confirms', () => {
    expect(changeWarnings({ blocked_reason: null, users_to_deactivate: 0, modules_lost: [], loses_custom_domain: false })).toEqual([])
    const w = changeWarnings({ blocked_reason: null, users_to_deactivate: 0, modules_lost: ['Support'], loses_custom_domain: true })
    expect(w).toHaveLength(2)
    expect(w[0]).toContain('Support')
    expect(w[0]).toContain('data kept')
    expect(w[1]).toContain('platform address keeps working')
    expect(changeWarnings({ blocked_reason: 'Deactivate 1 user', users_to_deactivate: 1, modules_lost: [], loses_custom_domain: false })).toEqual(['Deactivate 1 user'])
  })
})
