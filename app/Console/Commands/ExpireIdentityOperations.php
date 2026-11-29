<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeliverGlobalIdentityOperation;
use App\Models\GlobalIdentityOperation;
use App\Services\GlobalIdentity\GlobalIdentityOperationService;
use App\Services\GlobalIdentity\GlobalIdentityTerminalReason;
use Illuminate\Console\Command;
use Throwable;

final class ExpireIdentityOperations extends Command
{
    protected $signature = 'identity:expire-operations {--dispatch-pending-invitations : Recover committed invitation delivery}';

    protected $description = 'Release expired identity proof and pending email reservations';

    public function handle(GlobalIdentityOperationService $operations): int
    {
        GlobalIdentityOperation::query()->where('expires_at', '<=', now())
            ->outstanding()
            ->lazyById()->each(static function (GlobalIdentityOperation $operation) use ($operations): void {
                $operations->invalidate($operation->id, GlobalIdentityTerminalReason::Expired);
            });
        if ($this->option('dispatch-pending-invitations')) {
            $dueBefore = now()->subMinute();
            $pending = GlobalIdentityOperation::query()->pendingInvitationPublication($dueBefore)
                ->orderBy('updated_at')->orderBy('id')->limit(100)->get(['id']);
            try {
                foreach ($pending as $operation) {
                    DeliverGlobalIdentityOperation::publishInvitation($operation->id, $dueBefore);
                }
            } catch (Throwable) {
                $this->error('Pending invitation delivery could not be recovered.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
