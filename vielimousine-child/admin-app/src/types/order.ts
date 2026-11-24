export interface Order {
  id: number;
  code: string | null;
  customer_id: number;
  customer_phone: string;
  customer_name: string;
  customer_email: string | null;
  sales_user_id: number | null;
  source: string;
  checkin: string | null;
  checkout: string | null;
  nights: number;
  adults: number;
  children: number;
  child_ages: number[] | null;
  subtotal: number;
  discount: number;
  total: number;
  cost_total: number;
  profit_total: number;
  paid_amount: number;
  currency: string;
  coupon_code: string | null;
  payment_status: 'pending' | 'partial' | 'paid' | 'refunded';
  status: 'draft' | 'pending' | 'confirmed' | 'cancelled' | 'completed' | 'no_show';
  invoice_number: string | null;
  checkin_code: string | null;
  checkin_code_sent_at: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  confirmed_at: string | null;
  customer_note: string | null;
  internal_note: string | null;
  pickup: Record<string, unknown> | null;
  dropoff: Record<string, unknown> | null;
  customer_vat: Record<string, unknown> | null;
  draft_payload: OrderDraftPayload | Record<string, unknown> | null;
  booking_quote_id?: number | null;
  created_at: string;
  hotel_names: string;
  hotel_subtotal: number;
  ticket_subtotal: number;
}

export interface OrderItem {
  id: number;
  order_id: number;
  hotel_id: number;
  room_id: number;
  name: string;
  hotel_name?: string;
  booking_type: string;
  quantity: number;
  checkin: string;
  checkout: string;
  nights: number;
  adults: number;
  children: number;
  child_ages: number[] | null;
  room_subtotal: number;
  extra_adult_total: number;
  child_surcharge_total: number;
  ticket_count: number;
  ticket_subtotal: number;
  line_discount: number;
  line_total: number;
  pricing_snapshot: Record<string, unknown>;
  status: 'active' | 'cancelled';
  cancelled_at: string | null;
}

export interface Payment {
  id: number;
  order_id: number;
  type: 'deposit' | 'payment' | 'refund' | 'void';
  amount: number;
  method: string;
  gateway: string | null;
  transaction_id: string | null;
  note: string | null;
  paid_at: string | null;
  created_at: string;
  sales_user_id?: number | null;
  source?: string | null;
  order_created_at?: string | null;
  hotel_ids?: number[];
}

export interface Customer {
  id: number;
  phone: string;
  name: string;
  email: string | null;
  booking_count: number;
}

export interface OrderWizardItem {
  room_id: number | null;
  booking_type: 'room' | 'combo';
  checkin: string;
  checkout: string;
  adults: number;
  child_ages: number[];
  user_rooms: number;
}

export interface OrderDraftWizardPayload {
  booking_quote_id?: number | null;
  manual_discount?: number;
  quote_discount?: number;
  quote_paid_amount?: number;
  sales_user_id?: number | null;
  customer: {
    id?: number | null;
    customer_id?: number | null;
    phone: string;
    name: string;
    email: string;
  };
  item: OrderWizardItem;
  items?: OrderWizardItem[];
  couponCode: string;
  source: string;
  customerNote: string;
}

export interface OrderDraftPayload {
  booking_quote_id?: number | null;
  quote_id?: number | null;
  quote_code?: string;
  quote_public_id?: string;
  sales_user_id?: number | null;
  customer_id?: number | null;
  manual_discount?: number;
  quote_discount?: number;
  quote_paid_amount?: number;
  quote_remaining_amount?: number;
  quote_payment_status?: string;
  wizard?: OrderDraftWizardPayload;
  stepIndex?: number;
}

export interface OrderCreatePayload {
  customer: {
    phone: string;
    name: string;
    email?: string | null;
  };
  source: string;
  customer_note?: string | null;
  items: OrderWizardItem[];
  coupon_code?: string | null;
  booking_quote_id?: number;
  manual_discount?: number;
  draft_id?: number;
  sales_user_id?: number;
}

export interface OrderDetail extends Order {
  items: OrderItem[];
  payments: Payment[];
  customer: Customer | null;
  redirect_url?: string | null;
  refund?: {
    paid_amount: number;
    refund_amount: number;
    remaining_held: number;
  };
}
