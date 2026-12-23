/* Money and totals helpers for the Financial pages. Money is always integer minor units. */

/** "12.5" -> 1250. Returns null for anything that is not a plain non-negative amount with at most 2 decimals. */
export function toMinor(text) {
  const s = String(text ?? '').trim()
  if (!/^\d{1,10}(\.\d{1,2})?$/.test(s)) return null
  const [whole, frac = ''] = s.split('.')
  return Number(whole) * 100 + Number((frac + '00').slice(0, 2))
}

export function money(minor, currency) {
  const n = Number(minor) / 100
  try {
    return new Intl.NumberFormat('en-ZA', { style: 'currency', currency }).format(n)
  } catch {
    return `${currency} ${n.toFixed(2)}`
  }
}

/** Display-only estimate of a line (the server calculates the real figures). */
export function lineEstimateMinor(quantity, unitMinor) {
  const q = Number(quantity)
  if (!Number.isFinite(q) || unitMinor == null) return 0
  return Math.round(q * unitMinor)
}

export const statusLabel = { draft: 'Draft', sent: 'Sent', accepted: 'Accepted', declined: 'Declined' }

export function firstError(data) {
  if (data?.errors) { const v = Object.values(data.errors)[0]; return Array.isArray(v) ? v[0] : String(v) }
  return data?.message || 'Something went wrong.'
}

export const invoiceStatusLabel = {
  draft: 'Draft', approved: 'Approved', sent: 'Sent', part_paid: 'Part-paid', paid: 'Paid', overdue: 'Overdue', cancelled: 'Cancelled',
}

/** Which actions the invoice screen offers for a status (the server enforces the real rules). */
export function invoiceActions(status, paidMinor = 0) {
  return {
    approve: status === 'draft',
    send: status === 'approved',
    resend: ['sent', 'part_paid', 'overdue'].includes(status),
    cancel: ['draft', 'approved', 'sent', 'overdue'].includes(status) && paidMinor === 0,
    pdf: true,
  }
}
