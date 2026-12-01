<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Repositories\NativeCredentialAdoptionRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\TenantMembershipService;
use Illuminate\Console\Command;

final class ReconcileTenantMemberships extends Command
{
    protected $signature = 'tenant:reconcile-memberships';

    protected $description = 'Reconcile due membership bases and retire unassigned global Users';

    public function handle(TenantMembershipService $memberships, AccessAssignmentService $assignments, NativeCredentialAdoptionRepository $adoptions): int
    {
        $assignments->recordDueExpiries();
        $processed = $memberships->reconcileDue();
        $adoptions->expirePreparations();
        $this->info("Reconciled {$processed} membership changes.");

        return self::SUCCESS;
    }
}
