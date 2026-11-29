<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\CustomerSiteSchema;
use App\Services\EstablishmentSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        app(EstablishmentSchema::class)->apply();
        app(CustomerSiteSchema::class)->apply();
    }

    public function down(): void
    {
        Schema::dropIfExists('sites');
        Schema::dropIfExists('customer_establishments');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('establishment_versions');
        Schema::dropIfExists('establishments');

        DB::statement('DROP FUNCTION IF EXISTS fence_customer_site_parent()');
        DB::statement('DROP FUNCTION IF EXISTS preserve_customer_site_dependents()');
        DB::statement('DROP FUNCTION IF EXISTS enforce_establishment_history()');
    }
};
