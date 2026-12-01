<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_endpoint_proof_challenges', function (Blueprint $table): void {
            $table->char('nonce_hash', 64)->primary();
            $table->char('binding_hash', 64);
            $table->timestampTz('expires_at', 6)->index();
            $table->timestampTz('consumed_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_endpoint_proof_challenges');
    }
};
