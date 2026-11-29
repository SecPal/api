<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Invitations\TenantInvitationService;
use Illuminate\Console\Command;
use Throwable;

final class ProvisionTenantCommand extends Command
{
    protected $signature = 'tenant:provision {--approval= : External bootstrap approval ID} {--name= : Approved Tenant display name}';

    protected $description = 'Provision a Tenant and its initial invitation with an approved bootstrap plan';

    public function handle(TenantInvitationService $invitations): int
    {
        $approval = $this->option('approval');
        $name = $this->option('name');
        try {
            if (is_string($approval) && is_string($name)) {
                $tenantId = $invitations->bootstrap($approval, $name);
                $this->info("Provisioned Tenant {$tenantId}.");

                return self::SUCCESS;
            }
        } catch (Throwable) {
            // The plan and the operation must not be written to console output.
        }

        $this->error('Tenant provisioning was not completed.');

        return self::FAILURE;
    }
}
