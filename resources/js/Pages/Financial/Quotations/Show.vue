<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AppLayout from '../../../Layouts/AppLayout.vue'
import { send } from '../../../shared/http.js'
import { firstError, money, statusLabel } from '../../../shared/financial.js'

defineOptions({ layout: AppLayout })
const props = defineProps({ quotation: Object, can: Object })

const q = computed(() => props.quotation)
const busy = ref(false)
const error = ref('')

const canSend = computed(() => props.can.create && q.value.status === 'draft')
const canDecide = computed(() => props.can.create && q.value.status === 'sent')
const canConvert = computed(() => props.can.convert && q.value.status === 'accepted' && !q.value.converted_invoice_id)

async function act(action) {
  busy.value = true; error.value = ''
  const { ok, data } = await send('POST', `/financial/quotations/${q.value.quotation_id}/${action}`)
  busy.value = false
  if (!ok) { error.value = firstError(data); return }
  if (action === 'convert') { router.reload(); return }
  router.reload()
}
</script>

<template>
  <Head :title="q.reference" />
  <div class="wrap">
    <p><Link href="/financial/quotations">All quotations</Link></p>
    <h1>{{ q.reference }} <span class="badge">{{ statusLabel[q.status] }}</span></h1>
    <dl class="dl">
      <dt>Customer</dt><dd>{{ q.customer_name || `#${q.customer_id}` }}</dd>
      <dt>Valid until</dt><dd>{{ q.valid_until }}<span v-if="q.expired" class="muted"> (expired)</span></dd>
    </dl>

    <table class="table">
      <thead><tr><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead>
      <tbody>
        <tr v-for="(l, i) in q.lines" :key="i"><td>{{ l.description }}</td><td>{{ l.quantity }}</td>
          <td>{{ money(l.unit_price_minor, q.currency) }}</td><td>{{ money(l.net_minor, q.currency) }}</td></tr>
        <tr><td colspan="3">Subtotal</td><td>{{ money(q.subtotal_minor, q.currency) }}</td></tr>
        <tr v-for="(t, i) in q.taxes" :key="'t' + i"><td colspan="3">{{ t.name }} ({{ t.rate }}%)</td><td>{{ money(t.amount_minor, q.currency) }}</td></tr>
        <tr><td colspan="3"><strong>Total</strong></td><td><strong>{{ money(q.total_minor, q.currency) }}</strong></td></tr>
      </tbody>
    </table>

    <p v-if="error" class="error">{{ error }}</p>
    <p v-if="q.converted_invoice_id" class="hint">Converted to a draft invoice.</p>
    <div class="row">
      <button v-if="canSend" class="btn" :disabled="busy" @click="act('send')">Mark as sent</button>
      <button v-if="canDecide" class="btn" :disabled="busy" @click="act('accept')">Customer accepted</button>
      <button v-if="canDecide" class="btn" :disabled="busy" @click="act('decline')">Customer declined</button>
      <button v-if="canConvert" class="btn" :disabled="busy" @click="act('convert')">Convert to invoice</button>
    </div>
  </div>
</template>
