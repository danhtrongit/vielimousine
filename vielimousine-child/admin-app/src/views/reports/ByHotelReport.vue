<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import Card from 'primevue/card';
import Chart from 'primevue/chart';
import DataTable from 'primevue/datatable';
import Column from 'primevue/column';
import Button from 'primevue/button';
import ProgressSpinner from 'primevue/progressspinner';
import { useCsvExport } from '@/composables/useCsvExport';
import { useCostVisibility } from '@/composables/useCostVisibility';
import { formatVND, ymdLocal } from '@/composables/useFormat';
import { useNotify } from '@/composables/useNotify';
import { reportsApi, type ByHotelRow } from '@/api/reports.api';

const props = defineProps<{
  dateFrom: string;
  dateTo: string;
  hotelIds: number[];
  salesUserIds: number[];
  sources: string[];
}>();

const csv = useCsvExport();
const notify = useNotify();
const { canViewCost } = useCostVisibility();

const rows = ref<ByHotelRow[]>([]);
const loading = ref(false);

async function fetchData() {
  loading.value = true;
  try {
    const resp = await reportsApi.byHotel({
      date_from: props.dateFrom,
      date_to: props.dateTo,
      hotel_ids: props.hotelIds.length > 0 ? props.hotelIds : undefined,
      sales_user_ids: props.salesUserIds.length > 0 ? props.salesUserIds : undefined,
      sources: props.sources.length > 0 ? props.sources : undefined,
    });
    rows.value = resp.data;
  } catch (e) {
    notify.apiError(e, 'Không tải được báo cáo theo khách sạn');
  } finally {
    loading.value = false;
  }
}

onMounted(fetchData);
watch(() => [props.dateFrom, props.dateTo, props.hotelIds, props.salesUserIds, props.sources], fetchData, { deep: true });

const chartData = computed(() => {
  const top = rows.value.slice(0, 10);
  const datasets = [
    {
      label: 'Doanh thu',
      data: top.map((r) => r.revenue),
      backgroundColor: '#00a651',
    },
    ...(canViewCost.value
      ? [{
          label: 'Lợi nhuận',
          data: top.map((r) => r.profit),
          backgroundColor: '#3b82f6',
        }]
      : []),
  ];
  return {
    labels: top.map((r) => r.hotel_name),
    datasets,
  };
});

const chartOptions = {
  responsive: true,
  maintainAspectRatio: false,
  indexAxis: 'y' as const,
  plugins: { legend: { display: true } },
};

function exportCsv() {
  try {
    const withCost = canViewCost.value;
    csv.downloadCsv(
      `vie-by-hotel-${ymdLocal(new Date())}.csv`,
      withCost
        ? ['Khách sạn', 'Số đơn', 'Doanh thu', 'Giá vốn', 'Lợi nhuận']
        : ['Khách sạn', 'Số đơn', 'Doanh thu'],
      rows.value.map((r) =>
        withCost
          ? [r.hotel_name, r.orders, r.revenue, r.cost, r.profit]
          : [r.hotel_name, r.orders, r.revenue],
      ),
    );
    notify.success('Đã xuất CSV');
  } catch (e) {
    notify.apiError(e, 'Không xuất được CSV');
  }
}
</script>

<template>
  <div class="report">
    <div class="actions">
      <Button label="Xuất CSV" icon="pi pi-download" outlined @click="exportCsv" :disabled="rows.length === 0" />
    </div>

    <div v-if="loading" class="loading"><ProgressSpinner style="width: 32px; height: 32px" /></div>

    <Card v-else>
      <template #title>{{ canViewCost ? 'Top 10 doanh thu / lợi nhuận theo khách sạn' : 'Top 10 doanh thu theo khách sạn' }}</template>
      <template #content>
        <div class="chart-wrap"><Chart type="bar" :data="chartData" :options="chartOptions" /></div>
      </template>
    </Card>

    <Card v-if="!loading">
      <template #title>Chi tiết</template>
      <template #content>
        <DataTable :value="rows" :empty-message="'Không có dữ liệu'">
          <Column field="hotel_name" header="Khách sạn" />
          <Column field="orders" header="Số đơn" sortable />
          <Column field="revenue" header="Doanh thu" sortable>
            <template #body="{ data }">{{ formatVND(data.revenue) }}</template>
          </Column>
          <Column v-if="canViewCost" field="cost" header="Giá vốn">
            <template #body="{ data }">{{ formatVND(data.cost) }}</template>
          </Column>
          <Column v-if="canViewCost" field="profit" header="Lợi nhuận">
            <template #body="{ data }">
              <span :class="{ 'text-negative': data.profit < 0 }">{{ formatVND(data.profit) }}</span>
            </template>
          </Column>
        </DataTable>
      </template>
    </Card>
  </div>
</template>

<style scoped>
.report { display: flex; flex-direction: column; gap: 1rem; }
.actions { display: flex; justify-content: flex-end; }
.loading { display: grid; place-items: center; min-height: 200px; }
.chart-wrap { height: 320px; }
.text-negative { color: var(--p-red-600); font-weight: 500; }
</style>
