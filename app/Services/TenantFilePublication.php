<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Serializes publication and rollback reconciliation for a generated blob path. */
final class TenantFilePublication
{
    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    public function atPath(string $path, callable $operation): mixed
    {
        return DB::transaction(static function () use ($path, $operation): mixed {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            // PostgreSQL releases this lock when the transaction outcome is final.
            // Reconciliation queries the row in a separate statement after that.
            DB::selectFromWriteConnection(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                ['secpal/tenant-file-publication/v1:'.$path],
            );

            return $operation();
        });
    }

    /** @param callable(): void $cleanup */
    public function reconcile(string $path, callable $cleanup): void
    {
        if (DB::transactionLevel() !== 0 && DB::scalar('SHOW transaction_isolation', [], false) !== 'read committed') {
            throw new RuntimeException('File cleanup requires a fresh PostgreSQL snapshot.');
        }

        $this->atPath($path, $cleanup);
    }
}
