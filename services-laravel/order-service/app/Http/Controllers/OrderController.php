<?php

namespace App\Http\Controllers;

use App\Support\Idempotency;
use App\Support\SimulatedFailureException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'order-service']);
    }

    // Create the order record. Body: { orderId, idempotencyKey, customer, items, simulateFailure }
    public function store(Request $request)
    {
        $orderId = $request->input('orderId');
        $idempotencyKey = $request->input('idempotencyKey');
        $customer = $request->input('customer');
        $items = $request->input('items');
        $simulateFailure = $request->input('simulateFailure');

        if (!$orderId || !$idempotencyKey) {
            return response()->json(['error' => 'orderId and idempotencyKey are required'], 400);
        }

        try {
            ['result' => $result, 'replayed' => $replayed] = Idempotency::withIdempotency(
                $idempotencyKey,
                $orderId,
                'do',
                function () use ($orderId, $customer, $items, $simulateFailure) {
                    if ($simulateFailure === 'CREATE_ORDER') {
                        throw new SimulatedFailureException('Simulated failure: CREATE_ORDER');
                    }
                    DB::table('orders')->insert([
                        'id' => $orderId,
                        'customer' => $customer ?: 'unknown',
                        'items' => json_encode($items ?: new \stdClass()),
                        'status' => 'CREATED',
                        'created_at' => now(),
                    ]);
                    return ['orderId' => $orderId, 'status' => 'CREATED'];
                }
            );
            return response()->json([...$result, 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => 'internal error creating order'], 500);
        }
    }

    // Cancel the order record. Body: { idempotencyKey, simulateFailure }
    public function cancel(Request $request, string $orderId)
    {
        $idempotencyKey = $request->input('idempotencyKey');
        $simulateFailure = $request->input('simulateFailure');

        if (!$idempotencyKey) {
            return response()->json(['error' => 'idempotencyKey is required'], 400);
        }

        try {
            ['result' => $result, 'replayed' => $replayed] = Idempotency::withIdempotency(
                $idempotencyKey,
                $orderId,
                'undo',
                function () use ($orderId, $simulateFailure) {
                    if ($simulateFailure === 'CANCEL_ORDER') {
                        throw new SimulatedFailureException('Simulated failure: CANCEL_ORDER');
                    }
                    DB::table('orders')->where('id', $orderId)->update([
                        'status' => 'CANCELLED',
                        'cancelled_at' => now(),
                    ]);
                    return ['orderId' => $orderId, 'status' => 'CANCELLED'];
                }
            );
            return response()->json([...$result, 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => 'internal error cancelling order'], 500);
        }
    }

    public function show(string $orderId)
    {
        $row = DB::table('orders')->where('id', $orderId)->first();
        if (!$row) {
            return response()->json(['error' => 'not found'], 404);
        }
        return response()->json($row);
    }
}
