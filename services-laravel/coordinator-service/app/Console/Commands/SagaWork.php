<?php

namespace App\Console\Commands;

use App\Support\Saga;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Long-running saga worker. Claims a batch of orders that need work (new,
 * mid-flight, or stuck in compensation) using SELECT ... FOR UPDATE SKIP
 * LOCKED, so multiple `saga:work` processes can run side by side without
 * claiming the same order twice. Mirrors services/coordinator-service/src/worker.js.
 *
 * Run alongside `php artisan serve` (see docker-compose.yml), e.g.:
 *   php artisan saga:work
 */
class SagaWork extends Command
{
    protected $signature = 'saga:work';
    protected $description = 'Claim and process orders through the saga (do/undo steps) until stopped';

    public function handle(): int
    {
        $this->info('Saga worker started (id=' . config('saga.worker_id') . ', concurrency=' . config('saga.worker_concurrency') . ')');

        while (true) {
            $this->pollOnce();
            usleep(config('saga.worker_poll_interval_ms') * 1000);
        }
    }

    private function pollOnce(): void
    {
        try {
            $ids = $this->claimBatch();
            foreach ($ids as $id) {
                $this->processOne($id);
            }
        } catch (\Throwable $e) {
            $this->error('Worker poll error: ' . $e->getMessage());
        }
    }

    private function claimBatch(): array
    {
        return DB::transaction(function () {
            $batchSize = config('saga.claim_batch_size');
            $workerId = config('saga.worker_id');
            $ttlSeconds = (int) ceil(config('saga.claim_ttl_ms') / 1000);

            $rows = DB::select(
                "SELECT id FROM orders
                 WHERE status IN ('PENDING','IN_PROGRESS','CANCELLING')
                   AND (claimed_by IS NULL OR claim_expires_at < NOW())
                 ORDER BY created_at
                 LIMIT ?
                 FOR UPDATE SKIP LOCKED",
                [$batchSize]
            );
            $ids = array_map(fn ($r) => $r->id, $rows);

            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                DB::update(
                    "UPDATE orders SET claimed_by = ?, claim_expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id IN ({$placeholders})",
                    [$workerId, $ttlSeconds, ...$ids]
                );
            }

            return $ids;
        });
    }

    private function releaseClaim(string $orderId): void
    {
        DB::table('orders')->where('id', $orderId)->update(['claimed_by' => null, 'claim_expires_at' => null]);
    }

    private function processOne(string $orderId): void
    {
        try {
            $order = DB::table('orders')->where('id', $orderId)->first();
            if (!$order) {
                return;
            }
            Saga::resumeOrder($order);
        } catch (\Throwable $e) {
            $this->error("Error processing order {$orderId}: " . $e->getMessage());
        } finally {
            try {
                $this->releaseClaim($orderId);
            } catch (\Throwable $e) {
                // best-effort, matches worker.js's .catch(() => {})
            }
        }
    }
}
