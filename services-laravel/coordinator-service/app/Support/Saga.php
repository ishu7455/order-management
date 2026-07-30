<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class Saga
{
    protected static function setOrderStatus(string $orderId, string $status): void
    {
        DB::table('orders')->where('id', $orderId)->update(['status' => $status, 'updated_at' => now()]);
    }

    protected static function getSucceededDoSteps(string $orderId): array
    {
        return DB::table('order_steps')
            ->where('order_id', $orderId)->where('action', 'do')->where('status', 'SUCCESS')
            ->pluck('step_name')->all();
    }

    public static function getPendingUndoSteps(string $orderId): array
    {
        $succeededDo = self::getSucceededDoSteps($orderId);
        $undone = DB::table('order_steps')
            ->where('order_id', $orderId)->where('action', 'undo')->where('status', 'SUCCESS')
            ->pluck('step_name')->all();
        return array_values(array_diff($succeededDo, $undone));
    }

    /**
     * Runs the four "do" steps at the same time for a fresh order. Requirement 1 & 2.
     */
    public static function runForward(object $order): void
    {
        self::setOrderStatus($order->id, 'IN_PROGRESS');
        EventLog::log($order->id, 'saga.forward.start', 'Attempting all four steps in parallel');

        $stepNames = config('saga.step_names');
        $results = StepRunner::runSteps($order, $stepNames, 'do');

        $allSucceeded = collect($results)->every(fn ($r) => $r['success']);

        if ($allSucceeded) {
            self::setOrderStatus($order->id, 'PLACED');
            EventLog::log($order->id, 'saga.forward.placed', 'All four steps succeeded');
            return;
        }

        $failed = collect($results)->filter(fn ($r) => !$r['success'])->keys()->implode(', ');
        EventLog::log($order->id, 'saga.forward.failed', "Steps failed: {$failed} - starting compensation");

        self::runCompensation($order);
    }

    /**
     * Undoes every step whose "do" already succeeded. Requirement 3, 5, 7.
     * Safe to call repeatedly (e.g. after a restart, or via manual retry) since
     * it only re-attempts undo steps that have not yet succeeded.
     */
    public static function runCompensation(object $order): void
    {
        self::setOrderStatus($order->id, 'CANCELLING');

        $pending = self::getPendingUndoSteps($order->id);
        if (empty($pending)) {
            self::setOrderStatus($order->id, 'CANCELLED');
            EventLog::log($order->id, 'saga.compensation.done', 'Nothing left to undo');
            return;
        }

        EventLog::log($order->id, 'saga.compensation.start', 'Undoing: ' . implode(', ', $pending));
        $results = StepRunner::runSteps($order, $pending, 'undo');
        $allUndone = collect($results)->every(fn ($r) => $r['success']);

        if ($allUndone) {
            self::setOrderStatus($order->id, 'CANCELLED');
            EventLog::log($order->id, 'saga.compensation.done', 'All steps undone; order cancelled');
        } else {
            self::setOrderStatus($order->id, 'NEEDS_ATTENTION');
            EventLog::log($order->id, 'saga.compensation.stuck', 'One or more undo steps failed after all retries');
        }
    }

    /**
     * Resumes an order that was left mid-flight (restart recovery, requirement 6),
     * based purely on its current persisted status and step rows.
     */
    public static function resumeOrder(object $order): void
    {
        if ($order->status === 'PENDING' || $order->status === 'IN_PROGRESS') {
            // Steps already attempted are skipped by StepRunner (status === SUCCESS check);
            // steps still pending/failed are retried.
            self::runForward($order);
            return;
        }
        if ($order->status === 'CANCELLING' || $order->status === 'NEEDS_ATTENTION') {
            self::runCompensation($order);
            return;
        }
        // PLACED, CANCELLED, SHIPPED - nothing to do.
    }
}
