<?php

namespace App\Http\Controllers;

use App\Support\Idempotency;
use App\Support\SimulatedFailureException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InventoryController extends Controller
{
    public function health()
    {
        return response()->json(['status' => 'ok', 'service' => 'inventory-service']);
    }

    public function seed(Request $request)
    {
        $items = $request->input('items', []);
        foreach ($items as $item) {
            DB::statement(
                'INSERT INTO stock (sku, available_qty, reserved_qty) VALUES (?, ?, 0) '
                    . 'ON DUPLICATE KEY UPDATE available_qty = VALUES(available_qty)',
                [$item['sku'], $item['available_qty']]
            );
        }
        return response()->json(['seeded' => count($items)]);
    }

    // Reserve stock for an order. Body: { orderId, idempotencyKey, sku, qty, simulateFailure }
    public function reserve(Request $request)
    {
        $orderId = $request->input('orderId');
        $idempotencyKey = $request->input('idempotencyKey');
        $sku = $request->input('sku');
        $qty = $request->input('qty');
        $simulateFailure = $request->input('simulateFailure');

        if (!$orderId || !$idempotencyKey) {
            return response()->json(['error' => 'orderId and idempotencyKey are required'], 400);
        }

        try {
            ['result' => $result, 'replayed' => $replayed] = Idempotency::withIdempotency(
                $idempotencyKey,
                $orderId,
                'do',
                function () use ($orderId, $sku, $qty, $simulateFailure) {
                    if ($simulateFailure === 'RESERVE_INVENTORY') {
                        throw new SimulatedFailureException('Simulated failure: RESERVE_INVENTORY');
                    }

                    return DB::transaction(function () use ($orderId, $sku, $qty) {
                        $row = DB::selectOne(
                            'SELECT available_qty, reserved_qty FROM stock WHERE sku = ? FOR UPDATE',
                            [$sku]
                        );
                        if (!$row) {
                            throw new \RuntimeException("Unknown sku {$sku}");
                        }
                        $remaining = $row->available_qty - $row->reserved_qty;
                        if ($remaining < $qty) {
                            throw new \RuntimeException("Insufficient stock for {$sku}");
                        }
                        DB::update('UPDATE stock SET reserved_qty = reserved_qty + ? WHERE sku = ?', [$qty, $sku]);
                        DB::table('reservations')->insert([
                            'order_id' => $orderId,
                            'items' => json_encode(['sku' => $sku, 'qty' => $qty]),
                            'status' => 'RESERVED',
                            'created_at' => now(),
                        ]);
                        return ['orderId' => $orderId, 'sku' => $sku, 'qty' => $qty, 'status' => 'RESERVED'];
                    });
                }
            );
            return response()->json([...$result, 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => $e->getMessage() ?: 'internal error reserving stock'], 500);
        }
    }

    // Release stock previously reserved for an order. Body: { idempotencyKey, simulateFailure }
    public function release(Request $request, string $orderId)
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
                    if ($simulateFailure === 'RELEASE_INVENTORY') {
                        throw new SimulatedFailureException('Simulated failure: RELEASE_INVENTORY');
                    }

                    return DB::transaction(function () use ($orderId) {
                        $reservation = DB::selectOne(
                            'SELECT items FROM reservations WHERE order_id = ? FOR UPDATE',
                            [$orderId]
                        );
                        if (!$reservation) {
                            return null; // nothing to release
                        }
                        $items = json_decode($reservation->items, true);
                        DB::update('UPDATE stock SET reserved_qty = reserved_qty - ? WHERE sku = ?', [$items['qty'], $items['sku']]);
                        DB::table('reservations')->where('order_id', $orderId)->update([
                            'status' => 'RELEASED',
                            'released_at' => now(),
                        ]);
                        return ['orderId' => $orderId, 'status' => 'RELEASED'];
                    });
                }
            );
            return response()->json([...($result ?? []), 'replayed' => $replayed]);
        } catch (SimulatedFailureException $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        } catch (\Throwable $e) {
            Log::error($e);
            return response()->json(['error' => 'internal error releasing stock'], 500);
        }
    }
}
