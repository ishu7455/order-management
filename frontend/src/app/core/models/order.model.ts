export type OrderStatus =
  | 'PENDING'
  | 'IN_PROGRESS'
  | 'PLACED'
  | 'CANCELLING'
  | 'CANCELLED'
  | 'NEEDS_ATTENTION'
  | 'SHIPPED';

export type StepName = 'order' | 'stock' | 'payment' | 'shipping';
export type StepAction = 'do' | 'undo';
export type StepStatus = 'PENDING' | 'SUCCESS' | 'FAILED' | 'RETRYING';

export interface OrderSummary {
  id: string;
  customer: string;
  sku: string;
  qty: number;
  amount: string;
  status: OrderStatus;
  fail_at: string | null;
  comp_fail_at: string | null;
  created_at: string;
  updated_at: string;
  steps?: OrderStep[];
}

export interface OrderStep {
  step_name: StepName;
  action: StepAction;
  status: StepStatus;
  attempt_count: number;
  last_error: string | null;
  started_at: string | null;
  finished_at: string | null;
}

export interface OrderEvent {
  event_type: string;
  message: string;
  created_at: string;
}

export interface OrderDetail {
  order: OrderSummary;
  steps: OrderStep[];
  events: OrderEvent[];
}

export interface OrderListResponse {
  page: number;
  pageSize: number;
  total: number;
  orders: OrderSummary[];
}
