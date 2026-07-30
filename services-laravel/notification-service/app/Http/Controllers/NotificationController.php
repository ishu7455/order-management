<?php

namespace App\Http\Controllers;

use App\Support\NotificationJob;
use Illuminate\Support\Facades\Log;

class NotificationController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'notification-service']);
    }

    // Manual trigger, useful for demos instead of waiting up to 15 minutes.
    public function runNow()
    {
        try {
            $summary = NotificationJob::run();
            return response()->json($summary);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
