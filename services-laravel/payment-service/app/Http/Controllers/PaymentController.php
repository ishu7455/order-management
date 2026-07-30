<?php

namespace App\Http\Controllers;

use App\Support\Idempotency;
use App\Support\SimulatedFailureException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'payment-service']);
    }

    // Charge the customer. Body: { orderId, idempotencyKey, amount, simulateFailure }
    public function store(Request $request)
    {
        $orderId = $request->input('orderId');
        $idempotencyKey = $request->input('idempotencyKey');
        $amount = $request->input('amount');
        $simulateFailure = $request->input('simulateFailure');

        if (!$orderId || !$idempotencyKey) {
            return response()->json(['error' => 'orderId and idempotencyKey are required'], 400);
        }

        try {
            ['result' => $result, 'replayed' => $replayed] = Idempotency::withIdempotency(
                $idempotencyKey,
                $orderId,
                'do',
                function () use ($orderId, $amount, $simulateFailure) {
                    if ($simulateFailure === 'CHARGE_PAYMENT') {
                        throw new SimulatedFailureException('Simulated failure: CHARGE_PAYMENT');
                    }
                    DB::table('payments')->insert([
                        'order_id' => $orderId,
                        'amount' => $amount,
                        'status' => 'CHARGED',
                        'charged_at' => now(),
                    ]);
                    return ['orderId' => $orderId, 'amount' => $amount, 'status' => 'CHARGED'];
                }
            );
            return response()->json([...$result, 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => 'internal error charging payment'], 500);
        }
    }

    // Refund the customer. Body: { idempotencyKey, simulateFailure }
    public function refund(Request $request, string $orderId)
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
                    if ($simulateFailure === 'REFUND_PAYMENT') {
                        throw new SimulatedFailureException('Simulated failure: REFUND_PAYMENT');
                    }
                    DB::table('payments')->where('order_id', $orderId)->update([
                        'status' => 'REFUNDED',
                        'refunded_at' => now(),
                    ]);
                    return ['orderId' => $orderId, 'status' => 'REFUNDED'];
                }
            );
            return response()->json([...$result, 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => 'internal error refunding payment'], 500);
        }
    }
}
