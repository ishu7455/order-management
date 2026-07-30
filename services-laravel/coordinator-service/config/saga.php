<?php

return [
    'step_names' => ['order', 'stock', 'payment', 'shipping'],

    'order_service_url' => env('ORDER_SERVICE_URL', 'http://localhost:4001'),
    'inventory_service_url' => env('INVENTORY_SERVICE_URL', 'http://localhost:4002'),
    'payment_service_url' => env('PAYMENT_SERVICE_URL', 'http://localhost:4003'),
    'shipping_service_url' => env('SHIPPING_SERVICE_URL', 'http://localhost:4004'),

    'step_timeout_ms' => (int) env('STEP_TIMEOUT_MS', 5000),
    'step_max_attempts' => (int) env('STEP_MAX_ATTEMPTS', 4),
    'step_retry_delay_ms' => (int) env('STEP_RETRY_DELAY_MS', 500),
    'undo_max_attempts' => (int) env('UNDO_MAX_ATTEMPTS', 6),
    'claim_batch_size' => (int) env('CLAIM_BATCH_SIZE', 50),
    'claim_ttl_ms' => (int) env('CLAIM_TTL_MS', 30000),
    'worker_poll_interval_ms' => (int) env('WORKER_POLL_INTERVAL_MS', 1000),
    'worker_concurrency' => (int) env('WORKER_CONCURRENCY', 25),
    'worker_id' => env('WORKER_ID', 'worker-' . getmypid()),
];
