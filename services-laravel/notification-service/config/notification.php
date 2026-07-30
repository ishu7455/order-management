<?php

return [
    'coordinator_url' => env('COORDINATOR_URL', 'http://localhost:4000'),
    'page_size' => (int) env('PAGE_SIZE', 500),
    'cron' => env('NOTIFICATION_CRON', '*/15 * * * *'),
];
