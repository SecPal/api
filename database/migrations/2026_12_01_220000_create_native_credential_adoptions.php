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
        Schema::create('native_credential_adoptions', static function (Blueprint $table): void {
            $table->foreignId('credential_id')->primary()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->uuid('revision');
            $table->uuid('withdrawn_revision')->nullable();
            $table->uuid('confirmed_revision')->nullable();
            $table->uuid('confirmed_generation')->nullable();
            $table->unsignedBigInteger('candidate_id')->nullable()->unique();
            $table->string('candidate_verifier', 64)->nullable();
            $table->uuid('predecessor_generation')->nullable();
            $table->uuid('target_id')->nullable();
            $table->unsignedBigInteger('target_generation')->nullable();
            $table->timestampTz('prepare_expires_at')->nullable()->index();
            $table->timestampTz('credential_expires_at')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE native_credential_adoptions ADD CONSTRAINT native_credential_adoptions_shape CHECK (
                ((confirmed_revision IS NULL) = (confirmed_generation IS NULL)) AND
                (
                    (candidate_id IS NULL AND candidate_verifier IS NULL AND predecessor_generation IS NULL
                        AND target_id IS NULL AND target_generation IS NULL AND prepare_expires_at IS NULL
                        AND credential_expires_at IS NULL)
                    OR
                    (candidate_id IS NOT NULL AND candidate_id <> credential_id AND candidate_verifier IS NOT NULL
                        AND predecessor_generation IS NOT NULL AND target_id IS NOT NULL
                        AND target_generation IS NOT NULL AND prepare_expires_at IS NOT NULL
                        AND (credential_expires_at IS NULL OR prepare_expires_at <= credential_expires_at))
                )
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('native_credential_adoptions');
    }
};
