<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Support\CustomerDuplicateGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Apply on the clean baseline after installing the authoritative flat Establishment schema. */
final class CustomerSiteSchema
{
    public const SITE_VALIDITY = 'sites_valid_calendar_window';

    public function apply(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Customer and site ownership requires PostgreSQL.');
        }

        DB::transaction(function (): void {
            Schema::create('customers', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->string('customer_number');
                $table->string('name');
                $table->string('vat_id', 32)->nullable();
                $table->jsonb('billing_address');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->softDeletes();
                $table->unique(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'customer_number'], 'unique_tenant_customer_number');
                $table->index(['tenant_id', 'name']);
                $table->index(['tenant_id', 'is_active']);
            });
            CustomerDuplicateGuard::addNormalizedColumns();
            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX customers_tenant_vat_normalized_unique
                    ON customers (tenant_id, vat_id_normalized) WHERE vat_id_normalized IS NOT NULL
                SQL);
            DB::statement(sprintf(<<<'SQL'
                CREATE UNIQUE INDEX customers_tenant_name_address_normalized_unique
                    ON customers (tenant_id, name_billing_address_normalized, %s)
                SQL, CustomerDuplicateGuard::NORMALIZED_HOUSE_NUMBER));

            Schema::create('customer_establishments', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->uuid('customer_id');
                $table->uuid('establishment_id');
                $table->text('contact_name_enc')->nullable();
                $table->text('phone_enc')->nullable();
                $table->text('email_enc')->nullable();
                $table->text('comments_enc')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->foreign(['tenant_id', 'customer_id'], 'customer_establishments_tenant_customer_foreign')
                    ->references(['tenant_id', 'id'])->on('customers')->cascadeOnDelete();
                $table->foreign(['tenant_id', 'establishment_id'], 'customer_establishments_tenant_establishment_foreign')
                    ->references(['tenant_id', 'id'])->on('establishments')->restrictOnDelete();
                $table->unique(['tenant_id', 'customer_id', 'establishment_id'], 'customer_establishments_tenant_customer_establishment_unique');
            });

            Schema::create('sites', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->uuid('customer_id');
                $table->uuid('establishment_id');
                $table->string('site_number');
                $table->string('name');
                $table->enum('type', ['permanent', 'temporary'])->default('permanent');
                $table->jsonb('address');
                $table->text('contact_enc')->nullable();
                $table->text('access_instructions_enc')->nullable();
                $table->text('notes_enc')->nullable();
                $table->text('metadata_enc')->nullable();
                $table->boolean('is_active')->default(true);
                $table->date('valid_from')->nullable();
                $table->date('valid_until')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->unique(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'site_number'], 'unique_tenant_site_number');
                $table->index(['tenant_id', 'customer_id']);
                $table->index(['tenant_id', 'establishment_id']);
                $table->index(['tenant_id', 'type', 'is_active']);
                $table->foreign(['tenant_id', 'customer_id', 'establishment_id'], 'sites_tenant_customer_establishment_foreign')
                    ->references(['tenant_id', 'customer_id', 'establishment_id'])->on('customer_establishments')->restrictOnDelete();
            });

            DB::statement(sprintf(<<<'SQL'
                ALTER TABLE sites ADD CONSTRAINT %s
                CHECK (valid_from IS NULL OR valid_until IS NULL OR valid_until >= valid_from)
                SQL, self::SITE_VALIDITY));
        });
    }

    /** Apply after creating the retained cost-center relation and its Site target. */
    public function constrainCostCenters(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE cost_centers
                DROP CONSTRAINT IF EXISTS cost_centers_site_id_foreign,
                ADD CONSTRAINT cost_centers_tenant_site_foreign
                    FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id) ON DELETE CASCADE
            SQL);
    }
}
