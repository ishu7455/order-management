import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../environments/environment';
import { OrderDetail, OrderListResponse, OrderStatus } from '../models/order.model';

@Injectable({ providedIn: 'root' })
export class OrdersService {
  private http = inject(HttpClient);
  private base = environment.apiBaseUrl;

  listOrders(page: number, pageSize: number, status?: OrderStatus | ''): Observable<OrderListResponse> {
    const params: Record<string, string> = { page: String(page), pageSize: String(pageSize) };
    if (status) params['status'] = status;
    return this.http.get<OrderListResponse>(`${this.base}/orders`, { params });
  }

  getOrder(id: string): Observable<OrderDetail> {
    return this.http.get<OrderDetail>(`${this.base}/orders/${id}`);
  }

  retryUndo(id: string): Observable<{ id: string; status: string }> {
    return this.http.post<{ id: string; status: string }>(`${this.base}/orders/${id}/retry-undo`, {});
  }

  markShipped(id: string): Observable<{ id: string; status: string }> {
    return this.http.post<{ id: string; status: string }>(`${this.base}/orders/${id}/ship`, {});
  }

  bulkLoad(filePath?: string): Observable<{ totalRead: number; totalInserted: number }> {
    return this.http.post<{ totalRead: number; totalInserted: number }>(`${this.base}/admin/bulk-load`, {
      filePath
    });
  }
}
