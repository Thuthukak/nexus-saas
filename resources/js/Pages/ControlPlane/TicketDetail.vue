<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import Layout from '../../Layouts/ControlPlaneLayout.vue'

const props = defineProps({ ticket: Object, entries: Array, tenant: Object, subscription: Object, next_statuses: Array, can: Object })
const label = { new: 'New', in_progress: 'In Progress', pending: 'Pending', resolved: 'Resolved' }
const note = useForm({ status: '', note: '' })
const reply = useForm({ body: '', internal: true })

function move(status) {
  note.status = status
  note.post(`/tickets/${props.ticket.id}/status`, { preserveScroll: true, onSuccess: () => note.reset() })
}
function send() { reply.post(`/tickets/${props.ticket.id}/comments`, { preserveScroll: true, onSuccess: () => reply.reset('body') }) }
function assign() { router.post(`/tickets/${props.ticket.id}/assign-to-me`, {}, { preserveScroll: true }) }
</script>

<template>
  <Head :title="ticket.number" />
  <Layout>
    <p><Link href="/tickets">All tickets</Link></p>
    <h1>{{ ticket.number }}: {{ ticket.subject }}</h1>
    <dl class="dl">
      <dt>Status</dt><dd>{{ label[ticket.status] }}</dd>
      <dt>Priority</dt><dd>{{ ticket.priority }}</dd>
      <dt>Assigned</dt><dd>{{ ticket.assignee ?? 'Nobody' }} <button v-if="can.manage" class="btn" type="button" @click="assign">Assign to me</button></dd>
      <dt>Tenant</dt><dd><Link :href="`/tenants/${tenant.id}`">{{ tenant.name }}</Link> ({{ tenant.subdomain }}), registry status <strong>{{ tenant.status }}</strong></dd>
      <dt>Subscription</dt>
      <dd v-if="subscription">{{ subscription.plan_name }} ({{ subscription.billing_cycle }}, {{ subscription.currency }}), <strong>{{ subscription.status }}</strong><span v-if="subscription.past_due_since"> since {{ String(subscription.past_due_since).slice(0, 10) }}</span></dd>
      <dd v-else>None</dd>
    </dl>
    <p class="card">{{ ticket.description }}</p>

    <h2>Activity</h2>
    <ul class="list">
      <li v-for="e in entries" :key="e.id">
        <template v-if="e.kind === 'status'"><span class="muted">{{ String(e.created_at).slice(0, 16) }} · {{ e.operator_name ?? 'System' }} moved {{ label[e.from_status] }} to {{ label[e.to_status] }}</span><span v-if="e.body">: {{ e.body }}</span></template>
        <template v-else>
          <span class="muted">{{ String(e.created_at).slice(0, 16) }} · {{ e.author === 'tenant' ? 'Tenant' : e.operator_name }}</span>
          <span v-if="e.is_internal" class="badge">Internal note</span>
          <div>{{ e.body }}</div>
        </template>
      </li>
    </ul>

    <template v-if="can.manage">
      <form class="card" @submit.prevent="send">
        <h2>Add a comment</h2>
        <div class="field"><textarea v-model="reply.body" rows="3" maxlength="5000" aria-label="Comment" required /><span v-if="reply.errors.body" class="error" role="alert">{{ reply.errors.body }}</span></div>
        <div class="field"><label><input v-model="reply.internal" type="checkbox" style="width:auto"> Internal note (not shown to the tenant)</label></div>
        <button class="btn" type="submit" :disabled="reply.processing || !reply.body.trim()">{{ reply.internal ? 'Add note' : 'Reply to tenant' }}</button>
      </form>

      <div v-if="next_statuses.length" class="card">
        <h2>Change status</h2>
        <p class="hint">The tenant's administrators are emailed. The note below is included in that email.</p>
        <div class="field"><textarea v-model="note.note" rows="2" maxlength="2000" aria-label="Note to the tenant" /></div>
        <span class="row"><button v-for="s in next_statuses" :key="s" class="btn" type="button" :disabled="note.processing" @click="move(s)">{{ label[s] }}</button></span>
      </div>
    </template>
  </Layout>
</template>
