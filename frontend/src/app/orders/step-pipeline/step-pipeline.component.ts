import { Component, Input } from '@angular/core';
import { CommonModule } from '@angular/common';
import { OrderStep, StepName } from '../../core/models/order.model';

const STEP_ORDER: StepName[] = ['order', 'stock', 'payment', 'shipping'];
const STEP_LABELS: Record<StepName, string> = {
  order: 'Order',
  stock: 'Stock',
  payment: 'Payment',
  shipping: 'Shipping'
};

@Component({
  selector: 'app-step-pipeline',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './step-pipeline.component.html',
  styleUrl: './step-pipeline.component.scss'
})
export class StepPipelineComponent {
  @Input() steps: OrderStep[] = [];
  @Input() mode: 'compact' | 'full' = 'compact';

  readonly stepOrder = STEP_ORDER;
  readonly labels = STEP_LABELS;

  forStep(name: StepName, action: 'do' | 'undo'): OrderStep | undefined {
    return this.steps.find((s) => s.step_name === name && s.action === action);
  }

  hasAnyUndo(): boolean {
    return this.steps.some((s) => s.action === 'undo');
  }

  dotClass(name: StepName, action: 'do' | 'undo'): string {
    const step = this.forStep(name, action);
    if (!step) return 'dot-idle';
    switch (step.status) {
      case 'SUCCESS':
        return 'dot-success';
      case 'FAILED':
        return 'dot-failed';
      case 'RETRYING':
        return 'dot-progress';
      default:
        return 'dot-idle';
    }
  }

  title(name: StepName, action: 'do' | 'undo'): string {
    const step = this.forStep(name, action);
    const verb = action === 'do' ? STEP_LABELS[name] : `Undo ${STEP_LABELS[name]}`;
    if (!step) return `${verb}: not started`;
    return `${verb}: ${step.status} (attempt ${step.attempt_count})${step.last_error ? ' - ' + step.last_error : ''}`;
  }
}
