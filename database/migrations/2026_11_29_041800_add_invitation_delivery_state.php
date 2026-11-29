<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('global_identity_operations', function (Blueprint $table): void {
            $table->boolean('delivery_enqueued')->default(false);
            $table->bigInteger('delivery_recipient_email_version')->nullable();
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE global_identity_operations
                ADD CONSTRAINT global_identity_operation_attempt_recipient CHECK (
                    (delivery_recipient_email_version IS NOT NULL)
                        = (delivery_attempt_id IS NOT NULL AND operation_type = 'invitation' AND user_id IS NOT NULL)
                    AND (delivery_recipient_email_version IS NULL OR delivery_recipient_email_version > 0)
                ),
                ADD CONSTRAINT global_identity_invitation_publication CHECK (
                    NOT delivery_enqueued OR operation_type = 'invitation'
                );

            CREATE INDEX global_identity_invitation_publication_pending ON global_identity_operations (updated_at, id)
                WHERE operation_type = 'invitation' AND NOT quarantined AND NOT delivery_enqueued
                    AND (delivery_state = 'pending'
                        OR (delivery_state = 'retryable_failed' AND last_delivery_error_class = 'recipient_changed'));

            CREATE FUNCTION global_identity_attempt_recipient_immutable() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.delivery_attempt_id IS NOT NULL AND NEW.delivery_attempt_id IS NOT NULL
                    AND NEW.delivery_recipient_email_version IS DISTINCT FROM OLD.delivery_recipient_email_version
                THEN
                    RAISE EXCEPTION 'Global identity attempt recipient is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END
            $$;

            CREATE TRIGGER global_identity_attempt_recipient_binding
            BEFORE UPDATE OF delivery_recipient_email_version ON global_identity_operations FOR EACH ROW
            EXECUTE FUNCTION global_identity_attempt_recipient_immutable();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER global_identity_attempt_recipient_binding ON global_identity_operations;
            DROP FUNCTION global_identity_attempt_recipient_immutable();
            DROP INDEX global_identity_invitation_publication_pending;
            ALTER TABLE global_identity_operations
                DROP CONSTRAINT global_identity_invitation_publication,
                DROP CONSTRAINT global_identity_operation_attempt_recipient;
            SQL);
        Schema::table('global_identity_operations', function (Blueprint $table): void {
            $table->dropColumn(['delivery_enqueued', 'delivery_recipient_email_version']);
        });
    }
};
