<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\GlobalIdentityKeyException;
use App\Models\GlobalIdentityOperation;
use App\Services\GlobalIdentity\GlobalIdentityDeliveryWorker;
use App\Services\GlobalIdentity\GlobalIdentityOperationContext;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeliverGlobalIdentityOperation implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $operationId)
    {
        if (! GlobalIdentityOperationContext::isCanonicalId($operationId)) {
            throw new GlobalIdentityKeyException('Invalid global identity operation identifier.');
        }
        $this->afterCommit();
    }

    public function handle(GlobalIdentityDeliveryWorker $worker): void
    {
        $worker->deliver($this->operationId);
    }

    /** The committed invitation operation remains the source for delivery recovery. */
    public static function dispatchInvitation(string $operationId): void
    {
        $publish = static function () use ($operationId): void {
            try {
                self::publishInvitation($operationId);
            } catch (Throwable) {
                Log::warning('Invitation delivery remains pending.', ['operation_id' => $operationId]);
            }
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($publish);
        } else {
            $publish();
        }
    }

    /** Publish on the canonical PostgreSQL queue together with the operation's publication state. */
    public static function publishInvitation(string $operationId, ?CarbonInterface $dueBefore = null): void
    {
        $job = new self($operationId);
        DB::transaction(static function () use ($job, $dueBefore): void {
            $updated = GlobalIdentityOperation::query()->whereKey($job->operationId)
                ->pendingInvitationPublication($dueBefore)->update(['delivery_enqueued' => true]);
            if ($updated === 1) {
                // Insert into the same PostgreSQL transaction. A worker can
                // see the job only after both writes commit.
                app(Dispatcher::class)->dispatch($job->onConnection('database')->beforeCommit());
            }
        });
    }
}
