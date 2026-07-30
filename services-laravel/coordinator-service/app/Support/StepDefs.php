<?php

namespace App\Support;

/**
 * Maps each logical step to its "do" and "undo" action constants (matching
 * the fail_at / comp_fail_at values in orders_bulk.csv) and to the HTTP call
 * that performs it. Mirrors services/coordinator-service/src/config.js STEP_DEFS.
 */
class StepDefs
{
    public static function definitions(): array
    {
        return [
            'order' => [
                'do' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.order_service_url') . '/orders',
                    'body' => [
                        'orderId' => $order->id,
                        'idempotencyKey' => $idempotencyKey,
                        'customer' => $order->customer,
                        'items' => ['sku' => $order->sku, 'qty' => $order->qty],
                        'simulateFailure' => $order->fail_at === 'CREATE_ORDER' ? 'CREATE_ORDER' : null,
                    ],
                ],
                'undo' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.order_service_url') . "/orders/{$order->id}/cancel",
                    'body' => [
                        'idempotencyKey' => $idempotencyKey,
                        'simulateFailure' => $order->comp_fail_at === 'CANCEL_ORDER' ? 'CANCEL_ORDER' : null,
                    ],
                ],
            ],
            'stock' => [
                'do' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.inventory_service_url') . '/reservations',
                    'body' => [
                        'orderId' => $order->id,
                        'idempotencyKey' => $idempotencyKey,
                        'sku' => $order->sku,
                        'qty' => $order->qty,
                        'simulateFailure' => $order->fail_at === 'RESERVE_INVENTORY' ? 'RESERVE_INVENTORY' : null,
                    ],
                ],
                'undo' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.inventory_service_url') . "/reservations/{$order->id}/release",
                    'body' => [
                        'idempotencyKey' => $idempotencyKey,
                        'simulateFailure' => $order->comp_fail_at === 'RELEASE_INVENTORY' ? 'RELEASE_INVENTORY' : null,
                    ],
                ],
            ],
            'payment' => [
                'do' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.payment_service_url') . '/payments',
                    'body' => [
                        'orderId' => $order->id,
                        'idempotencyKey' => $idempotencyKey,
                        'amount' => $order->amount,
                        'simulateFailure' => $order->fail_at === 'CHARGE_PAYMENT' ? 'CHARGE_PAYMENT' : null,
                    ],
                ],
                'undo' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.payment_service_url') . "/payments/{$order->id}/refund",
                    'body' => [
                        'idempotencyKey' => $idempotencyKey,
                        'simulateFailure' => $order->comp_fail_at === 'REFUND_PAYMENT' ? 'REFUND_PAYMENT' : null,
                    ],
                ],
            ],
            'shipping' => [
                'do' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.shipping_service_url') . '/shipments',
                    'body' => [
                        'orderId' => $order->id,
                        'idempotencyKey' => $idempotencyKey,
                        'address' => $order->address,
                        'simulateFailure' => $order->fail_at === 'CREATE_SHIPMENT' ? 'CREATE_SHIPMENT' : null,
                    ],
                ],
                'undo' => fn ($order, $idempotencyKey) => [
                    'url' => config('saga.shipping_service_url') . "/shipments/{$order->id}/cancel",
                    'body' => [
                        'idempotencyKey' => $idempotencyKey,
                        'simulateFailure' => $order->comp_fail_at === 'CANCEL_SHIPMENT' ? 'CANCEL_SHIPMENT' : null,
                    ],
                ],
            ],
        ];
    }
}
