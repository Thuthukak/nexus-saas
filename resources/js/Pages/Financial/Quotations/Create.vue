<script setup>
import { computed, reactive, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AppLayout from '../../../Layouts/AppLayout.vue'
import { send } from '../../../shared/http.js'
import { firstError, toMinor } from '../../../shared/financial.js'

defineOptions({ layout: AppLayout })
const props = defineProps({ taxes: Array })

const today = new Date().toISOString().slice(0, 10)
const form = reactive({
  customer_id: '', currency: 'ZAR', valid_until: '',
  lines: [{ description: '', quantity: '1', price: '' }],
  useDefaultTax: true, tax_ids: [],
})
const busy = ref(false)
const error = ref('')
const defaultTax = computed(() => props.taxes.find((t) => t.is_default))

const addLine = () => form.lines.push({ description: '', quantity: '1', price: '' })
const removeLine = (i) => form.lines.splice(i, 1)

async function save() {
  error.value = ''
  const lines = []
  for (const l of form.lines) {
    const minor = toMinor(l.price)
    if (minor === null) { error.value = 'Enter each unit price as an amount such as 125.50.'; return }
    lines.push({ description: l.description, quantity: l.quantity, unit_price_minor: minor })
  }
  const body = { customer_id: Number(form.customer_id), currency: form.currency, valid_until: form.valid_until, lines }
  if (!form.useDefaultTax) body.tax_ids = form.tax_ids

  busy.value = true
  const { ok, data } = await send('POST', '/financial/quotations', body)
  busy.value = false
  if (!ok) { error.value = firstError(data); return }
  router.visit(`/financial/quotations/${data.quotation_id}`)
}
</script>

<template>
  <Head title="New quotation" />
  <div class="wrap narrow">
    <h1>New quotation</h1>
    <form @submit.prevent="save">
      <div class="field"><label>Customer ID<input v-model="form.customer_id" inputmode="numeric" required /></label>
        <p class="hint">The number shown for the customer in your customer list.</p></div>
      <div class="field"><label>Currency<input v-model="form.currency" maxlength="3" required /></label></div>
      <div class="field"><label>Valid until<input type="date" v-model="form.valid_until" :min="today" required /></label></div>

      <h3>Line items</h3>
      <div v-for="(l, i) in form.lines" :key="i" class="row">
        <input v-model="l.description" placeholder="Description" maxlength="255" required />
        <input v-model="l.quantity" placeholder="Qty" inputmode="decimal" size="6" required />
        <input v-model="l.price" placeholder="Unit price" inputmode="decimal" size="10" required />
        <button v-if="form.lines.length > 1" type="button" class="btn" @click="removeLine(i)">Remove</button>
      </div>
      <button type="button" class="btn" @click="addLine">Add line</button>

      <h3>Tax</h3>
      <div class="field"><label><input type="checkbox" v-model="form.useDefaultTax" />
        Use the default rate<span v-if="defaultTax"> ({{ defaultTax.name }} {{ defaultTax.rate }}%)</span><span v-else> (none set: no tax)</span></label></div>
      <div v-if="!form.useDefaultTax" class="field">
        <label v-for="t in taxes" :key="t.tax_id"><input type="checkbox" :value="t.tax_id" v-model="form.tax_ids" /> {{ t.name }} {{ t.rate }}%{{ t.is_compound ? ' (compound)' : '' }}</label>
      </div>

      <p v-if="error" class="error">{{ error }}</p>
      <button class="btn" :disabled="busy">Create draft quotation</button>
    </form>
  </div>
</template>
