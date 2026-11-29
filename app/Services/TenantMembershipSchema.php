<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Apply after the authoritative Employment schema has provided the Employee ownership key. */
final class TenantMembershipSchema
{
    public function apply(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Tenant membership requires PostgreSQL.');
        }

        DB::transaction(function (): void {
            Schema::create('tenant_memberships', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->uuid('employee_id')->nullable();
                $table->timestampTz('employee_link_verified_at', 6)->nullable();
                $table->string('state', 16)->default('ended');
                $table->boolean('is_suspended')->default(false);
                $table->boolean('basis_dirty')->default(false);
                $table->timestampTz('next_boundary_at', 6)->nullable();
                $table->timestampTz('authority_until', 6)->nullable();
                $table->unsignedBigInteger('authority_generation')->default(0);

                $table->unique(['user_id', 'tenant_id']);
                $table->unique(['tenant_id', 'id']);
                $table->foreign(['tenant_id', 'employee_id'], 'tenant_memberships_employee_foreign')
                    ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
                $table->index(['tenant_id', 'employee_id', 'user_id'], 'tenant_memberships_employee_lookup');
            });

            DB::unprepared(<<<'SQL'
                ALTER TABLE tenant_memberships
                    ADD CONSTRAINT tenant_memberships_state_values
                        CHECK (state IN ('ended', 'suspended', 'active', 'planned')),
                    ADD CONSTRAINT tenant_memberships_historical_user
                        CHECK (user_id IS NOT NULL OR state = 'ended'),
                    ADD CONSTRAINT tenant_memberships_employee_proof
                        CHECK (employee_link_verified_at IS NULL OR (employee_id IS NOT NULL AND isfinite(employee_link_verified_at))),
                    ADD CONSTRAINT tenant_memberships_boundary
                        CHECK (next_boundary_at IS NULL OR (state <> 'ended' AND isfinite(next_boundary_at))),
                    ADD CONSTRAINT tenant_memberships_authority
                        CHECK (authority_generation >= 0 AND (
                            authority_until IS NULL OR (state = 'active' AND isfinite(authority_until))
                        ));
                CREATE UNIQUE INDEX tenant_memberships_live_employee
                    ON tenant_memberships (tenant_id, employee_id) WHERE user_id IS NOT NULL AND employee_id IS NOT NULL;
                CREATE INDEX tenant_memberships_due
                    ON tenant_memberships (next_boundary_at, id) WHERE next_boundary_at IS NOT NULL;
                CREATE INDEX tenant_memberships_dirty_basis
                    ON tenant_memberships (id) WHERE basis_dirty AND user_id IS NOT NULL;
                SQL);
        });
    }
}
