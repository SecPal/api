<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_submission_files', function (Blueprint $table): void {
            $table->string('idempotency_key', 64)->nullable()->after('document_subtype');
            $table->char('content_fingerprint', 64)->nullable()->after('idempotency_key');
        });

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX onboarding_submission_files_idempotency_unique
            ON onboarding_submission_files (tenant_id, idempotency_key)
            WHERE idempotency_key IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS onboarding_submission_files_idempotency_unique');

        Schema::table('onboarding_submission_files', function (Blueprint $table): void {
            $table->dropColumn(['idempotency_key', 'content_fingerprint']);
        });
    }
};
