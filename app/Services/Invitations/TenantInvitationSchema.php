<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Apply after the authoritative membership schema at functional cutover. */
final class TenantInvitationSchema
{
    public function apply(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Tenant invitations require PostgreSQL.');
        }
        DB::transaction(static function (): void {
            Schema::create('tenant_invitations', static function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->uuid('inviter_membership_id')->nullable();
                $table->uuid('bootstrap_approval_id')->nullable();
                $table->boolean('bound_to_user')->default(false);
                $table->foreignUuid('intended_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->uuid('intended_employee_id')->nullable();
                $table->jsonb('grants');
                $table->timestampTz('created_at', 6);
                $table->timestampTz('expires_at', 6);
                $table->timestampTz('accepted_at', 6)->nullable();
                $table->timestampTz('revoked_at', 6)->nullable();
                $table->uuid('replaces_invitation_id')->nullable()->unique();
                $table->unique(['tenant_id', 'id']);
                $table->foreign(['tenant_id', 'inviter_membership_id'], 'tenant_invitations_inviter_foreign')
                    ->references(['tenant_id', 'id'])->on('tenant_memberships')->restrictOnDelete();
                $table->foreign(['tenant_id', 'intended_employee_id'], 'tenant_invitations_employee_foreign')
                    ->references(['tenant_id', 'id'])->on('employees')->restrictOnDelete();
            });
            DB::unprepared(<<<'SQL'
                ALTER TABLE tenant_invitations
                    ADD CONSTRAINT tenant_invitations_previous_foreign
                        FOREIGN KEY (tenant_id, replaces_invitation_id) REFERENCES tenant_invitations (tenant_id, id),
                    ADD CONSTRAINT tenant_invitations_distinct_replacement CHECK (replaces_invitation_id <> id),
                    ADD CONSTRAINT tenant_invitations_issuer CHECK (
                        (inviter_membership_id IS NULL) <> (bootstrap_approval_id IS NULL)
                    ),
                    ADD CONSTRAINT tenant_invitations_user_binding CHECK (bound_to_user OR intended_user_id IS NULL),
                    ADD CONSTRAINT tenant_invitations_grant_plan CHECK (
                        CASE jsonb_typeof(grants) WHEN 'array'
                            THEN jsonb_array_length(grants) > 0 OR intended_employee_id IS NOT NULL ELSE false END
                    ),
                    ADD CONSTRAINT tenant_invitations_employee_issuer CHECK (
                        intended_employee_id IS NULL OR inviter_membership_id IS NOT NULL
                    ),
                    ADD CONSTRAINT tenant_invitations_lifetime CHECK (
                        isfinite(created_at) AND isfinite(expires_at) AND created_at < expires_at
                        AND (accepted_at IS NULL OR (isfinite(accepted_at) AND accepted_at < expires_at))
                        AND (revoked_at IS NULL OR (isfinite(revoked_at) AND accepted_at IS NULL))
                    );
                CREATE UNIQUE INDEX tenant_invitations_one_bootstrap
                    ON tenant_invitations (tenant_id)
                    WHERE bootstrap_approval_id IS NOT NULL AND replaces_invitation_id IS NULL;
                CREATE UNIQUE INDEX tenant_invitations_one_approval_use
                    ON tenant_invitations (bootstrap_approval_id)
                    WHERE bootstrap_approval_id IS NOT NULL AND replaces_invitation_id IS NULL;

                CREATE OR REPLACE FUNCTION verify_tenant_invitation_approval() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                DECLARE
                    inherited boolean;
                BEGIN
                    IF TG_OP = 'UPDATE' THEN
                        IF ROW(NEW.id, NEW.tenant_id, NEW.inviter_membership_id, NEW.bootstrap_approval_id,
                               NEW.bound_to_user, NEW.intended_employee_id, NEW.grants, NEW.created_at, NEW.expires_at, NEW.replaces_invitation_id)
                           IS DISTINCT FROM
                           ROW(OLD.id, OLD.tenant_id, OLD.inviter_membership_id, OLD.bootstrap_approval_id,
                               OLD.bound_to_user, OLD.intended_employee_id, OLD.grants, OLD.created_at, OLD.expires_at, OLD.replaces_invitation_id)
                           OR (NEW.intended_user_id IS NOT NULL AND NEW.intended_user_id IS DISTINCT FROM OLD.intended_user_id)
                           OR (OLD.accepted_at IS NOT NULL AND NEW.accepted_at IS DISTINCT FROM OLD.accepted_at)
                           OR (OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS DISTINCT FROM OLD.revoked_at)
                        THEN
                            RAISE EXCEPTION 'Tenant invitation approval is immutable' USING ERRCODE = '23514';
                        END IF;
                    ELSIF NEW.replaces_invitation_id IS NOT NULL THEN
                        EXECUTE format(
                            'SELECT EXISTS (
                                SELECT 1 FROM %I.tenant_invitations
                                WHERE tenant_id = $1 AND id = $2 AND accepted_at IS NULL AND revoked_at IS NULL
                                  AND ROW(inviter_membership_id, bootstrap_approval_id, bound_to_user,
                                          intended_user_id, intended_employee_id, grants, expires_at)
                                      IS NOT DISTINCT FROM ROW($3, $4, $5, $6, $7, $8, $9)
                             )', TG_TABLE_SCHEMA
                        ) INTO inherited USING NEW.tenant_id, NEW.replaces_invitation_id, NEW.inviter_membership_id,
                            NEW.bootstrap_approval_id, NEW.bound_to_user, NEW.intended_user_id,
                            NEW.intended_employee_id, NEW.grants, NEW.expires_at;
                        IF NOT inherited THEN
                            RAISE EXCEPTION 'Replacement must inherit the Tenant invitation approval' USING ERRCODE = '23514';
                        END IF;
                    END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER tenant_invitations_approval
                    BEFORE INSERT OR UPDATE ON tenant_invitations
                    FOR EACH ROW EXECUTE FUNCTION verify_tenant_invitation_approval();
                SQL);
        });
    }
}
