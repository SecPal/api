<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\Access\AccessPermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('access_permissions')->insertOrIgnore(['code' => AccessPermissionCatalog::DISCOVER_RECIPIENTS]);
        DB::unprepared(<<<'SQL'
            ALTER TABLE access_assignment_targets
                ADD COLUMN recipient_membership_id uuid NULL,
                ADD CONSTRAINT access_targets_recipient_membership_foreign
                    FOREIGN KEY (tenant_id, recipient_membership_id) REFERENCES tenant_memberships (tenant_id, id)
                    ON DELETE RESTRICT;
            ALTER TABLE access_assignment_targets DROP CONSTRAINT access_assignment_targets_shape;
            ALTER TABLE access_assignment_targets ADD CONSTRAINT access_assignment_targets_shape CHECK (
                CASE scope
                    WHEN 'tenant' THEN num_nonnulls(establishment_id, customer_id, site_id, employee_id, recipient_membership_id) = 0
                    WHEN 'establishment' THEN establishment_id IS NOT NULL AND num_nonnulls(customer_id, site_id, employee_id, recipient_membership_id) = 0
                    WHEN 'customer' THEN customer_id IS NOT NULL AND num_nonnulls(establishment_id, site_id, employee_id, recipient_membership_id) = 0
                    WHEN 'site' THEN site_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, employee_id, recipient_membership_id) = 0
                    WHEN 'linked_employee' THEN num_nonnulls(establishment_id, customer_id, site_id, recipient_membership_id) = 0
                    WHEN 'recipient_membership' THEN recipient_membership_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 0
                    ELSE false
                END
            );
            DROP INDEX access_targets_no_duplicates;
            CREATE UNIQUE INDEX access_targets_no_duplicates ON access_assignment_targets (
                tenant_id, assignment_id, scope, establishment_id, customer_id, site_id, employee_id, recipient_membership_id
            ) NULLS NOT DISTINCT WHERE scope <> 'linked_employee' OR employee_id IS NOT NULL;
            CREATE INDEX access_targets_by_recipient_membership
                ON access_assignment_targets (tenant_id, recipient_membership_id)
                WHERE recipient_membership_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION invalidate_recipient_membership_access_basis() RETURNS trigger
            LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
            BEGIN
                EXECUTE format(
                    'WITH affected AS MATERIALIZED (
                        SELECT holder.id FROM %1$I.tenant_memberships holder
                        WHERE holder.tenant_id = $1 AND holder.id <> $2 AND holder.user_id IS NOT NULL
                          AND EXISTS (
                              SELECT 1 FROM %1$I.access_assignment_targets target
                              JOIN %1$I.access_assignments assignment
                                ON assignment.tenant_id = target.tenant_id AND assignment.id = target.assignment_id
                              WHERE target.tenant_id = $1 AND target.recipient_membership_id = $2
                                AND assignment.membership_id = holder.id AND assignment.revoked_at IS NULL
                                AND (assignment.valid_until IS NULL OR assignment.valid_until > statement_timestamp())
                          )
                        ORDER BY holder.id FOR NO KEY UPDATE
                    )
                    UPDATE %1$I.tenant_memberships holder SET basis_dirty = true FROM affected
                    WHERE holder.id = affected.id AND NOT holder.basis_dirty', TG_TABLE_SCHEMA
                ) USING NEW.tenant_id, NEW.id;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER access_recipient_membership_basis
                AFTER UPDATE OF state, user_id ON tenant_memberships FOR EACH ROW
                WHEN ((OLD.user_id IS NOT NULL AND OLD.state <> 'ended')
                    IS DISTINCT FROM (NEW.user_id IS NOT NULL AND NEW.state <> 'ended'))
                EXECUTE FUNCTION invalidate_recipient_membership_access_basis();
            SQL);
    }

    public function down(): void
    {
        DB::table('access_permissions')->where('code', AccessPermissionCatalog::DISCOVER_RECIPIENTS)->delete();
        DB::unprepared(<<<'SQL'
            DROP TRIGGER access_recipient_membership_basis ON tenant_memberships;
            DROP FUNCTION invalidate_recipient_membership_access_basis();
            DROP INDEX access_targets_by_recipient_membership;
            DROP INDEX access_targets_no_duplicates;
            ALTER TABLE access_assignment_targets DROP CONSTRAINT access_assignment_targets_shape;
            ALTER TABLE access_assignment_targets ADD CONSTRAINT access_assignment_targets_shape CHECK (
                CASE scope
                    WHEN 'tenant' THEN num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 0
                    WHEN 'establishment' THEN establishment_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 1
                    WHEN 'customer' THEN customer_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 1
                    WHEN 'site' THEN site_id IS NOT NULL AND num_nonnulls(establishment_id, customer_id, site_id, employee_id) = 1
                    WHEN 'linked_employee' THEN num_nonnulls(establishment_id, customer_id, site_id) = 0
                    ELSE false
                END
            );
            ALTER TABLE access_assignment_targets DROP COLUMN recipient_membership_id;
            CREATE UNIQUE INDEX access_targets_no_duplicates ON access_assignment_targets (
                tenant_id, assignment_id, scope, establishment_id, customer_id, site_id, employee_id
            ) NULLS NOT DISTINCT WHERE scope <> 'linked_employee' OR employee_id IS NOT NULL;
            SQL);
    }
};
