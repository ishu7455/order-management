import { Component, OnInit, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { OrdersService } from '../../core/services/orders.service';
import { OrderDetail } from '../../core/models/order.model';
import { StepPipelineComponent } from '../step-pipeline/step-pipeline.component';

@Component({
  selector: 'app-order-detail',
  standalone: true,
  imports: [CommonModule, RouterLink, StepPipelineComponent],
  templateUrl: './order-detail.component.html',
  styleUrl: './order-detail.component.scss'
})
export class OrderDetailComponent implements OnInit {
  private route = inject(ActivatedRoute);
  private ordersService = inject(OrdersService);

  detail: OrderDetail | null = null;
  loading = true;
  notFound = false;
  actionRunning = false;

  get orderId(): string {
    return this.route.snapshot.paramMap.get('id') || '';
  }

  ngOnInit(): void {
    this.fetch();
  }

  fetch(): void {
    this.loading = true;
    this.ordersService.getOrder(this.orderId).subscribe({
      next: (res) => {
        this.detail = res;
        this.loading = false;
      },
      error: () => {
        this.notFound = true;
        this.loading = false;
      }
    });
  }

  markShipped(): void {
    this.actionRunning = true;
    this.ordersService.markShipped(this.orderId).subscribe({
      next: () => {
        this.actionRunning = false;
        this.fetch();
      },
      error: () => (this.actionRunning = false)
    });
  }

  retryUndo(): void {
    this.actionRunning = true;
    this.ordersService.retryUndo(this.orderId).subscribe({
      next: () => {
        this.actionRunning = false;
        this.fetch();
      },
      error: () => (this.actionRunning = false)
    });
  }
}
