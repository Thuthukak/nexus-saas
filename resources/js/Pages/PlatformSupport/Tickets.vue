<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import ThemeRoot from '../../shared/ThemeRoot.vue'

defineProps({ tickets: Array, priorities: Array })
const page = usePage()
const label = { new: 'New', in_progress: 'In Progress', pending: 'Pending', resolved: 'Resolved' }
const form = useForm({ subject: '', description: '', priority: 'medium' })
function submit() { form.post('/platform-support/tickets', { preserveScroll: true, onSuccess: () => form.reset() }) }
</script>

<template>
  <Head title="Platform support" />
  <ThemeRoot>
    <main class="wrap">
      <p><Link href="/dashboard">Back to {{ page.props.tenant?.name }}</Link></p>
      <h1>Platform support</h1>
      <p class="muted">Contact the platform team about your account, subscription or workspace. For your own customers' tickets use the Support module.</p>
      <p v-if="page.props.flash?.status" role="status" class="hint">{{ page.props.flash.status }}</p>

      <form class="card" @submit.prevent="submit">
        <div class="field">
          <label for="subject">Subject</label>
          <input id="subject" v-model="form.subject" maxlength="200" required>
          <span v-if="form.errors.subject" class="error" role="alert">{{ form.errors.subject }}</span>
        </div>
        <div class="field">
          <label for="desc">What do you need help with?</label>
          <textarea id="desc" v-model="form.description" rows="4" maxlength="5000" required />
          <span v-if="form.errors.description" class="error" role="alert">{{ form.errors.description }}</span>
        </div>
        <div class="field">
          <label for="prio">Priority</label>
          <select id="prio" v-model="form.priority"><option v-for="p in priorities" :key="p" :value="p">{{ p }}</option></select>
        </div>
        <button class="btn" type="submit" :disabled="form.processing">Send request</button>
      </form>

      <h2>Your requests</h2>
      <table class="table">
        <thead><tr><th>Ticket</th><th>Status</th><th>Updated</th></tr></thead>
        <tbody>
          <tr v-for="t in tickets" :key="t.id"><td>{{ t.number }} {{ t.subject }}</td><td>{{ label[t.status] }}</td><td>{{ String(t.updated_at).slice(0, 10) }}</td></tr>
          <tr v-if="!tickets.length"><td colspan="3" class="muted">No requests yet.</td></tr>
        </tbody>
      </table>
    </main>
  </ThemeRoot>
</template>
