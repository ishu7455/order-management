<?php

namespace App\Http\Controllers;

use App\Support\BulkLoader;
use App\Support\EventLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CoordinatorController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'coordinator-service']);
    }

    // ---- Bulk load ----------------------------------------------------------
    public function bulkLoad(Request $request)
    {
        try {
            $filePath = $request->input('filePath')
                ? realpath($request->input('filePath')) ?: $request->input('filePath')
                : base_path('../../data/orders_bulk.csv');
            $summary = BulkLoader::bulkLoad($filePath);
            return response()->json(['filePath' => $filePath, ...$summary]);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // ---- Order list (paged) --------------------------------------------------
    public function index(Request $request)
    {
        $page = max(1, (int) $request->query('page', 1));
        $pageSize = min(200, max(1, (int) $request->query('pageSize', 25)));
        $offset = ($page - 1) * $pageSize;
        $status = $request->query('status');

        $query = DB::table('orders');
        if ($status) {
            $query->where('status', $status);
        }
        $total = (clone $query)->count();

        $rows = $query
            ->select('id', 'customer', 'sku', 'qty', 'amount', 'status', 'fail_at', 'comp_fail_at', 'created_at', 'updated_at')
            ->orderByDesc('created_at')
            ->limit($pageSize)
            ->offset($offset)
            ->get();

        // One extra query, bounded to this page's ids only (never the whole
        // table), so the list can show each order's step pipeline without an
        // N+1 query per row.
        $orders = $rows->map(fn ($r) => (array) $r)->all();
        if (count($orders)) {
            $ids = array_column($orders, 'id');
            $stepRows = DB::table('order_steps')
                ->select('order_id', 'step_name', 'action', 'status', 'attempt_count', 'last_error', 'started_at', 'finished_at')
                ->whereIn('order_id', $ids)
                ->get();
            $byOrder = [];
            foreach ($stepRows as $s) {
                $byOrder[$s->order_id][] = $s;
            }
            foreach ($orders as &$order) {
                $order['steps'] = $byOrder[$order['id']] ?? [];
            }
            unset($order);
        }

        return response()->json(['page' => $page, 'pageSize' => $pageSize, 'total' => $total, 'orders' => $orders]);
    }

    // ---- Order detail (with steps + audit log) ------------------------------
    public function show(string $id)
    {
        $order = DB::table('orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['error' => 'not found'], 404);
        }

        $steps = DB::table('order_steps')
            ->select('step_name', 'action', 'status', 'attempt_count', 'last_error', 'started_at', 'finished_at')
            ->where('order_id', $id)->orderBy('id')->get();
        $events = DB::table('order_events')
            ->select('event_type', 'message', 'created_at')
            ->where('order_id', $id)->orderBy('id')->get();

        return response()->json(['order' => $order, 'steps' => $steps, 'events' => $events]);
    }

    // ---- Manual retry for a stuck compensation (requirement 7) --------------
    public function retryUndo(string $id)
    {
        $order = DB::table('orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['error' => 'not found'], 404);
        }
        if ($order->status !== 'NEEDS_ATTENTION') {
            return response()->json(['error' => 'order is not in NEEDS_ATTENTION status'], 400);
        }

        DB::table('order_steps')
            ->where('order_id', $id)->where('action', 'undo')->where('status', 'FAILED')
            ->update(['status' => 'PENDING', 'attempt_count' => 0, 'last_error' => null]);

        DB::table('orders')->where('id', $id)->update([
            'status' => 'CANCELLING',
            'claimed_by' => null,
            'claim_expires_at' => null,
            'updated_at' => now(),
        ]);
        EventLog::log($id, 'manual.retry-undo', 'Manual retry of stuck compensation requested');

        // Picked up by the saga:work worker on its next poll tick (worker_poll_interval_ms,
        // 1s by default) rather than an immediate in-process nudge, since the worker
        // runs as a separate `php artisan saga:work` process here.
        return response()->json(['id' => $id, 'status' => 'CANCELLING']);
    }

    // ---- Mark a placed order as shipped --------------------------------------
    public function ship(string $id)
    {
        $order = DB::table('orders')->where('id', $id)->first();
        if (!$order) {
            return response()->json(['error' => 'not found'], 404);
        }
        if ($order->status !== 'PLACED') {
            return response()->json(['error' => 'only a Placed order can be marked Shipped'], 400);
        }
        DB::table('orders')->where('id', $id)->update(['status' => 'SHIPPED', 'updated_at' => now()]);
        EventLog::log($id, 'manual.mark-shipped', 'Order manually marked as Shipped');
        return response()->json(['id' => $id, 'status' => 'SHIPPED']);
    }

    // ---- Internal feed consumed by the notification service ------------------
    // Paged so the notification service never has to hold every shipped order
    // in memory at once, however large the shipped set grows.
    public function shippedOrders(Request $request)
    {
        $page = max(1, (int) $request->query('page', 1));
        $pageSize = min(1000, max(1, (int) $request->query('pageSize', 500)));
        $offset = ($page - 1) * $pageSize;

        $total = DB::table('orders')->where('status', 'SHIPPED')->count();
        $rows = DB::table('orders')->where('status', 'SHIPPED')
            ->orderBy('id')->limit($pageSize)->offset($offset)->pluck('id');

        return response()->json(['page' => $page, 'pageSize' => $pageSize, 'total' => $total, 'orderIds' => $rows]);
    }
}
