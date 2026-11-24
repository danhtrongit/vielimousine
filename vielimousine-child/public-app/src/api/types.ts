export interface QuoteRequest {
  room_id: number;
  booking_type: 'room' | 'combo';
  checkin: string;
  checkout: string;
  adults: number;
  child_ages: number[];
  user_rooms?: number;
}

export interface ChildAssessment {
  age: number;
  is_free: boolean;
  treated_as_adult: boolean;
  child_index: number;
}

export interface NightlyEntry {
  date: string;
  price: number;
  extra_adult_price: number;
  ticket_price: number;
  child_surcharges: Array<{ label: string; age: number; amount: number }>;
}

export interface Quote {
  num_rooms: number;
  nights: number;
  effective_adults: number;
  effective_children: number;
  extra_adult_beds: number;
  seat_count: number;
  billable_seats: number;
  free_child_seats: number;
  nightly: NightlyEntry[];
  child_assessments: ChildAssessment[];
  room_subtotal: number;
  extra_adult_subtotal: number;
  child_surcharge_total: number;
  ticket_subtotal: number;
  child_ticket_subtotal: number;
  subtotal: number;
  discount: number;
  total: number;
  // cost_total: bỏ — endpoint /quote public không trả giá vốn (xem QuoteController::quote).
  requires_quote: boolean;
  rooms_expanded: boolean;
  messages: string[];
  unavailable_date: string | null;
}

export interface RoomPriceRow {
  room_id: number;
  date: string;
  price: number;
  stock: number;
}

export interface RoomDefault {
  id: number;
  base_price: number;
  extra_adult_price: number;
}

export interface RoomPricesResponse {
  prices: RoomPriceRow[];
  rooms: RoomDefault[];
  date_from: string;
  date_to: string;
}

export interface CouponValidateResponse {
  discount: number;
  valid: boolean;
  messages: string[];
}

export interface CreateOrderItem {
  room_id: number;
  booking_type: 'room' | 'combo';
  checkin: string;
  checkout: string;
  adults: number;
  child_ages: number[];
  user_rooms?: number;
}

export interface CreateOrderRequest {
  customer: {
    phone: string;
    name: string;
    email: string | null;
    vat?: {
      company_name: string | null;
      tax_code: string | null;
      address: string | null;
      email: string | null;
    } | null;
  };
  items: CreateOrderItem[];
  customer_note?: string | null;
  coupon_code?: string;
  payment_method?: string;
  pickup?: { address: string } | null;
  dropoff?: { address: string } | null;
}

/** Bank-transfer instructions returned by order lookup/checkout. */
export interface TransferInstructions {
  bank_name: string;
  bank_code?: string | null;
  bank_account: string;
  bank_holder?: string | null;
  amount: number;
  memo: string;
  qr_url?: string | null;
  currency?: string;
}

export interface OrderCheckoutResponse {
  amount: number;
  purpose: string;
  transfer: TransferInstructions;
}

export interface CreateOrderResponse {
  id: number;
  code: string;
  total: number;
  paid_amount: number;
  amount_due?: number;
  currency?: string;
  status: string;
  payment_status: string;
}

export interface OrderLookupItem {
  id: number;
  name?: string;
  room_name?: string;
  hotel_name?: string;
  booking_type?: 'room' | 'combo';
  checkin: string;
  checkout: string;
  adults: number;
  children: number;
  ticket_count?: number;
  billable_seats?: number;
  free_child_seats?: number;
  line_total: number;
}

export interface OrderLookup {
  code: string;
  customer_name: string;
  customer_email?: string | null;
  customer_email_masked?: string | null;
  has_customer_email?: boolean;
  status: string;
  payment_status: string;
  total: number;
  paid_amount: number;
  amount_due?: number;
  currency?: string;
  items: OrderLookupItem[];
  pickup?: { address?: string } | null;
  dropoff?: { address?: string } | null;
  customer_vat?: { company_name?: string; tax_code?: string; address?: string; email?: string } | null;
  /** Có khi đơn còn nợ và admin đã cấu hình tài khoản nhận CK. */
  bank_transfer?: TransferInstructions | null;
}

export interface QuoteInquiryRequest {
  customer: { phone: string; name: string; email: string | null };
  note?: string | null;
  item: {
    room_id: number;
    booking_type: 'room' | 'combo';
    checkin: string;
    checkout: string;
    adults: number;
    child_ages: number[];
    user_rooms?: number;
  };
}

export interface QuoteInquiryResponse {
  id: number;
  status: string;
  message: string;
}
