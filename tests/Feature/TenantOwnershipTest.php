<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Exceptions\CorruptedEncryptedAttributeException;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\TenantKey;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('constrains every tenant column to a functional tenant in the clean schema', function (): void {
    $unowned = DB::select(<<<'SQL'
        WITH RECURSIVE anchored(relation_id, column_number) AS (
            SELECT id.attrelid, id.attnum
            FROM pg_attribute AS id
            WHERE id.attrelid = to_regclass('tenants') AND id.attname = 'id'
            UNION
            SELECT ownership.conrelid, columns.local_column
            FROM anchored
            JOIN pg_constraint AS ownership ON ownership.confrelid = anchored.relation_id AND ownership.contype = 'f'
            CROSS JOIN LATERAL unnest(ownership.confkey, ownership.conkey) AS columns(referenced_column, local_column)
            WHERE columns.referenced_column = anchored.column_number
        )
        SELECT relation.relname AS table_name
        FROM pg_attribute AS column_definition
        JOIN pg_class AS relation ON relation.oid = column_definition.attrelid
        JOIN pg_namespace AS scope ON scope.oid = relation.relnamespace
        WHERE scope.nspname = current_schema()
          AND relation.relkind IN ('r', 'p')
          AND column_definition.attname = 'tenant_id'
          AND NOT column_definition.attisdropped
          AND NOT EXISTS (
              SELECT 1 FROM anchored
              WHERE anchored.relation_id = relation.oid AND anchored.column_number = column_definition.attnum
          )
        ORDER BY relation.relname
        SQL);

    expect(array_column($unowned, 'table_name'))->toBe([]);
});

it('seeds one tenant with its separately identified key and uses it for retained rows', function (): void {
    TenantKey::ensureKekExists();
    $this->seed(DatabaseSeeder::class);

    $tenant = Tenant::sole();
    $key = TenantKey::sole();
    expect($key->id)->toBeString()
        ->and($key->tenant_id)->toBe($tenant->id)
        ->and($tenant->key->is($key))->toBeTrue();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('tenant_memberships', 0);
    expect(fn () => DB::transaction(fn () => $tenant->delete()))->toThrow(QueryException::class, '23001');
    expect(fn () => DB::transaction(fn () => TenantKey::factory()->for($tenant)->create()))
        ->toThrow(QueryException::class, '23505');
    expect(fn () => TenantKey::forTenant($key->id))->toThrow(ModelNotFoundException::class);
});

it('rejects a missing key and keys moved between tenant or purpose contexts', function (): void {
    $tenant = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $person = Person::factory()->create([
        'tenant_id' => $tenant->id,
        'email_plain' => 'tenant-fixture@secpal.dev',
    ]);
    $key = $tenant->key;
    $otherKey = $other->key;

    expect($person->fresh()->email_enc)->toBe('tenant-fixture@secpal.dev')
        ->and($person->tenant()->sole()->is($tenant))->toBeTrue()
        ->and($key->generateBlindIndex('shared'))
        ->not->toBe($otherKey->generateBlindIndex('shared'));

    $moved = (new Person)->setRawAttributes([...$person->getAttributes(), 'tenant_id' => $other->id]);
    expect(fn () => $moved->email_enc)->toThrow(CorruptedEncryptedAttributeException::class);

    $unprovisioned = Tenant::query()->create(['name' => 'Unprovisioned tenant']);
    $moved->tenant_id = $unprovisioned->id;
    expect(fn () => $moved->email_enc)->toThrow(ModelNotFoundException::class);

    $key->update(['idx_wrapped' => $key->dek_wrapped, 'idx_nonce' => $key->dek_nonce]);
    expect(fn () => $key->generateBlindIndex('shared'))->toThrow(CorruptedEncryptedAttributeException::class);

    $key->update(['dek_wrapped' => $otherKey->dek_wrapped, 'dek_nonce' => $otherKey->dek_nonce]);
    expect(fn () => $person->fresh()->email_enc)->toThrow(CorruptedEncryptedAttributeException::class);
});
