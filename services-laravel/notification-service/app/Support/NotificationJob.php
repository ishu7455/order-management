<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sending a notification, for this assignment, is just recording that one
 * was sent. The real guarantee against double-sending is the UNIQUE key on
 * notifications.order_id combined with insertOrIgnore: whichever run (or
 * whichever of several concurrent notification-service instances) inserts
 * first "wins" and is the only one that actually sends. Every other attempt
 * for that order id is a no-op, which is what makes running the job on an
 * overlapping schedule, or with multiple replicas, safe.
 *
 * Mirrors services/notification-service/src/job.js.
 */
class NotificationJob
{
    private static function sendIfNotAlready(string $orderId): bool
    {
        $affected = DB::table('notifications')->insertOrIgnore([
            'order_id' => $orderId,
            'sent_at' => now(),
        ]);
        if ($affected === 1) {
            Log::info("[notification] sent for order {$orderId}");
            return true;
        }
        return false; // already notified previously - correctly skipped
    }

    public static function run(): array
    {
        $page = 1;
        $sentCount = 0;
        $scannedCount = 0;
        $pageSize = config('notification.page_size');
        $coordinatorUrl = config('notification.coordinator_url');

        while (true) {
            $response = Http::get("{$coordinatorUrl}/internal/shipped-orders", [
                'page' => $page,
                'pageSize' => $pageSize,
            ])->throw();
            $data = $response->json();
            $orderIds = $data['orderIds'] ?? [];
            $total = $data['total'] ?? 0;

            if (empty($orderIds)) {
                break;
            }

            foreach ($orderIds as $orderId) {
                $scannedCount++;
                if (self::sendIfNotAlready($orderId)) {
                    $sentCount++;
                }
            }

            if ($page * $pageSize >= $total) {
                break;
            }
            $page++;
        }

        DB::statement(
            'INSERT INTO notification_cursor (id, last_run_at) VALUES (1, NOW()) '
                . 'ON DUPLICATE KEY UPDATE last_run_at = NOW()'
        );

        Log::info("[notification] run complete: scanned={$scannedCount} sent={$sentCount}");
        return ['scannedCount' => $scannedCount, 'sentCount' => $sentCount];
    }
}
