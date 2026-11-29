<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Installed with the authoritative membership schema at functional cutover. */
final class MembershipContextSchema
{
    public function apply(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Membership context requires PostgreSQL.');
        }
        DB::transaction(function (): void {
            Schema::table('users', static function (Blueprint $table): void {
                $table->string('membership_preference', 16)->default(MembershipPreference::Ask->value);
            });
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_membership_preference CHECK (membership_preference IN ('ask', 'resume_last'))");
            foreach (['sessions', 'personal_access_tokens'] as $credentialTable) {
                Schema::table($credentialTable, static function (Blueprint $table): void {
                    $table->uuid('membership_generation')->nullable()->unique();
                    $table->foreignUuid('membership_id')->nullable()->constrained('tenant_memberships')->nullOnDelete();
                });
            }
            Schema::table('sessions', static function (Blueprint $table): void {
                $table->unsignedInteger('membership_expires_at')->nullable();
            });
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION invalidate_lost_membership_context() RETURNS trigger
                LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
                BEGIN
                    EXECUTE format(
                        'UPDATE %I.sessions SET membership_generation = NULL, membership_id = NULL, membership_expires_at = NULL
                         WHERE membership_id = $1 AND user_id = $2', TG_TABLE_SCHEMA
                    ) USING OLD.id, OLD.user_id;
                    EXECUTE format(
                        'UPDATE %I.personal_access_tokens SET membership_generation = NULL, membership_id = NULL
                         WHERE membership_id = $1 AND tokenable_id = $2', TG_TABLE_SCHEMA
                    ) USING OLD.id, OLD.user_id;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER lost_membership_context
                    AFTER UPDATE OF state, user_id, authority_generation ON tenant_memberships
                    FOR EACH ROW
                    WHEN (OLD.state = 'active' AND (NEW.state <> 'active'
                        OR OLD.user_id IS DISTINCT FROM NEW.user_id
                        OR OLD.authority_generation <> NEW.authority_generation))
                    EXECUTE FUNCTION invalidate_lost_membership_context();
                SQL);
        });
    }
}
