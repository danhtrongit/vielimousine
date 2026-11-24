import type { Order, Payment } from '@/types/order';
import type { Envelope } from '@/types/envelope';

/** Orders that count toward revenue (exclude draft, cancelled, no_show). */
export function countsAsRevenue(o: Pick<Order, 'status'>): boolean {
  return o.status !== 'draft' && o.status !== 'cancelled' && o.status !== 'no_show';
}

/** Orders that count toward active daily order count (exclude draft, cancelled). */
export function countsAsActiveOrder(o: Pick<Order, 'status'>): boolean {
  return o.status !== 'draft' && o.status !== 'cancelled';
}

/** Net cash collected from payments: inflows (payment/deposit) minus refund and void. */
export function netPaidFromPayments(payments: ReadonlyArray<Pick<Payment, 'type' | 'amount'>>): number {
  return payments.reduce((sum, p) => {
    const amt = p.amount ?? 0;
    if (p.type === 'payment' || p.type === 'deposit') return sum + amt;
    if (p.type === 'refund' || p.type === 'void') return sum - amt;
    return sum;
  }, 0);
}

/** Fetch all pages for a paginated list endpoint without silent truncation. */
export async function fetchAllPaginated<T>(
  listFn: (params: Record<string, unknown>) => Promise<Envelope<T[]>>,
  params: Record<string, unknown>,
  pageSize = 1000,
): Promise<T[]> {
  const first = await listFn({ ...params, per_page: pageSize, page: 1 });
  const totalPages = first.meta?.pagination?.total_pages ?? 1;
  if (totalPages <= 1) return first.data;

  const rest = await Promise.all(
    Array.from({ length: totalPages - 1 }, (_, i) =>
      listFn({ ...params, per_page: pageSize, page: i + 2 }),
    ),
  );
  return first.data.concat(...rest.map((r) => r.data));
}
