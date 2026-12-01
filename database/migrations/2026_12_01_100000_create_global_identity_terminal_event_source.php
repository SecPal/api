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
        Schema::table('global_identity_operations', static function (Blueprint $table): void {
            $table->uuid('terminal_incident_id')->nullable();
        });

        DB::unprepared(<<<'SQL'
            CREATE TABLE global_identity_terminal_event_head (
                id integer PRIMARY KEY CHECK (id = 1),
                last_sequence bigint NOT NULL CHECK (last_sequence >= 0)
            );

            INSERT INTO global_identity_terminal_event_head (id, last_sequence) VALUES (1, 0);

            CREATE TABLE global_identity_terminal_events (
                sequence bigint PRIMARY KEY CHECK (sequence > 0),
                operation_id uuid NOT NULL,
                state text NOT NULL CHECK (state IN ('delivered', 'terminal')),
                delivery_key_id uuid NOT NULL,
                delivery_key_version bigint NOT NULL CHECK (delivery_key_version > 0),
                recorded_at bigint NOT NULL CHECK (recorded_at > 0),
                incident_reference uuid
            );

            CREATE OR REPLACE FUNCTION capture_global_identity_terminal_event() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                event_sequence bigint;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.delivery_state = OLD.delivery_state THEN
                    RETURN NEW;
                END IF;

                -- Reconciliation applies independently retained facts, not new delivery outcomes.
                IF NEW.terminal_reason IS NOT DISTINCT FROM 'restore_tombstone' THEN
                    RETURN NEW;
                END IF;

                -- A row lock at deferred constraint evaluation orders committed batches.
                -- Unlike nextval(), this allocation is reverted with the operation.
                UPDATE global_identity_terminal_event_head
                   SET last_sequence = last_sequence + 1
                 WHERE id = 1
                 RETURNING last_sequence INTO STRICT event_sequence;

                INSERT INTO global_identity_terminal_events (
                    sequence, operation_id, state, delivery_key_id, delivery_key_version,
                    recorded_at, incident_reference
                ) VALUES (
                    event_sequence, NEW.id, NEW.delivery_state, NEW.delivery_key_id, NEW.delivery_key_version,
                    floor(extract(epoch from clock_timestamp()))::bigint,
                    coalesce(NEW.terminal_incident_id, NEW.incident_id)
                );
                RETURN NEW;
            END
            $$;

            CREATE CONSTRAINT TRIGGER global_identity_terminal_event_capture
            AFTER INSERT OR UPDATE ON global_identity_operations
            DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
            WHEN (NEW.delivery_state IN ('delivered', 'terminal'))
            EXECUTE FUNCTION capture_global_identity_terminal_event();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER global_identity_terminal_event_capture ON global_identity_operations;
            DROP FUNCTION capture_global_identity_terminal_event();
            DROP TABLE global_identity_terminal_events, global_identity_terminal_event_head;
            SQL);
        Schema::table('global_identity_operations', static function (Blueprint $table): void {
            $table->dropColumn('terminal_incident_id');
        });
    }
};
