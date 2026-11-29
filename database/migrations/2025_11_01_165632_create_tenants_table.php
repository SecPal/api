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
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->text('name');
            $table->timestamps();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE tenants ADD CONSTRAINT tenants_name_not_blank CHECK (
                name ~ U&'[^[:space:]\00A0\00AD\034F\061C\115F\1160\17B4\17B5\180E\2000-\200F\202F\205F\2060-\206F\2800\3000\3164\FEFF\FFA0\+01D159\+01D173-\+01D17A\+0E0020]'
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
