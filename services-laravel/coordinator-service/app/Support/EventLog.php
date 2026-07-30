<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class EventLog
{
    public static function log(string $orderId, string $eventType, string $message): void
    {
        DB::table('order_events')->insert([
            'order_id' => $orderId,
            'event_type' => $eventType,
            'message' => $message,
            'created_at' => now(),
        ]);
    }
}
