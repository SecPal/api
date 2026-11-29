<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Install after the authoritative TenantMembership and organizational target tables. */
final class AccessAssignmentSchema
{
    public function apply(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Access assignments require PostgreSQL.');
        }

        DB::transaction(function (): void {
            Schema::create('access_permissions', fn (Blueprint $table) => $table->string('code', 96)->primary());
            DB::table('access_permissions')->insert(array_map(
                static fn (string $code): array => ['code' => $code],
                AccessPermissionCatalog::codes(),
            ));

            Schema::create('access_roles', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->string('name');
                $table->unique(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'name']);
            });

            Schema::create('access_role_permissions', function (Blueprint $table): void {
                $table->foreignId('tenant_id');
                $table->uuid('role_id');
                $table->string('permission', 96);
                $table->primary(['tenant_id', 'role_id', 'permission']);
                $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('access_roles')->restrictOnDelete();
                $table->foreign('permission')->references('code')->on('access_permissions')->restrictOnDelete();
            });

            Schema::create('access_assignments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id');
                $table->uuid('membership_id');
                $table->uuid('granted_by_membership_id')->nullable();
                $table->string('permission', 96)->nullable();
                $table->uuid('role_id')->nullable();
                $table->jsonb('role_permission_ceiling')->nullable();
                $table->timestampTz('valid_from', 6);
                $table->timestampTz('valid_until', 6)->nullable();
                $table->timestampTz('revoked_at', 6)->nullable();
                $table->timestampTz('expiry_recorded_at', 6)->nullable();
                $table->unique(['tenant_id', 'id']);
                $table->index(['tenant_id', 'membership_id', 'valid_from']);
                $table->foreign(['tenant_id', 'membership_id'])->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();
                $table->foreign(['tenant_id', 'granted_by_membership_id'], 'access_assignments_grantor_foreign')
                    ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();
                $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('access_roles')->restrictOnDelete();
                $table->foreign('permission')->references('code')->on('access_permissions')->restrictOnDelete();
            });

            Schema::create('access_assignment_targets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id');
                $table->uuid('assignment_id');
                $table->string('scope', 24);
                $table->uuid('establishment_id')->nullable();
                $table->uuid('customer_id')->nullable();
                $table->uuid('site_id')->nullable();
                $table->uuid('employee_id')->nullable();
                $table->foreign(['tenant_id', 'assignment_id'])->references(['tenant_id', 'id'])->on('access_assignments')->restrictOnDelete();
                $table->foreign(['tenant_id', 'establishment_id'], 'access_targets_establishment_foreign')
                    ->references(['tenant_id', 'id'])->on('establishments')->restrictOnDelete();
                $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
                $table->foreign(['tenant_id', 'site_id'])->references(['tenant_id', 'id'])->on('sites')->restrictOnDelete();
            });

            DB::unprepared(<<<'SQL'
                ALTER TABLE access_assignments ADD CONSTRAINT access_assignments_permission_or_role CHECK (
                    (permission IS NOT NULL AND role_id IS NULL AND role_permission_ceiling IS NULL)
                    OR (permission IS NULL AND role_id IS NOT NULL AND role_permission_ceiling IS NOT NULL
                        AND jsonb_typeof(role_permission_ceiling) = 'array')
                ), ADD CONSTRAINT access_assignments_valid_interval CHECK (
                    isfinite(valid_from) AND (valid_until IS NULL OR (isfinite(valid_until) AND valid_until > valid_from))
                );
                CREATE INDEX access_assignments_due ON access_assignments (valid_until, id)
                    WHERE valid_until IS NOT NULL AND revoked_at IS NULL AND expiry_recorded_at IS NULL;
                CREATE INDEX access_assignments_by_role ON access_assignments (tenant_id, role_id)
                    WHERE role_id IS NOT NULL AND revoked_at IS NULL;

                ALTER TABLE access_assignment_targets ADD CONSTRAINT access_targets_employee_foreign
                    FOREIGN KEY (tenant_id, employee_id) REFERENCES employees (tenant_id, id)
                    ON DELETE SET NULL (employee_id),
                ADD CONSTRAINT access_assignment_targets_shape CHECK (
                    CASE scope
                        WHEN 'tenant' THEN num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 0
                        WHEN 'establishment' THEN establishment_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 1
                        WHEN 'customer' THEN customer_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 1
                        WHEN 'site' THEN site_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 1
                        WHEN 'linked_employee' THEN num_nonnulls(establishment_id, customer_id, site_id) = 0
                        ELSE false
                    END
                );
                CREATE UNIQUE INDEX access_targets_no_duplicates ON access_assignment_targets (
                    tenant_id, assignment_id, scope, establishment_id, customer_id, site_id, employee_id
                ) NULLS NOT DISTINCT WHERE scope <> 'linked_employee' OR employee_id IS NOT NULL;
                CREATE INDEX access_targets_by_establishment ON access_assignment_targets (tenant_id, establishment_id)
                    WHERE establishment_id IS NOT NULL;
                CREATE INDEX access_targets_by_customer ON access_assignment_targets (tenant_id, customer_id)
                    WHERE customer_id IS NOT NULL;
                CREATE INDEX access_targets_by_site ON access_assignment_targets (tenant_id, site_id)
                    WHERE site_id IS NOT NULL;
                CREATE INDEX access_targets_by_employee ON access_assignment_targets (tenant_id, employee_id)
                    WHERE employee_id IS NOT NULL;

                CREATE OR REPLACE FUNCTION fence_access_role_permissions() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                DECLARE
                    owner_tenant bigint;
                    owner_role uuid;
                    changed_at timestamptz;
                BEGIN
                    IF TG_OP = 'UPDATE' AND (OLD.tenant_id, OLD.role_id) IS DISTINCT FROM (NEW.tenant_id, NEW.role_id) THEN
                        RAISE EXCEPTION 'Access role permission ownership is immutable' USING ERRCODE = '23514';
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        owner_tenant := OLD.tenant_id;
                        owner_role := OLD.role_id;
                    ELSE
                        owner_tenant := NEW.tenant_id;
                        owner_role := NEW.role_id;
                    END IF;
                    EXECUTE format('UPDATE %I.access_roles SET name = name WHERE tenant_id = $1 AND id = $2', TG_TABLE_SCHEMA)
                        USING owner_tenant, owner_role;
                    changed_at := clock_timestamp();
                    EXECUTE format(
                        'WITH affected AS MATERIALIZED (
                            SELECT membership.id FROM %1$I.tenant_memberships membership
                            WHERE membership.tenant_id = $1 AND membership.user_id IS NOT NULL
                              AND EXISTS (
                                SELECT 1 FROM %1$I.access_assignments assignment
                                WHERE assignment.tenant_id = $1 AND assignment.membership_id = membership.id
                                  AND assignment.role_id = $2 AND assignment.revoked_at IS NULL
                                  AND (assignment.valid_until IS NULL OR assignment.valid_until > $3)
                              )
                            ORDER BY membership.id FOR NO KEY UPDATE
                         )
                         UPDATE %1$I.tenant_memberships membership SET basis_dirty = true FROM affected
                         WHERE membership.id = affected.id AND NOT membership.basis_dirty', TG_TABLE_SCHEMA
                    ) USING owner_tenant, owner_role, changed_at;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER access_role_permissions_fence
                    BEFORE INSERT OR UPDATE OR DELETE ON access_role_permissions
                    FOR EACH ROW EXECUTE FUNCTION fence_access_role_permissions();

                CREATE OR REPLACE FUNCTION invalidate_access_target_basis() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                DECLARE
                    target_column text;
                    target_id uuid;
                    changed_at timestamptz := clock_timestamp();
                BEGIN
                    CASE TG_TABLE_NAME
                        WHEN 'establishment_versions' THEN target_column := 'establishment_id'; target_id := NEW.establishment_id;
                        WHEN 'customers' THEN target_column := 'customer_id'; target_id := NEW.id;
                        WHEN 'sites' THEN target_column := 'site_id'; target_id := NEW.id;
                        WHEN 'employees' THEN target_column := 'employee_id'; target_id := NEW.id;
                    END CASE;
                    EXECUTE format(
                        'WITH affected AS MATERIALIZED (
                            SELECT membership.id FROM %1$I.tenant_memberships membership
                            WHERE membership.tenant_id = $1 AND membership.user_id IS NOT NULL
                              AND (
                                ($3 AND membership.employee_id = $2 AND EXISTS (
                                    SELECT 1 FROM %1$I.employment_periods period
                                    WHERE period.tenant_id = $1 AND period.employee_id = $2
                                      AND (period.valid_until IS NULL OR period.valid_until > $4)
                                ))
                                OR EXISTS (
                                    SELECT 1 FROM %1$I.access_assignment_targets target
                                    JOIN %1$I.access_assignments assignment
                                        ON assignment.tenant_id = target.tenant_id AND assignment.id = target.assignment_id
                                    WHERE target.tenant_id = $1 AND target.%2$I = $2
                                      AND assignment.membership_id = membership.id AND assignment.revoked_at IS NULL
                                      AND (assignment.valid_until IS NULL OR assignment.valid_until > $4)
                                )
                              )
                            ORDER BY membership.id FOR NO KEY UPDATE
                         )
                         UPDATE %1$I.tenant_memberships membership SET basis_dirty = true FROM affected
                         WHERE membership.id = affected.id AND NOT membership.basis_dirty', TG_TABLE_SCHEMA, target_column
                    ) USING NEW.tenant_id, target_id, TG_TABLE_NAME = 'employees', changed_at;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER access_establishment_basis
                    AFTER INSERT ON establishment_versions FOR EACH ROW WHEN (NEW.is_closed)
                    EXECUTE FUNCTION invalidate_access_target_basis();
                CREATE TRIGGER access_customer_basis
                    AFTER UPDATE OF deleted_at ON customers FOR EACH ROW WHEN (OLD.deleted_at IS DISTINCT FROM NEW.deleted_at)
                    EXECUTE FUNCTION invalidate_access_target_basis();
                CREATE TRIGGER access_site_basis
                    AFTER UPDATE OF deleted_at ON sites FOR EACH ROW WHEN (OLD.deleted_at IS DISTINCT FROM NEW.deleted_at)
                    EXECUTE FUNCTION invalidate_access_target_basis();
                CREATE TRIGGER access_employee_basis
                    AFTER UPDATE OF deleted_at ON employees FOR EACH ROW WHEN (OLD.deleted_at IS DISTINCT FROM NEW.deleted_at)
                    EXECUTE FUNCTION invalidate_access_target_basis();
                SQL);
        });
    }
}
