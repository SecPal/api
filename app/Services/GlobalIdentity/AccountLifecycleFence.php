<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\GlobalIdentity;

use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** The account-wide lock shared by identity operations and membership lifecycle. */
final class AccountLifecycleFence
{
    /**
     * @template T
     *
     * @param  list<string>|Closure(): list<string>  $accounts
     * @param  Closure(list<string>): T  $action
     * @param  positive-int  $attempts
     * @return T
     */
    public function run(array|Closure $accounts, #[SensitiveParameter] Closure $action, int $attempts = 1, bool $wait = true): mixed
    {
        try {
            return DB::transaction(static function () use ($accounts, $action, $wait): mixed {
                try {
                    $ordered = array_unique(array_map(strtolower(...), $accounts instanceof Closure ? $accounts() : $accounts));
                    sort($ordered, SORT_STRING);
                    foreach ($ordered as $account) {
                        $lock = ['global-identity-operation:'.$account];
                        if ($wait) {
                            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', $lock);
                        } elseif (DB::scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', $lock) !== true) {
                            throw new DeadlockException('The account lifecycle transaction must be retried.', 40001);
                        }
                    }

                    return $action($ordered);
                } catch (DeadlockException $failure) {
                    throw self::preserveSerializationRetry($failure);
                }
            }, attempts: $attempts);
        } catch (DeadlockException $failure) {
            throw self::preserveSerializationRetry($failure);
        }
    }

    private static function preserveSerializationRetry(DeadlockException $failure): DeadlockException
    {
        // Laravel's nested transaction wrapper drops string SQLSTATEs.
        if ((string) $failure->getPrevious()?->getCode() === '40001') {
            return new DeadlockException('The account lifecycle transaction must be retried.', 40001);
        }

        return $failure;
    }
}
