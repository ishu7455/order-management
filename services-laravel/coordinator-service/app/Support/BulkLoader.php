<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Streams orders_bulk.csv row by row (never loading the whole file into
 * memory) and inserts each order as PENDING. Uses insertOrIgnore keyed on
 * the CSV's order_id, so re-loading the same file is a no-op for rows
 * already present. Existing orders (any status) are left untouched.
 */
class BulkLoader
{
    private const BATCH_SIZE = 500;

    public static function bulkLoad(string $filePath): array
    {
        if (!is_readable($filePath)) {
            throw new \RuntimeException("Cannot read file: {$filePath}");
        }

        $handle = fopen($filePath, 'r');
        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);
            return ['totalRead' => 0, 'totalInserted' => 0];
        }
        $header = array_map('trim', $header);

        $totalRead = 0;
        $totalInserted = 0;
        $batch = [];

        $flush = function () use (&$batch, &$totalInserted) {
            if (empty($batch)) {
                return;
            }
            $toInsert = $batch;
            $batch = [];
            $totalInserted += DB::table('orders')->insertOrIgnore($toInsert);
        };

        while (($row = fgetcsv($handle)) !== false) {
            $record = array_combine($header, array_map('trim', $row));
            $totalRead++;
            $now = now();
            $batch[] = [
                'id' => $record['order_id'],
                'customer' => "customer-{$record['order_id']}",
                'sku' => $record['sku'],
                'qty' => (int) $record['qty'],
                'amount' => $record['amount'],
                'address' => "address-{$record['order_id']}",
                'fail_at' => $record['fail_at'] !== '' ? $record['fail_at'] : null,
                'comp_fail_at' => $record['comp_fail_at'] !== '' ? $record['comp_fail_at'] : null,
                'status' => 'PENDING',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (count($batch) >= self::BATCH_SIZE) {
                $flush();
            }
        }
        $flush();
        fclose($handle);

        return ['totalRead' => $totalRead, 'totalInserted' => $totalInserted];
    }
}
