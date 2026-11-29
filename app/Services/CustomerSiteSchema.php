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

    public const DEPENDENCY_CONFLICT = 'customer_site_dependency_conflict';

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

            $this->installRelationshipFences();
        });
    }

    private function installRelationshipFences(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fence_customer_site_parent() RETURNS trigger
            LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
            DECLARE
                owner_id uuid;
            BEGIN
                -- Touch the parent under the same scoped key as its deletion.
                -- Concurrent deletion with an older snapshot must retry.
                CASE TG_TABLE_NAME
                    WHEN 'customer_establishments' THEN
                        IF TG_OP = 'UPDATE' THEN
                            IF (OLD.tenant_id, OLD.customer_id, OLD.establishment_id)
                                IS DISTINCT FROM (NEW.tenant_id, NEW.customer_id, NEW.establishment_id) THEN
                                RAISE EXCEPTION 'Customer relationship ownership is immutable' USING ERRCODE = '23514';
                            END IF;
                            RETURN NEW;
                        END IF;
                        EXECUTE format(
                            'UPDATE %I.customers SET deleted_at = deleted_at
                             WHERE tenant_id = $1 AND id = $2 AND deleted_at IS NULL RETURNING id',
                            TG_TABLE_SCHEMA
                        ) INTO owner_id USING NEW.tenant_id, NEW.customer_id;
                    WHEN 'sites' THEN
                        IF NEW.deleted_at IS NOT NULL THEN
                            RETURN NEW;
                        END IF;
                        IF TG_OP = 'UPDATE' AND OLD.deleted_at IS NULL
                            AND (OLD.tenant_id, OLD.customer_id, OLD.establishment_id)
                                IS NOT DISTINCT FROM (NEW.tenant_id, NEW.customer_id, NEW.establishment_id) THEN
                            RETURN NEW;
                        END IF;
                        EXECUTE format(
                            'UPDATE %I.customer_establishments SET deleted_at = deleted_at
                             WHERE tenant_id = $1 AND customer_id = $2 AND establishment_id = $3
                               AND deleted_at IS NULL RETURNING id',
                            TG_TABLE_SCHEMA
                        ) INTO owner_id USING NEW.tenant_id, NEW.customer_id, NEW.establishment_id;
                    WHEN 'cost_centers' THEN
                        IF NOT NEW.is_active OR NEW.deleted_at IS NOT NULL THEN
                            RETURN NEW;
                        END IF;
                        IF TG_OP = 'UPDATE' AND OLD.is_active AND OLD.deleted_at IS NULL
                            AND (OLD.tenant_id, OLD.site_id) IS NOT DISTINCT FROM (NEW.tenant_id, NEW.site_id) THEN
                            RETURN NEW;
                        END IF;
                        EXECUTE format(
                            'UPDATE %I.sites SET deleted_at = deleted_at
                             WHERE tenant_id = $1 AND id = $2 AND deleted_at IS NULL RETURNING id',
                            TG_TABLE_SCHEMA
                        ) INTO owner_id USING NEW.tenant_id, NEW.site_id;
                END CASE;
                IF owner_id IS NULL THEN
                    RAISE EXCEPTION 'Customer or site dependency is unavailable' USING ERRCODE = '23503';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION preserve_customer_site_dependents() RETURNS trigger
            LANGUAGE plpgsql SET search_path TO pg_catalog, pg_temp AS $$
            DECLARE
                in_use boolean;
            BEGIN
                CASE TG_TABLE_NAME
                    WHEN 'customers' THEN
                        EXECUTE format(
                            'SELECT EXISTS (SELECT 1 FROM %I.customer_establishments WHERE tenant_id = $1 AND customer_id = $2
                             AND deleted_at IS NULL)',
                            TG_TABLE_SCHEMA
                        ) INTO in_use USING OLD.tenant_id, OLD.id;
                    WHEN 'customer_establishments' THEN
                        EXECUTE format(
                            'SELECT EXISTS (SELECT 1 FROM %I.sites WHERE tenant_id = $1 AND customer_id = $2
                             AND establishment_id = $3 AND deleted_at IS NULL)',
                            TG_TABLE_SCHEMA
                        ) INTO in_use USING OLD.tenant_id, OLD.customer_id, OLD.establishment_id;
                    WHEN 'sites' THEN
                        EXECUTE format(
                            'SELECT EXISTS (SELECT 1 FROM %I.cost_centers WHERE tenant_id = $1 AND site_id = $2
                             AND is_active AND deleted_at IS NULL)',
                            TG_TABLE_SCHEMA
                        ) INTO in_use USING OLD.tenant_id, OLD.id;
                END CASE;
                IF in_use THEN
                    RAISE EXCEPTION 'customer_site_dependency_conflict' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER customers_preserve_customer_site_dependents
                BEFORE UPDATE OF deleted_at ON customers
                FOR EACH ROW WHEN (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL)
                EXECUTE FUNCTION preserve_customer_site_dependents();

            CREATE TRIGGER customer_establishments_preserve_customer_site_dependents
                BEFORE UPDATE OF deleted_at ON customer_establishments
                FOR EACH ROW WHEN (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL)
                EXECUTE FUNCTION preserve_customer_site_dependents();

            CREATE TRIGGER customer_establishments_fence_customer_site_parent
                BEFORE INSERT OR UPDATE OF tenant_id, customer_id, establishment_id ON customer_establishments
                FOR EACH ROW EXECUTE FUNCTION fence_customer_site_parent();

            CREATE TRIGGER sites_fence_customer_site_parent
                BEFORE INSERT OR UPDATE OF tenant_id, customer_id, establishment_id, deleted_at ON sites
                FOR EACH ROW EXECUTE FUNCTION fence_customer_site_parent();
            SQL);
    }

    /** Apply after creating the retained cost-center relation and its Site target. */
    public function constrainCostCenters(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE cost_centers
                DROP CONSTRAINT IF EXISTS cost_centers_site_id_foreign,
                ADD CONSTRAINT cost_centers_tenant_site_foreign
                    FOREIGN KEY (tenant_id, site_id) REFERENCES sites (tenant_id, id) ON DELETE CASCADE;

            CREATE TRIGGER sites_preserve_customer_site_dependents
                BEFORE UPDATE OF deleted_at ON sites
                FOR EACH ROW WHEN (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL)
                EXECUTE FUNCTION preserve_customer_site_dependents();

            CREATE TRIGGER cost_centers_fence_customer_site_parent
                BEFORE INSERT OR UPDATE OF tenant_id, site_id, is_active, deleted_at ON cost_centers
                FOR EACH ROW EXECUTE FUNCTION fence_customer_site_parent();
            SQL);
    }
}
