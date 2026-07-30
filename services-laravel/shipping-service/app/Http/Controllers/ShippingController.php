<?php

namespace App\Http\Controllers;

use App\Support\Idempotency;
use App\Support\SimulatedFailureException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ShippingController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'shipping-service']);
    }

    // Arrange a shipment. Body: { orderId, idempotencyKey, address, simulateFailure }
    public function store(Request $request)
    {
        $orderId = $request->input('orderId');
        $idempotencyKey = $request->input('idempotencyKey');
        $address = $request->input('address');
        $simulateFailure = $request->input('simulateFailure');

        if (!$orderId || !$idempotencyKey) {
            return response()->json(['error' => 'orderId and idempotencyKey are required'], 400);
        }

        try {
            ['result' => $result, 'replayed' => $replayed] = Idempotency::withIdempotency(
                $idempotencyKey,
                $orderId,
                'do',
                function () use ($orderId, $address, $simulateFailure) {
                    if ($simulateFailure === 'CREATE_SHIPMENT') {
                        throw new SimulatedFailureException('Simulated failure: CREATE_SHIPMENT');
                    }
                    DB::table('shipments')->insert([
                        'order_id' => $orderId,
                        'address' => $address ?: 'unknown',
                        'status' => 'ARRANGED',
                        'arranged_at' => now(),
                    ]);
                    return ['orderId' => $orderId, 'status' => 'ARRANGED'];
                }
            );
            return response()->json([...$result, 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => 'internal error arranging shipment'], 500);
        }
    }

    // Cancel a shipment. Body: { idempotencyKey, simulateFailure }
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
                    if ($simulateFailure === 'CANCEL_SHIPMENT') {
                        throw new SimulatedFailureException('Simulated failure: CANCEL_SHIPMENT');
                    }
                    DB::table('shipments')->where('order_id', $orderId)->update([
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
            return response()->json(['error' => 'internal error cancelling shipment'], 500);
        }
    }
}
