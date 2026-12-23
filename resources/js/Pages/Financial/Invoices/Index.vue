<script setup>
import { Head, Link } from '@inertiajs/vue3'
import AppLayout from '../../../Layouts/AppLayout.vue'
import { invoiceStatusLabel, money } from '../../../shared/financial.js'

defineOptions({ layout: AppLayout })
defineProps({ invoices: Array })
</script>

<template>
  <Head title="Invoices" />
  <div class="wrap">
    <div class="row">
      <h1>Invoices</h1>
      <Link href="/financial/invoices/create" class="btn">New invoice</Link>
    </div>
    <table class="table" v-if="invoices.length">
      <thead><tr><th>Reference</th><th>Customer</th><th>Status</th><th>Due</th><th>Total</th><th>Paid</th></tr></thead>
      <tbody>
        <tr v-for="i in invoices" :key="i.invoice_id">
          <td><Link :href="`/financial/invoices/${i.invoice_id}`">{{ i.reference }}</Link></td>
          <td>{{ i.customer_name || `#${i.customer_id}` }}</td>
          <td><span class="badge">{{ invoiceStatusLabel[i.status] }}</span></td>
          <td>{{ i.due_date || '-' }}</td>
          <td>{{ money(i.total_minor, i.currency) }}</td>
          <td>{{ money(i.paid_total_minor, i.currency) }}</td>
        </tr>
      </tbody>
    </table>
    <p v-else class="muted">No invoices yet. Create one, or convert an accepted quotation.</p>
  </div>
</template>
