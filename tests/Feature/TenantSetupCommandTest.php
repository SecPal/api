<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Models\Tenant;
use App\Models\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantKeyReadabilityOverride;

uses(RefreshDatabase::class);

function resetTenantSetupCommandTestState(): void
{
    TenantKeyReadabilityOverride::clear();
    TenantKey::query()->delete();
    Tenant::query()->delete();
    DB::table('tenant_kek_state')->delete();
    DB::table('tenant_kek_generations')->delete();
    cleanupTestKekFile();
    TenantKey::setKekPath(getTestKekPath());
}

beforeEach(function (): void {
    // Increment counter to ensure unique KEK file for this test
    incrementTestKekCounter();

    resetTenantSetupCommandTestState();
});

afterEach(function (): void {
    TenantKeyReadabilityOverride::clear();
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

describe('tenant:setup Command', function () {
    test('first setup requires a display name and persists it without making it an identifier', function (): void {
        TenantKey::generateKek();

        $this->artisan('tenant:setup')->assertFailed();
        expect(Tenant::query()->exists())->toBeFalse();
        expect(TenantKey::query()->exists())->toBeFalse();

        $this->artisan('tenant:setup', ['--name' => '  North Security  '])->assertSuccessful();
        $this->artisan('keys:generate-tenant', ['--name' => 'North Security'])->assertSuccessful();

        $tenants = Tenant::query()->orderBy('id')->get();
        expect($tenants->pluck('name')->all())->toBe(['North Security', 'North Security'])
            ->and($tenants[0]->id)->not->toBe($tenants[1]->id)
            ->and(TenantKey::query()->count())->toBe(2);
        $this->artisan('tenant:setup')->assertSuccessful();
    });

    test('rejects a visually blank display name at the Tenant storage boundary', function (): void {
        expect(fn () => DB::transaction(fn () => Tenant::query()->create(['name' => "\u{200B}\u{FEFF}"])))
            ->toThrow(Illuminate\Database\QueryException::class, 'tenants_name_not_blank');
    });

    test('bootstrap clears pre-existing tenant key state', function (): void {
        TenantKey::generateKek();
        TenantKey::factory()->create();

        expect(TenantKey::count())->toBe(1);

        resetTenantSetupCommandTestState();

        expect(TenantKey::count())->toBe(0);
        expect(file_exists(TenantKey::getKekPath()))->toBeFalse();
    });

    test('command exists and is registered', function (): void {
        $commands = Artisan::all();
        expect($commands)->toHaveKey('tenant:setup');
    });

    test('rejects an incomplete tenant inventory during setup', function (): void {
        TenantKey::generateKek();
        $incomplete = Tenant::query()->create(['name' => 'Unprovisioned tenant']);

        $this->artisan('tenant:setup')->assertFailed();
        expect(Tenant::query()->sole()->id)->toBe($incomplete->id)
            ->and(TenantKey::query()->exists())->toBeFalse();
    });

    test('rejects an incomplete restore that contains a KEK registry without tenants', function (): void {
        TenantKey::generateKek();
        TenantKey::factory()->create();
        TenantKey::query()->delete();
        Tenant::query()->delete();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])->assertFailed();
        $this->artisan('keys:generate-tenant', ['--name' => 'Test tenant'])->assertFailed();

        expect(Tenant::query()->exists())->toBeFalse()
            ->and(DB::table('tenant_kek_state')->count())->toBe(1);
    });

    test('creates tenant keys when KEK exists and no tenant keys present', function (): void {
        // Generate KEK first
        TenantKey::generateKek();

        // Store count before command
        $countBefore = TenantKey::count();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])
            ->expectsOutput('SecPal Tenant Key Setup')
            ->expectsOutput('Tenant key setup complete!')
            ->expectsOutputToContain('php artisan app:validate-setup')
            ->assertExitCode(0);

        // Verify tenant key was created
        expect(TenantKey::count())->toBe($countBefore + 1);

        $tenantKey = TenantKey::first();
        expect($tenantKey->dek_wrapped)->not->toBeEmpty();
        expect($tenantKey->idx_wrapped)->not->toBeEmpty();
        expect($tenantKey->key_version)->toBe(1);
    });

    test('fails when KEK file is missing', function (): void {
        // Ensure no KEK exists
        expect(file_exists(TenantKey::getKekPath()))->toBeFalse();

        $countBefore = TenantKey::count();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])
            ->expectsOutput('SecPal Tenant Key Setup')
            ->expectsOutputToContain('externally provided Tenant KEK generation')
            ->assertExitCode(1);

        // Verify no tenant key was created
        expect(TenantKey::count())->toBe($countBefore);
    });

    test('aborts when tenant key already exists', function (): void {
        // Generate KEK and tenant
        TenantKey::generateKek();

        TenantKey::factory()->create();

        $countBefore = TenantKey::count();

        $this->artisan('tenant:setup')
            ->expectsOutput('SecPal Tenant Key Setup')
            ->expectsOutputToContain('Tenant key already exists')
            ->assertExitCode(0);

        // Verify count didn't change
        expect(TenantKey::count())->toBe($countBefore);
    });

    test('fails if KEK file has insecure permissions', function (): void {
        // Generate KEK with correct permissions
        TenantKey::generateKek();

        // Change permissions to insecure (readable by group/others)
        chmod(TenantKey::getKekPath(), 0644);

        $countBefore = TenantKey::count();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])
            ->expectsOutputToContain('externally provided Tenant KEK generation')
            ->assertExitCode(1);

        expect(TenantKey::count())->toBe($countBefore);
    });

    test('fails with redacted guidance when the KEK file is not readable', function (): void {
        TenantKey::generateKek();
        TenantKeyReadabilityOverride::markUnreadable(TenantKey::getKekPath());

        $countBefore = TenantKey::count();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])
            ->expectsOutputToContain('externally provided Tenant KEK generation')
            ->assertExitCode(1);

        expect(TenantKey::count())->toBe($countBefore);
    });

    test('generated keys can be unwrapped successfully', function (): void {
        TenantKey::generateKek();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])->assertExitCode(0);

        $tenantKey = TenantKey::latest()->first();

        // Verify keys can be unwrapped
        $dek = $tenantKey->unwrapDek();
        $idxKey = $tenantKey->unwrapIdxKey();

        expect(strlen($dek))->toBe(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        expect(strlen($idxKey))->toBe(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

        sodium_memzero($dek);
        sodium_memzero($idxKey);
    });

    test('does not log plaintext keys', function (): void {
        TenantKey::generateKek();

        // Capture output
        $output = '';
        $this->artisan('tenant:setup', ['--name' => 'Test tenant'], function ($line) use (&$output) {
            $output .= $line;
        })->assertExitCode(0);

        // Verify no raw key material in output
        $tenantKey = TenantKey::latest()->first();
        $dek = $tenantKey->unwrapDek();

        expect($output)->not->toContain(bin2hex($dek));
        expect($output)->not->toContain(base64_encode($dek));

        sodium_memzero($dek);
    });

    test('creates valid database records', function (): void {
        TenantKey::generateKek();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])->assertExitCode(0);

        $tenantKey = TenantKey::latest()->first();

        // Verify all required fields are present
        expect($tenantKey)->toHaveKeys([
            'id',
            'dek_wrapped',
            'dek_nonce',
            'idx_wrapped',
            'idx_nonce',
            'key_version',
            'created_at',
        ]);

        // Verify binary field lengths
        expect(strlen($tenantKey->dek_nonce))->toBe(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        expect(strlen($tenantKey->idx_nonce))->toBe(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    });

    // Database connection testing is unreliable in test environment
    // as Laravel maintains connection pools. This test is covered by
    // integration testing and production monitoring instead.

    test('handles corrupted KEK file gracefully', function (): void {
        // Create KEK file with invalid content (not 32 bytes)
        $kekPath = TenantKey::getKekPath();
        file_put_contents($kekPath, 'invalid-kek-too-short');
        chmod($kekPath, 0600);

        $countBefore = TenantKey::count();

        // Command will fail when trying to load corrupted KEK
        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])
            ->expectsOutputToContain('externally provided Tenant KEK generation')
            ->assertExitCode(1);

        // Verify no tenant key was created
        expect(TenantKey::count())->toBe($countBefore);
    });

    test('handles multiple tenant keys existence check', function (): void {
        TenantKey::generateKek();

        // Create multiple tenant keys
        TenantKey::factory()->create();
        TenantKey::factory()->create();

        $countBefore = TenantKey::count();

        $this->artisan('tenant:setup')
            ->expectsOutputToContain('Tenant key already exists')
            ->assertExitCode(0);

        // Verify count didn't change
        expect(TenantKey::count())->toBe($countBefore);
    });

    test('validates KEK path is accessible', function (): void {
        TenantKey::generateKek();
        $kekPath = TenantKey::getKekPath();

        // Verify KEK file is readable
        expect(file_exists($kekPath))->toBeTrue();
        expect(is_readable($kekPath))->toBeTrue();

        $this->artisan('tenant:setup', ['--name' => 'Test tenant'])
            ->assertExitCode(0);
    });

    test('command signature and description are correct', function (): void {
        $command = Artisan::all()['tenant:setup'];

        expect($command->getName())->toBe('tenant:setup');
        expect($command->getDescription())->toBe('Set up the first tenant with externally provisioned KEK material');
    });
});
