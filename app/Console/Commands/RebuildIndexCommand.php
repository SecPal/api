<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Services\TenantKekRegistry;
use App\Traits\NormalizesPersonFields;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

/**
 * Rebuild blind indexes for a specific tenant.
 *
 * This command:
 * 1. Loads all Person records for the tenant
 * 2. Decrypts email_enc and phone_enc
 * 3. Regenerates blind indexes using the current idx_key
 * 4. Updates the Person records
 *
 * Use cases:
 * - After idx_key rotation
 * - After index corruption
 * - After normalization rules change
 */
class RebuildIndexCommand extends Command
{
    use NormalizesPersonFields;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'idx:rebuild {tenant : The functional Tenant ID}
                            {--dry-run : Authenticate inputs without changing indexes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rebuild blind indexes for a specific tenant';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tenantId = Tenant::parseId($this->argument('tenant'));
        if ($tenantId === null) {
            $this->error('The tenant argument must be a single tenant ID.');

            return Command::FAILURE;
        }

        $this->info("Rebuilding blind indexes for tenant {$tenantId}...");

        $dryRun = $this->option('dry-run') === true;
        try {
            [$persons, $employees] = app(TenantKekRegistry::class)->withLease(function () use ($tenantId, $dryRun): array {
                $key = TenantKey::forTenant($tenantId);
                $indexKey = $key->unwrapIdxKey();
                sodium_memzero($indexKey);

                $persons = 0;
                foreach (Person::where('tenant_id', $tenantId)->lockForUpdate()->lazyById() as $person) {
                    $email = $person->email_enc;
                    $phone = $person->phone_enc;
                    $person->email_idx = base64_encode($key->generateBlindIndex($this->normalizeEmail($email)));
                    $person->phone_idx = base64_encode($key->generateBlindIndex($this->normalizePhone($phone)));
                    if (! $dryRun) {
                        $person->saveQuietly();
                    }
                    $persons++;
                }

                $employees = 0;
                foreach (Employee::withTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->lazyById() as $employee) {
                    $email = $employee->email;
                    $employee->email_idx = $email === null ? null : Employee::emailBlindIndex($tenantId, $email);
                    if (! $dryRun) {
                        $employee->saveQuietly();
                    }
                    $employees++;
                }

                return [$persons, $employees];
            }, exclusive: true);

            $this->info($dryRun ? "Authenticated indexes for {$persons} record(s)" : "Rebuilt indexes for {$persons} record(s)");
            $this->info("Employee contact indexes processed: {$employees}");

            return Command::SUCCESS;
        } catch (ModelNotFoundException) {
            $this->error("Tenant {$tenantId} not found.");
        } catch (Throwable) {
            $this->error('Index rebuild failed. Verify the tenant index state before retrying.');
        }

        return Command::FAILURE;
    }
}
