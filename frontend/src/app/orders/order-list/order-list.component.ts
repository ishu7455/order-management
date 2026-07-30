import { Component, OnInit, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import { OrdersService } from '../../core/services/orders.service';
import { OrderStatus, OrderSummary } from '../../core/models/order.model';
import { StepPipelineComponent } from '../step-pipeline/step-pipeline.component';

const STATUS_OPTIONS: Array<{ label: string; value: OrderStatus | '' }> = [
  { label: 'All statuses', value: '' },
  { label: 'Pending', value: 'PENDING' },
  { label: 'In progress', value: 'IN_PROGRESS' },
  { label: 'Placed', value: 'PLACED' },
  { label: 'Cancelling', value: 'CANCELLING' },
  { label: 'Cancelled', value: 'CANCELLED' },
  { label: 'Needs attention', value: 'NEEDS_ATTENTION' },
  { label: 'Shipped', value: 'SHIPPED' }
];

@Component({
  selector: 'app-order-list',
  standalone: true,
  imports: [CommonModule, RouterLink, StepPipelineComponent],
  templateUrl: './order-list.component.html',
  styleUrl: './order-list.component.scss'
})
export class OrderListComponent implements OnInit {
  private ordersService = inject(OrdersService);

  readonly statusOptions = STATUS_OPTIONS;
  readonly pageSize = 25;

  orders: OrderSummary[] = [];
  page = 1;
  total = 0;
  statusFilter: OrderStatus | '' = '';
  loading = false;
  actionInFlight = new Set<string>();

  bulkLoadRunning = false;
  bulkLoadMessage = '';

  ngOnInit(): void {
    this.fetch();
  }

  get totalPages(): number {
    return Math.max(1, Math.ceil(this.total / this.pageSize));
  }

  fetch(): void {
    this.loading = true;
    this.ordersService.listOrders(this.page, this.pageSize, this.statusFilter).subscribe({
      next: (res) => {
        this.orders = res.orders;
        this.total = res.total;
        this.loading = false;
      },
      error: () => {
        this.loading = false;
      }
    });
  }

  onStatusChange(value: string): void {
    this.statusFilter = value as OrderStatus | '';
    this.page = 1;
    this.fetch();
  }

  goToPage(page: number): void {
    if (page < 1 || page > this.totalPages) return;
    this.page = page;
    this.fetch();
  }

  markShipped(order: OrderSummary): void {
    this.actionInFlight.add(order.id);
    this.ordersService.markShipped(order.id).subscribe({
      next: () => {
        this.actionInFlight.delete(order.id);
        this.fetch();
      },
      error: () => this.actionInFlight.delete(order.id)
    });
  }

  retryUndo(order: OrderSummary): void {
    this.actionInFlight.add(order.id);
    this.ordersService.retryUndo(order.id).subscribe({
      next: () => {
        this.actionInFlight.delete(order.id);
        this.fetch();
      },
      error: () => this.actionInFlight.delete(order.id)
    });
  }

  runBulkLoad(): void {
    this.bulkLoadRunning = true;
    this.bulkLoadMessage = '';
    this.ordersService.bulkLoad().subscribe({
      next: (res) => {
        this.bulkLoadRunning = false;
        this.bulkLoadMessage = `Read ${res.totalRead} rows, inserted ${res.totalInserted} new orders.`;
        this.fetch();
      },
      error: (err) => {
        this.bulkLoadRunning = false;
        this.bulkLoadMessage = `Load failed: ${err?.error?.error || err.message}`;
      }
    });
  }
}
