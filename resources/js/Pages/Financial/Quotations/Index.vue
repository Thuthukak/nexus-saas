<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AppLayout from '../../../Layouts/AppLayout.vue'
import { money, statusLabel } from '../../../shared/financial.js'

defineOptions({ layout: AppLayout })
defineProps({ quotations: Array, can: Object })
</script>

<template>
  <Head title="Quotations" />
  <div class="wrap">
    <div class="row">
      <h1>Quotations</h1>
      <Link v-if="can.create" href="/financial/quotations/create" class="btn">New quotation</Link>
    </div>
    <table class="table" v-if="quotations.length">
      <thead><tr><th>Reference</th><th>Customer</th><th>Status</th><th>Valid until</th><th>Total</th></tr></thead>
      <tbody>
        <tr v-for="q in quotations" :key="q.quotation_id">
          <td><Link :href="`/financial/quotations/${q.quotation_id}`">{{ q.reference }}</Link></td>
          <td>{{ q.customer_name || `#${q.customer_id}` }}</td>
          <td><span class="badge">{{ statusLabel[q.status] }}</span><span v-if="q.expired" class="muted"> expired</span></td>
          <td>{{ q.valid_until }}</td>
          <td>{{ money(q.total_minor, q.currency) }}</td>
        </tr>
      </tbody>
    </table>
    <p v-else class="muted">No quotations yet.</p>
  </div>
</template>
