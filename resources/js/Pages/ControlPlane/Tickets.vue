<script setup>
import { reactive } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import Layout from '../../Layouts/ControlPlaneLayout.vue'

const props = defineProps({ tickets: Object, filters: Object, can: Object })
const f = reactive({ q: props.filters?.q ?? '', status: props.filters?.status ?? '', priority: props.filters?.priority ?? '' })
const label = { new: 'New', in_progress: 'In Progress', pending: 'Pending', resolved: 'Resolved' }
const form = useForm({ tenant_id: props.filters?.tenant_id ?? '', subject: '', description: '', priority: 'medium' })

function search() {
  router.get('/tickets', { q: f.q || undefined, status: f.status || undefined, priority: f.priority || undefined }, { preserveState: true, replace: true })
}
function create() { form.post('/tickets', { onSuccess: () => form.reset('subject', 'description') }) }
</script>

<template>
  <Head title="Tickets" />
  <Layout>
    <h1>Support tickets</h1>
    <form class="row" @submit.prevent="search">
      <input v-model="f.q" type="search" placeholder="Number, subject or tenant" aria-label="Search tickets">
      <select v-model="f.status" aria-label="Status" @change="search">
        <option value="">Open (not resolved)</option>
        <option v-for="(l, k) in label" :key="k" :value="k">{{ l }}</option>
      </select>
      <select v-model="f.priority" aria-label="Priority" @change="search">
        <option value="">Any priority</option>
        <option>low</option><option>medium</option><option>high</option><option>critical</option>
      </select>
      <button class="btn" type="submit">Search</button>
    </form>
    <table class="table">
      <thead><tr><th>Ticket</th><th>Tenant</th><th>Priority</th><th>Status</th><th>Assigned</th><th>Updated</th></tr></thead>
      <tbody>
        <tr v-for="t in tickets.data" :key="t.id">
          <td><Link :href="`/tickets/${t.id}`">{{ t.number }}</Link> {{ t.subject }}</td>
          <td>{{ t.tenant_name }}</td><td>{{ t.priority }}</td><td>{{ label[t.status] }}</td>
          <td>{{ t.assignee ?? '-' }}</td><td>{{ String(t.updated_at).slice(0, 16) }}</td>
        </tr>
        <tr v-if="!tickets.data.length"><td colspan="6" class="muted">No tickets.</td></tr>
      </tbody>
    </table>
    <p class="row">
      <Link v-if="tickets.prev_page_url" :href="tickets.prev_page_url">Previous</Link>
      <span class="muted">Page {{ tickets.current_page }} of {{ tickets.last_page }}</span>
      <Link v-if="tickets.next_page_url" :href="tickets.next_page_url">Next</Link>
    </p>

    <form v-if="can.manage" class="card" @submit.prevent="create">
      <h2>New ticket for a tenant</h2>
      <div class="field">
        <label for="tenant">Tenant id</label>
        <input id="tenant" v-model="form.tenant_id" required placeholder="Copy from the tenant page URL">
        <span v-if="form.errors.tenant_id" class="error" role="alert">{{ form.errors.tenant_id }}</span>
      </div>
      <div class="field">
        <label for="subject">Subject</label>
        <input id="subject" v-model="form.subject" maxlength="200" required>
        <span v-if="form.errors.subject" class="error" role="alert">{{ form.errors.subject }}</span>
      </div>
      <div class="field">
        <label for="desc">Description</label>
        <textarea id="desc" v-model="form.description" rows="4" maxlength="5000" required />
        <span v-if="form.errors.description" class="error" role="alert">{{ form.errors.description }}</span>
      </div>
      <div class="field">
        <label for="prio">Priority</label>
        <select id="prio" v-model="form.priority"><option>low</option><option>medium</option><option>high</option><option>critical</option></select>
      </div>
      <button class="btn" type="submit" :disabled="form.processing">Create ticket</button>
    </form>
  </Layout>
</template>
