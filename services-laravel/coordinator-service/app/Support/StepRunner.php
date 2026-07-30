<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Runs a set of steps (do or undo) for an order concurrently via Http::pool,
 * retrying failures round by round up to maxAttempts. Safe to call again
 * after a crash/restart - a step already marked SUCCESS is skipped, never
 * re-executed. Mirrors services/coordinator-service/src/stepRunner.js, but
 * dispatches every still-pending step's HTTP call for a round in parallel
 * (Node achieves the same fan-out via Promise.allSettled across runStep calls).
 */
class StepRunner
{
    public static function runSteps(object $order, array $stepNames, string $action): array
    {
        $stepDefs = StepDefs::definitions();
        $maxAttempts = $action === 'do' ? config('saga.step_max_attempts') : config('saga.undo_max_attempts');
        $timeoutSeconds = config('saga.step_timeout_ms') / 1000;
        $retryDelayMs = config('saga.step_retry_delay_ms');

        $state = [];
        foreach ($stepNames as $stepName) {
            $existing = self::getOrCreateStepRow($order->id, $stepName, $action);
            if ($existing->status === 'SUCCESS') {
                $state[$stepName] = ['success' => true, 'attempt' => (int) $existing->attempt_count, 'done' => true, 'error' => null];
            } else {
                $state[$stepName] = ['success' => false, 'attempt' => (int) $existing->attempt_count, 'done' => false, 'error' => null];
            }
        }

        while (true) {
            $pending = array_filter($stepNames, fn ($s) => !$state[$s]['done'] && $state[$s]['attempt'] < $maxAttempts);
            if (empty($pending)) {
                break;
            }

            $requests = [];
            foreach ($pending as $stepName) {
                $state[$stepName]['attempt']++;
                self::markStep($order->id, $stepName, $action, ['status' => 'RETRYING', 'attempt_count' => $state[$stepName]['attempt']]);
                DB::statement(
                    'UPDATE order_steps SET started_at = COALESCE(started_at, NOW()) WHERE order_id = ? AND step_name = ? AND action = ?',
                    [$order->id, $stepName, $action]
                );
                $build = $stepDefs[$stepName][$action];
                $idempotencyKey = "{$order->id}:{$stepName}:{$action}";
                $req = $build($order, $idempotencyKey);
                $requests[$stepName] = $req;
                EventLog::log(
                    $order->id,
                    "{$stepName}.{$action}.attempt",
                    "Attempt {$state[$stepName]['attempt']}/{$maxAttempts} calling {$req['url']}"
                );
            }

            $responses = Http::pool(function ($pool) use ($requests, $timeoutSeconds) {
                foreach ($requests as $stepName => $req) {
                    $pool->as($stepName)->timeout($timeoutSeconds)->post($req['url'], $req['body']);
                }
            });

            $anyPendingAfterRound = false;
            foreach ($pending as $stepName) {
                $response = $responses[$stepName] ?? null;
                if ($response instanceof Response && $response->successful()) {
                    self::markStep($order->id, $stepName, $action, ['status' => 'SUCCESS', 'finished_at' => now(), 'last_error' => null]);
                    EventLog::log($order->id, "{$stepName}.{$action}.success", $response->body());
                    $state[$stepName]['success'] = true;
                    $state[$stepName]['done'] = true;
                } else {
                    $error = self::describeError($response);
                    $state[$stepName]['error'] = $error;
                    EventLog::log($order->id, "{$stepName}.{$action}.failed", "Attempt {$state[$stepName]['attempt']} failed: {$error}");
                    if ($state[$stepName]['attempt'] >= $maxAttempts) {
                        self::markStep($order->id, $stepName, $action, ['status' => 'FAILED', 'finished_at' => now(), 'last_error' => $error]);
                        $state[$stepName]['done'] = true;
                    } else {
                        $anyPendingAfterRound = true;
                    }
                }
            }

            if ($anyPendingAfterRound) {
                usleep($retryDelayMs * 1000);
            }
        }

        $result = [];
        foreach ($stepNames as $stepName) {
            $result[$stepName] = ['success' => $state[$stepName]['success'], 'error' => $state[$stepName]['error']];
        }
        return $result;
    }

    private static function describeError($response): string
    {
        if ($response instanceof Response) {
            $data = $response->json();
            return $data ? json_encode($data) : $response->body();
        }
        if ($response instanceof ConnectionException || $response instanceof \Throwable) {
            return $response->getMessage();
        }
        return 'unknown error';
    }

    private static function getOrCreateStepRow(string $orderId, string $stepName, string $action): object
    {
        DB::statement(
            'INSERT INTO order_steps (order_id, step_name, action, status, attempt_count) '
                . "VALUES (?, ?, ?, 'PENDING', 0) "
                . 'ON DUPLICATE KEY UPDATE order_id = order_id',
            [$orderId, $stepName, $action]
        );

        return DB::table('order_steps')
            ->where('order_id', $orderId)
            ->where('step_name', $stepName)
            ->where('action', $action)
            ->first();
    }

    private static function markStep(string $orderId, string $stepName, string $action, array $fields): void
    {
        DB::table('order_steps')
            ->where('order_id', $orderId)
            ->where('step_name', $stepName)
            ->where('action', $action)
            ->update($fields);
    }
}
