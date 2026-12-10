<script setup>
import { reactive, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AppLayout from '../../Layouts/AppLayout.vue'
import { send } from '../../shared/http.js'

defineOptions({ layout: AppLayout })
const props = defineProps({ taxes: Array, gateways: Array })

const GATEWAYS = [{ key: 'paystack', label: 'Paystack' }, { key: 'paysharp', label: 'Paysharp' }]
const blank = () => ({ id: null, name: '', rate: '', is_compound: false, is_default: false })
const form = reactive(blank())
const taxError = ref('')
const taxBusy = ref(false)

const gw = reactive({ gateway: 'paystack', api_key: '', api_secret: '', is_enabled: true })
const gwError = ref('')
const gwMessage = ref('')
const gwBusy = ref(false)

const gatewayRow = (key) => props.gateways.find((g) => g.gateway === key)
const firstError = (d) => d?.message === 'Validation failed' && d.errors ? Object.values(d.errors)[0][0] : (d?.message || 'Something went wrong.')

function edit(t) { Object.assign(form, { id: t.tax_id, name: t.name, rate: t.rate, is_compound: t.is_compound, is_default: t.is_default }) }
function reset() { Object.assign(form, blank()); taxError.value = '' }

async function saveTax() {
  taxBusy.value = true; taxError.value = ''
  const body = { name: form.name, rate: form.rate, is_compound: form.is_compound, is_default: form.is_default }
  const { ok, data } = await send(form.id ? 'PUT' : 'POST', form.id ? `/financial/taxes/${form.id}` : '/financial/taxes', body)
  taxBusy.value = false
  if (!ok) { taxError.value = firstError(data); return }
  reset(); router.reload({ only: ['taxes'] })
}

async function removeTax(t) {
  if (!confirm(`Delete ${t.name}? Existing quotations and invoices keep the rate they were created with.`)) return
  const { ok, data } = await send('DELETE', `/financial/taxes/${t.tax_id}`)
  if (!ok) { taxError.value = firstError(data); return }
  router.reload({ only: ['taxes'] })
}

async function saveGateway() {
  gwBusy.value = true; gwError.value = ''; gwMessage.value = ''
  const { ok, data } = await send('POST', '/financial/payment-gateways', { ...gw })
  gwBusy.value = false
  if (!ok) { gwError.value = firstError(data); return }
  gw.api_key = ''; gw.api_secret = ''   // never keep secrets in the page after saving
  gwMessage.value = data.is_enabled ? 'Gateway enabled.' : 'Gateway saved but not enabled.'
  router.reload({ only: ['gateways'] })
}
</script>

<template>
  <Head title="Financial settings" />
  <div class="wrap">
    <h1>Financial settings</h1>

    <section class="card">
      <h2>Tax rates</h2>
      <table class="table" v-if="taxes.length">
        <thead><tr><th>Name</th><th>Rate</th><th>Type</th><th></th><th></th></tr></thead>
        <tbody>
          <tr v-for="t in taxes" :key="t.tax_id">
            <td>{{ t.name }} <span v-if="t.is_default" class="badge">Default</span></td>
            <td>{{ t.rate }}%</td>
            <td>{{ t.is_compound ? 'Compound' : 'Simple' }}</td>
            <td><button class="btn" @click="edit(t)">Edit</button></td>
            <td><button class="btn" @click="removeTax(t)">Delete</button></td>
          </tr>
        </tbody>
      </table>
      <p v-else class="muted">No tax rates yet.</p>

      <form @submit.prevent="saveTax">
        <h3>{{ form.id ? 'Edit tax rate' : 'Add a tax rate' }}</h3>
        <div class="field"><label>Name<input v-model="form.name" maxlength="100" required /></label></div>
        <div class="field"><label>Rate (%)<input v-model="form.rate" inputmode="decimal" required /></label></div>
        <div class="field"><label><input type="checkbox" v-model="form.is_compound" /> Compound (applied on top of the other taxes)</label></div>
        <div class="field"><label><input type="checkbox" v-model="form.is_default" /> Default for new quotations and invoices</label></div>
        <p v-if="taxError" class="error">{{ taxError }}</p>
        <button class="btn" :disabled="taxBusy">{{ form.id ? 'Save changes' : 'Add tax rate' }}</button>
        <button v-if="form.id" type="button" class="btn" @click="reset">Cancel</button>
      </form>
    </section>

    <section class="card">
      <h2>Payment gateways</h2>
      <ul class="list">
        <li v-for="g in GATEWAYS" :key="g.key">
          <strong>{{ g.label }}</strong>
          <template v-if="gatewayRow(g.key)">
            <span class="badge">{{ gatewayRow(g.key).is_enabled ? 'Enabled' : 'Not enabled' }}</span>
            <span class="muted"> Secret {{ gatewayRow(g.key).key_hint }}</span>
          </template>
          <span v-else class="muted"> Not configured</span>
        </li>
      </ul>

      <form @submit.prevent="saveGateway" autocomplete="off">
        <h3>Add or replace credentials</h3>
        <div class="field"><label>Gateway
          <select v-model="gw.gateway"><option v-for="g in GATEWAYS" :key="g.key" :value="g.key">{{ g.label }}</option></select></label></div>
        <div class="field"><label>API key<input v-model="gw.api_key" autocomplete="off" required /></label></div>
        <div class="field"><label>API secret<input v-model="gw.api_secret" type="password" autocomplete="new-password" required /></label>
          <p class="hint">Stored encrypted. It is never shown again.</p></div>
        <div class="field"><label><input type="checkbox" v-model="gw.is_enabled" /> Enable (the gateway checks the credentials first)</label></div>
        <p v-if="gwError" class="error">{{ gwError }}</p>
        <p v-if="gwMessage" class="hint">{{ gwMessage }}</p>
        <button class="btn" :disabled="gwBusy">Save gateway</button>
      </form>
    </section>
  </div>
</template>
