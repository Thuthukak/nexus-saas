<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AppLayout from '../../../Layouts/AppLayout.vue'
import { send } from '../../../shared/http.js'
import { firstError, invoiceActions, invoiceStatusLabel, money } from '../../../shared/financial.js'

defineOptions({ layout: AppLayout })
const props = defineProps({ invoice: Object })

const i = computed(() => props.invoice)
const actions = computed(() => invoiceActions(i.value.status, i.value.paid_total_minor))
const today = new Date().toISOString().slice(0, 10)
const dueDate = ref(i.value.due_date || '')
const busy = ref(false)
const error = ref('')
const notice = ref('')

async function act(action, body) {
  busy.value = true; error.value = ''; notice.value = ''
  const { ok, data } = await send('POST', `/financial/invoices/${i.value.invoice_id}/${action}`, body)
  busy.value = false
  if (!ok) { error.value = firstError(data); return }
  if (action === 'send') notice.value = 'The invoice has been emailed to the customer.'
  router.reload()
}
</script>

<template>
  <Head :title="i.reference" />
  <div class="wrap">
    <p><Link href="/financial/invoices">All invoices</Link></p>
    <h1>{{ i.reference }} <span class="badge">{{ invoiceStatusLabel[i.status] }}</span></h1>
    <dl class="dl">
      <dt>Customer</dt><dd>{{ i.customer_name || `#${i.customer_id}` }}</dd>
      <dt>Due date</dt><dd>{{ i.due_date || 'Not set' }}</dd>
      <dt v-if="i.quotation_id">From quotation</dt><dd v-if="i.quotation_id"><Link :href="`/financial/quotations/${i.quotation_id}`">Open</Link></dd>
    </dl>

    <table class="table">
      <thead><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead>
      <tbody>
        <tr v-for="(l, n) in i.lines" :key="n"><td>{{ l.description }}</td><td>{{ l.quantity }}</td>
          <td>{{ money(l.unit_price_minor, i.currency) }}</td><td>{{ money(l.net_minor, i.currency) }}</td></tr>
        <tr><td colspan="3">Subtotal</td><td>{{ money(i.subtotal_minor, i.currency) }}</td></tr>
        <tr v-for="(t, n) in i.taxes" :key="'t' + n"><td colspan="3">{{ t.name }} ({{ t.rate }}%)</td><td>{{ money(t.amount_minor, i.currency) }}</td></tr>
        <tr><td colspan="3"><strong>Total</strong></td><td><strong>{{ money(i.total_minor, i.currency) }}</strong></td></tr>
        <tr v-if="i.paid_total_minor"><td colspan="3">Paid</td><td>{{ money(i.paid_total_minor, i.currency) }}</td></tr>
        <tr v-if="i.paid_total_minor"><td colspan="3"><strong>Balance due</strong></td><td><strong>{{ money(i.total_minor - i.paid_total_minor, i.currency) }}</strong></td></tr>
      </tbody>
    </table>

    <p v-if="error" class="error">{{ error }}</p>
    <p v-if="notice" class="hint">{{ notice }}</p>

    <div v-if="actions.approve" class="field">
      <label>Due date<input type="date" v-model="dueDate" :min="today" /></label>
      <p v-if="!i.due_date" class="hint">Set a due date before approving.</p>
    </div>
    <div class="row">
      <button v-if="actions.approve" class="btn" :disabled="busy" @click="act('approve', dueDate ? { due_date: dueDate } : {})">Approve</button>
      <button v-if="actions.send" class="btn" :disabled="busy" @click="act('send')">Email to customer</button>
      <button v-if="actions.resend" class="btn" :disabled="busy" @click="act('send')">Email again</button>
      <a v-if="actions.pdf" class="btn" :href="`/financial/invoices/${i.invoice_id}/pdf`" target="_blank" rel="noopener">Download PDF</a>
      <button v-if="actions.cancel" class="btn" :disabled="busy" @click="act('cancel')">Cancel invoice</button>
    </div>
  </div>
</template>
