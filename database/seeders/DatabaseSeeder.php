<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Tenant;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\GlobalIdentity\GlobalIdentityAccounts;
use App\Services\TenantMembershipService;
use App\Services\TenantProvisioner;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use SensitiveParameter;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        if (app()->environment('local', 'testing', 'demo')) {
            app(TenantProvisioner::class)->setup('SecPal development tenant');
        }

        $this->call(OnboardingFormTemplatesSeeder::class);
        if (app()->environment('local', 'staging', 'testing', 'demo')) {
            $this->call(AddressDataSeeder::class);
        }
    }

    public function seedPreviewAccount(#[SensitiveParameter] string $password): void
    {
        if (! app()->environment('local', 'testing', 'demo')) {
            throw new LogicException('Synthetic accounts require a development environment.');
        }

        app(TenantProvisioner::class)->setup('SecPal development tenant');
        $tenant = Tenant::query()->oldest('id')->firstOrFail();
        $accounts = app(GlobalIdentityAccounts::class);
        $records = app(TenantMembershipRepository::class);
        $existing = $accounts->find('test@example.com');
        if ($existing !== null) {
            $links = $records->forUser($existing->id);
            if ($links->count() !== 1 || $links->first()?->tenant_id !== $tenant->id) {
                throw new LogicException('The synthetic identity is outside the development Tenant.');
            }

            return;
        }

        $user = $accounts->create((new User)->forceFill([
            'name' => 'Test User',
            'password' => $password,
            'email_verified_at' => now(),
        ]), 'test@example.com');
        $membership = app(TenantMembershipService::class)->link($tenant->id, $user->id, null);
        $assignments = app(AccessAssignmentRepository::class);
        $at = now()->toImmutable();
        foreach (AccessPermissionCatalog::codes() as $permission) {
            if (AccessPermissionCatalog::applies($permission, AccessScopeType::Tenant)) {
                $assignments->issue($membership, null,
                    AccessAssignmentInput::permission($permission, [AccessScope::tenant()], $at, null), []);
            }
        }
        DB::afterCommit(static fn () => Log::info('Synthetic preview identity provisioned.', [
            'tenant_id' => $membership->tenant_id,
            'membership_id' => $membership->id,
        ]));
    }
}
