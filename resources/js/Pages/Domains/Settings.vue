<script setup>
import { ref } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import ThemeRoot from '../../shared/ThemeRoot.vue'

const props = defineProps({ domain: Object, entitled: Boolean })
const page = usePage()
const state = ref(props.domain)
const input = ref('')
const busy = ref(false)
const error = ref('')
const checks = ref(null)

function xsrf() {
  const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)
  return m ? decodeURIComponent(m[1]) : ''
}

async function call(method, path, body) {
  busy.value = true
  error.value = ''
  try {
    const res = await fetch(`/tenants/${page.props.tenant.id}/domain${path}`, {
      method,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() },
      body: body ? JSON.stringify(body) : undefined,
      credentials: 'same-origin',
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) { error.value = data.message || (data.errors && Object.values(data.errors)[0][0]) || 'Something went wrong.'; return null }
    return data
  } catch {
    error.value = 'Could not reach the server.'
    return null
  } finally {
    busy.value = false
  }
}

async function request() {
  const d = await call('POST', '', { custom_domain: input.value })
  if (d) { state.value = d; checks.value = null }
}
async function verify() {
  const d = await call('POST', '/verify')
  if (d) { checks.value = d.checks; state.value = d }
}
async function remove() {
  if (!confirm('Remove this custom domain? Your platform address keeps working.')) return
  const d = await call('DELETE', '')
  if (d) { state.value = null; checks.value = null; input.value = '' }
}
</script>

<template>
  <Head title="Custom domain" />
  <ThemeRoot>
    <main class="wrap">
      <p><Link href="/dashboard">Back to {{ page.props.tenant?.name }}</Link></p>
      <h1>Custom domain</h1>
      <p class="muted">Use your own address, such as app.yourcompany.co.za. Your platform address always keeps working.</p>

      <p v-if="!entitled && !state" class="card">Custom domains are included in the Enterprise plan. Upgrade to map your own domain.</p>

      <form v-else-if="!state" class="card" @submit.prevent="request">
        <div class="field">
          <label for="d">Domain</label>
          <input id="d" v-model="input" placeholder="app.yourcompany.co.za" autocomplete="off" required>
          <span class="hint">Use a subdomain such as app. or portal. (a bare domain cannot use a CNAME record).</span>
        </div>
        <button class="btn" type="submit" :disabled="busy">Continue</button>
      </form>

      <section v-else class="card">
        <h2>{{ state.custom_domain }}</h2>
        <p>Status:
          <strong>{{ { pending: 'Waiting for DNS', verified: 'DNS verified, certificate pending', active: 'Active' }[state.verification_status] }}</strong>
        </p>
        <template v-if="state.verification_status === 'pending'">
          <p>Create these two records at your DNS provider, then press Check now. DNS changes can take a while to appear.</p>
          <table class="table">
            <thead><tr><th>Type</th><th>Name</th><th>Value</th></tr></thead>
            <tbody><tr v-for="r in state.records" :key="r.type"><td>{{ r.type }}</td><td class="addr">{{ r.host }}</td><td class="addr">{{ r.value }}</td></tr></tbody>
          </table>
          <ul v-if="checks" class="list">
            <li>CNAME record: {{ checks.cname ? 'found' : 'not found yet' }}</li>
            <li>TXT record: {{ checks.txt ? 'found' : 'not found yet' }}</li>
          </ul>
        </template>
        <p v-if="state.verification_status === 'verified'" class="hint">We are issuing the certificate. This is retried automatically every few minutes.</p>
        <span class="row">
          <button v-if="state.verification_status !== 'active'" class="btn" type="button" :disabled="busy" @click="verify">Check now</button>
          <button class="btn" type="button" :disabled="busy" @click="remove">Remove</button>
        </span>
      </section>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
    </main>
  </ThemeRoot>
</template>
