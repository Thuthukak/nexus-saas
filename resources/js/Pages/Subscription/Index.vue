<script setup>
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AppLayout from '../../Layouts/AppLayout.vue'
import { send } from '../../shared/http.js'
import { changeWarnings, money, percent, tone, usageText } from '../../shared/subscription.js'

defineOptions({ layout: AppLayout })
const props = defineProps({ subscription: Object, limits: Object, usage: Object, modules: Array, plans: Array })

const cycle = ref(props.subscription.billing_cycle)
const selected = ref(null)
const busy = ref(false)
const message = ref('')
const error = ref('')
const cur = props.subscription.currency

const statusText = { active: 'Active', past_due: 'Payment overdue', cancelled: 'Ended' }
const rows = computed(() => [
  { key: 'seats', label: 'Workspace users', used: props.usage.seats, limit: props.limits?.seats, fmt: (n) => String(n) },
  { key: 'tickets', label: 'Support tickets this month', used: props.usage.tickets, limit: props.limits?.tickets_per_month, fmt: (n) => String(n) },
  { key: 'volume', label: 'Payments processed this month', used: props.usage.volume_minor, limit: props.limits?.volume_per_month_minor, fmt: (n) => money(n, cur) },
].map((r) => ({ ...r, pct: percent(r.used, r.limit) })))

const canChange = computed(() => props.subscription.status === 'active' && props.subscription.tenant_status === 'active' && !props.subscription.pending)
const priceFor = (p) => p.prices[cycle.value]
const sameChoice = (p) => p.is_current && cycle.value === props.subscription.billing_cycle
const warnings = computed(() => (selected.value ? changeWarnings(selected.value) : []))
const blocked = computed(() => !!selected.value?.blocked_reason)

function choose(p) { selected.value = p; message.value = ''; error.value = '' }

async function confirm() {
  busy.value = true; message.value = ''; error.value = ''
  const { ok, status, data } = await send('POST', '/subscription/plan', { plan: selected.value.key, billing_cycle: cycle.value })
  busy.value = false
  if (!ok) { error.value = data?.message || (data?.errors && Object.values(data.errors)[0][0]) || 'Something went wrong.'; return }
  message.value = status === 202
    ? 'Your change has been sent to the billing provider. It takes effect as soon as they confirm it.'
    : 'Your plan has been updated.'
  selected.value = null
  router.reload()
}
</script>

<template>
  <Head title="Plan and usage" />
  <main class="wrap">
    <h1>Plan and usage</h1>

    <p v-if="subscription.tenant_status !== 'active'" class="error" role="alert">This workspace is not active, so plan changes are unavailable.</p>
    <p v-if="subscription.status === 'past_due'" class="error" role="alert">Your last payment failed. Please update your payment details with the billing provider to avoid suspension.</p>
    <p v-if="subscription.status === 'cancelled'" class="error" role="alert">Your subscription has ended. Please contact platform support to restart it.</p>
    <p v-if="subscription.pending" class="hint" role="status">
      A change to {{ subscription.pending.plan_name }} ({{ subscription.pending.billing_cycle }}) is waiting for confirmation from the billing provider.
    </p>
    <p v-if="message" class="hint" role="status">{{ message }}</p>

    <section class="card">
      <h2>{{ subscription.plan_name }} <span class="badge">{{ statusText[subscription.status] }}</span></h2>
      <p>
        {{ subscription.billing_cycle === 'annual' ? 'Billed yearly' : 'Billed monthly' }}:
        <strong>{{ subscription.is_starting_from ? 'from ' : '' }}{{ money(subscription.charge_minor, cur) }}</strong>
        <span v-if="subscription.current_period_end" class="muted"> · current period ends {{ String(subscription.current_period_end).slice(0, 10) }}</span>
      </p>
      <ul class="list" aria-label="Usage">
        <li v-for="r in rows" :key="r.key">
          <div>{{ r.label }}: <strong>{{ usageText(r.used, r.limit, r.fmt) }}</strong></div>
          <div v-if="r.pct !== null" class="bar" :data-tone="tone(r.pct)" role="progressbar" :aria-valuenow="r.pct" aria-valuemin="0" aria-valuemax="100" :aria-label="r.label">
            <span :style="{ width: r.pct + '%' }" />
          </div>
        </li>
      </ul>
      <p class="muted">Modules: {{ modules.join(', ') }}. Custom domain: {{ limits?.custom_domain ? 'included' : 'not included' }}.</p>
    </section>

    <h2>Plans</h2>
    <p class="row">
      <label><input v-model="cycle" type="radio" value="monthly" style="width:auto"> Monthly</label>
      <label><input v-model="cycle" type="radio" value="annual" style="width:auto"> Annual</label>
    </p>
    <div class="plans">
      <section v-for="p in plans" :key="p.key" class="card" :aria-current="p.is_current ? 'true' : undefined">
        <h3>{{ p.name }} <span v-if="p.is_current" class="badge">Current</span></h3>
        <p v-if="priceFor(p)"><strong>{{ priceFor(p).starting_from ? 'from ' : '' }}{{ money(priceFor(p).charge, cur) }}</strong> {{ cycle === 'annual' ? 'per year' : 'per month' }}</p>
        <ul class="list">
          <li>{{ p.limits?.seats === null ? 'Unlimited users' : `${p.limits?.seats} users` }}</li>
          <li>{{ p.limits?.tickets_per_month === null ? 'Unlimited support tickets' : `${p.limits?.tickets_per_month} support tickets a month` }}</li>
          <li>{{ p.limits?.volume_per_month_minor === null ? 'Unlimited payment volume' : `${money(p.limits?.volume_per_month_minor, cur)} payments a month` }}</li>
          <li>{{ p.limits?.custom_domain ? 'Custom domain' : 'Shared platform address' }}</li>
        </ul>
        <p v-if="p.blocked_reason && !p.is_current" class="hint">{{ p.blocked_reason }}</p>
        <button v-if="!sameChoice(p) && priceFor(p)" class="btn" type="button" :disabled="!canChange || busy" @click="choose(p)">
          {{ p.direction === 'upgrade' ? 'Upgrade' : p.direction === 'downgrade' ? 'Downgrade' : 'Switch billing' }}
        </button>
      </section>
    </div>

    <section v-if="selected" class="card" aria-live="polite">
      <h2>Change to {{ selected.name }} ({{ cycle }})?</h2>
      <ul v-if="warnings.length" class="list"><li v-for="w in warnings" :key="w">{{ w }}</li></ul>
      <p v-else class="hint">Nothing will be removed.</p>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
      <span class="row">
        <button class="btn" type="button" :disabled="busy || blocked" @click="confirm">Confirm change</button>
        <button class="btn ghost" type="button" :disabled="busy" @click="selected = null">Cancel</button>
      </span>
    </section>
    <p v-if="!selected && error" class="error" role="alert">{{ error }}</p>
  </main>
</template>

<style scoped>
.plans { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); }
.bar { height: 0.5rem; border-radius: 0.25rem; background: rgb(128 128 128 / 0.25); overflow: hidden; margin: 0.25rem 0 0.75rem; }
.bar span { display: block; height: 100%; background: currentColor; opacity: 0.7; }
.bar[data-tone='warn'] span { background: #b45309; opacity: 1; }
.bar[data-tone='full'] span { background: #b91c1c; opacity: 1; }
</style>
