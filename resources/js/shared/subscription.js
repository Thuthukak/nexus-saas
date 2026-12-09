/** Pure helpers for the subscription screen. */

export function money(minor, currency) {
  if (minor === null || minor === undefined) return '-'
  return new Intl.NumberFormat('en', { style: 'currency', currency, maximumFractionDigits: minor % 100 === 0 ? 0 : 2 }).format(minor / 100)
}

/** Whole percent used, or null when the allowance is unlimited or the usage is unknown. */
export function percent(used, limit) {
  if (limit === null || limit === undefined || used === null || used === undefined) return null
  if (limit <= 0) return used > 0 ? 100 : 0
  return Math.min(100, Math.floor((used * 100) / limit))
}

export function tone(pct) {
  if (pct === null) return 'ok'
  if (pct >= 100) return 'full'
  if (pct >= 80) return 'warn'
  return 'ok'
}

/** "12 of 50", "12 (unlimited)", "not available" */
export function usageText(used, limit, format = (n) => String(n)) {
  if (used === null || used === undefined) return 'not available'
  if (limit === null || limit === undefined) return `${format(used)} (unlimited)`
  return `${format(used)} of ${format(limit)}`
}

/** What the tenant should be told before confirming a move to `plan`, in plain sentences. */
export function changeWarnings(plan) {
  const out = []
  if (plan.users_to_deactivate > 0) out.push(plan.blocked_reason)
  else if (plan.blocked_reason) out.push(plan.blocked_reason)
  if (plan.modules_lost?.length) out.push(`These modules will be switched off, with all their data kept: ${plan.modules_lost.join(', ')}.`)
  if (plan.loses_custom_domain) out.push('Your custom domain will stop routing. Your platform address keeps working and the domain record is kept.')
  return out
}
