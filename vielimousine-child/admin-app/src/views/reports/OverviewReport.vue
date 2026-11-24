<script setup lang="ts">
import Message from 'primevue/message';
import RevenueReport from './RevenueReport.vue';
import ByHotelReport from './ByHotelReport.vue';
import BySourceReport from './BySourceReport.vue';
import BySalesReport from './BySalesReport.vue';
import type { Order } from '@/types/order';

defineProps<{
  orders: Order[];
  ordersRestricted?: boolean;
  ordersError?: boolean;
  dateFrom: string;
  dateTo: string;
  hotelIds: number[];
  salesUserIds: number[];
  sources: string[];
}>();
</script>

<template>
  <div class="overview">
    <Message v-if="ordersRestricted" severity="info" :closable="false">
      Bạn không có quyền xem dữ liệu đơn hàng (doanh thu tổng, theo nguồn, theo nhân viên sales). Báo cáo theo khách sạn vẫn hiển thị bên dưới.
    </Message>
    <Message v-else-if="ordersError" severity="warn" :closable="false">
      Không tải được dữ liệu đơn hàng cho tổng quan doanh thu.
    </Message>

    <section v-if="!ordersRestricted && !ordersError">
      <RevenueReport :orders="orders" />
    </section>

    <section>
      <h2 class="section-title"><i class="pi pi-building" /> Theo khách sạn</h2>
      <ByHotelReport
        :date-from="dateFrom"
        :date-to="dateTo"
        :hotel-ids="hotelIds"
        :sales-user-ids="salesUserIds"
        :sources="sources"
      />
    </section>

    <section v-if="!ordersRestricted && !ordersError">
      <h2 class="section-title"><i class="pi pi-tag" /> Theo nguồn</h2>
      <BySourceReport :orders="orders" />
    </section>

    <section v-if="!ordersRestricted && !ordersError">
      <h2 class="section-title"><i class="pi pi-users" /> Theo nhân viên sales</h2>
      <BySalesReport :orders="orders" />
    </section>
  </div>
</template>

<style scoped>
.overview { display: flex; flex-direction: column; gap: 2rem; }
.section-title {
  display: flex; align-items: center; gap: 0.5rem;
  font-size: 1.1rem; font-weight: 600;
  margin: 0 0 0.75rem;
  padding-bottom: 0.5rem;
  border-bottom: 2px solid var(--p-primary-200);
  color: var(--p-primary-700);
}
.section-title .pi { font-size: 1.1rem; }
</style>
