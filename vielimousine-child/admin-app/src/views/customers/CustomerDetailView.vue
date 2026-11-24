<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import Button from 'primevue/button';
import Card from 'primevue/card';
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import ProgressSpinner from 'primevue/progressspinner';
import StatusTag from '@/components/StatusTag.vue';
import PageHeader from '@/components/PageHeader.vue';
import { customersApi } from '@/api/customers.api';
import { ordersApi } from '@/api/orders.api';
import { useUIStore } from '@/stores/ui.store';
import { useNotify } from '@/composables/useNotify';
import { formatVND, formatDate } from '@/composables/useFormat';
import type { CustomerListItem } from '@/types/customer';
import type { Order } from '@/types/order';

const route = useRoute();
const ui = useUIStore();
const notify = useNotify();

const customer = ref<CustomerListItem | null>(null);
const orders = ref<Order[]>([]);
const loading = ref(true);
const loadError = ref(false);
const ordersError = ref(false);

const id = computed(() => Number(route.params.id));

async function load() {
  loading.value = true;
  loadError.value = false;
  ordersError.value = false;
  if (!id.value || Number.isNaN(id.value)) {
    customer.value = null;
    orders.value = [];
    loadError.value = true;
    loading.value = false;
    return;
  }
  try {
    const cResp = await customersApi.get(id.value);
    customer.value = cResp.data;
    ui.setBreadcrumb([
      { label: 'Khách hàng', to: '/customers' },
      { label: cResp.data.name },
    ]);
  } catch (e) {
    customer.value = null;
    orders.value = [];
    loadError.value = true;
    notify.apiError(e, 'Không tải được khách hàng');
    loading.value = false;
    return;
  }

  try {
    const oResp = await ordersApi.list({ customer_id: id.value, per_page: 50, sort: 'created_at', order: 'desc' });
    orders.value = oResp.data;
  } catch (e) {
    orders.value = [];
    ordersError.value = true;
    notify.apiError(e, 'Không tải được lịch sử đơn hàng');
  } finally {
    loading.value = false;
  }
}

onMounted(load);
watch(id, load);
</script>

<template>
  <div v-if="loading" class="loading"><ProgressSpinner /></div>
  <div v-else-if="customer">
    <PageHeader :title="customer.name" subtitle="Hồ sơ khách hàng" icon="pi pi-user" />

    <Card class="info-card">
      <template #content>
        <div class="kv-grid">
          <div class="kv"><span>SĐT:</span> <strong>{{ customer.phone }}</strong></div>
          <div class="kv"><span>Email:</span> <strong>{{ customer.email ?? '—' }}</strong></div>
          <div class="kv"><span>Số đơn:</span> <strong>{{ customer.booking_count }}</strong></div>
          <div v-if="customer.vat_company_name" class="kv">
            <span>Công ty VAT:</span> <strong>{{ customer.vat_company_name }}</strong>
          </div>
          <div v-if="customer.vat_tax_code" class="kv">
            <span>MST:</span> <strong>{{ customer.vat_tax_code }}</strong>
          </div>
        </div>
      </template>
    </Card>

    <h3 class="section-title">Lịch sử đơn hàng</h3>
    <p v-if="ordersError" class="orders-error" role="alert">Không tải được danh sách đơn hàng của khách này.</p>
    <DataTable :value="orders" data-key="id" :empty-message="'Chưa có đơn'">
      <Column field="code" header="Mã">
        <template #body="{ data }">
          <RouterLink
            v-if="data.status === 'draft'"
            :to="{ path: '/orders/new', query: { draft: String(data.id) } }"
          >{{ data.code || `Nháp #${data.id}` }}</RouterLink>
          <RouterLink v-else :to="`/orders/${data.id}`">{{ data.code || `#${data.id}` }}</RouterLink>
        </template>
      </Column>
      <Column field="checkin" header="Check-in">
        <template #body="{ data }">{{ formatDate(data.checkin) }}</template>
      </Column>
      <Column field="total" header="Tổng">
        <template #body="{ data }">{{ formatVND(data.total) }}</template>
      </Column>
      <Column field="payment_status" header="Thanh toán">
        <template #body="{ data }"><StatusTag :value="data.payment_status" kind="payment" /></template>
      </Column>
      <Column field="status" header="Trạng thái">
        <template #body="{ data }"><StatusTag :value="data.status" /></template>
      </Column>
      <Column field="created_at" header="Tạo lúc">
        <template #body="{ data }">{{ formatDate(data.created_at) }}</template>
      </Column>
    </DataTable>
  </div>
  <div v-else class="error-state" role="alert">
    <p class="error-message">Không tải được hồ sơ khách hàng.</p>
    <div class="error-actions">
      <Button label="Thử lại" icon="pi pi-refresh" @click="load" />
      <RouterLink to="/customers" class="back-link">Về danh sách khách hàng</RouterLink>
    </div>
  </div>
</template>

<style scoped>
.loading { display: grid; place-items: center; min-height: 60vh; }
.error-state { display: grid; place-items: center; min-height: 40vh; gap: 0.75rem; text-align: center; }
.error-message, .orders-error { color: var(--p-red-600); font-weight: 500; margin: 0 0 0.75rem; }
.error-actions { display: flex; gap: 0.5rem; align-items: center; }
.back-link { display: inline-flex; align-items: center; padding: 0.45rem 0.9rem; border-radius: 0.375rem; border: 1px solid var(--p-surface-300); color: var(--p-text-color); text-decoration: none; font-size: 0.9rem; }
.info-card { margin-bottom: 1.5rem; }
.kv-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0.75rem 1.5rem; }
.kv { display: flex; gap: 0.5rem; font-size: 0.95rem; }
.kv span { color: var(--p-text-muted-color); }
.section-title { margin: 1.5rem 0 1rem; font-size: 1.1rem; font-weight: 500; }
</style>
