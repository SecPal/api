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
        Schema::create('work_endpoint_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('key_digest', 64)->unique();
            $table->text('public_key');
            $table->jsonb('certificate_serials');
            $table->timestampTz('attested_until', 6);
            $table->timestampTz('revoked_at', 6)->nullable();
        });

        Schema::create('work_endpoint_approvals', function (Blueprint $table): void {
            $table->foreignUuid('endpoint_id')->constrained('work_endpoint_keys')->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('action', 96);
            $table->string('scope_key', 96);
            $table->timestampTz('approved_at', 6);
            $table->primary(['endpoint_id', 'tenant_id', 'action', 'scope_key'], 'work_endpoint_approval_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_endpoint_approvals');
        Schema::dropIfExists('work_endpoint_keys');
    }
};
