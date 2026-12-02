<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Tenant;
use App\Services\Access\AccessScope;
use App\Services\WorkEndpoints\AndroidAttestationRevocations;
use App\Services\WorkEndpoints\AttestedWorkEndpointKey;
use App\Services\WorkEndpoints\WorkEndpointRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RebuildsTestDatabase;

uses(RebuildsTestDatabase::class)->group('serial');

it('requires explicit current server approval for the exact tenant, action and resource', function (): void {
    $registry = app(WorkEndpointRegistry::class);
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $public = openssl_pkey_get_details($key)['key'];
    $endpoint = $registry->register(new AttestedWorkEndpointKey($public, ['f00', 'cafe', '123'], time() + 300));
    $scope = AccessScope::site((string) Str::uuid());
    $other = AccessScope::site((string) Str::uuid());
    $status = new AndroidAttestationRevocations([], hrtime(true) / 1e9 + 300);
    $denied = new AndroidAttestationRevocations(['cafe'], hrtime(true) / 1e9 + 300);
    $expired = new AndroidAttestationRevocations([], hrtime(true) / 1e9 - 1);
    $read = fn (int $tenantId, string $action, AccessScope $target, AndroidAttestationRevocations $snapshot): ?string => DB::transaction(
        fn (): ?string => $registry->approvedPublicKey($endpoint, $tenantId, $action, $target, $snapshot)
    );

    expect($read($tenant->id, 'sites.read', $scope, $status))->toBeNull()
        ->and($registry->approve($endpoint, $tenant, 'sites.read', $scope))->toBeTrue()
        ->and($read($tenant->id, 'sites.read', $scope, $status))->toBe($public)
        ->and($read($tenant->id, 'sites.update', $scope, $status))->toBeNull()
        ->and($read($foreign->id, 'sites.read', $scope, $status))->toBeNull()
        ->and($read($tenant->id, 'sites.read', $other, $status))->toBeNull()
        ->and($read($tenant->id, 'sites.read', $scope, $denied))->toBeNull()
        ->and($read($tenant->id, 'sites.read', $scope, $expired))->toBeNull();

    DB::transaction(function () use ($registry, $endpoint, $tenant, $scope, $status, $public): void {
        expect($registry->approvedPublicKey($endpoint, $tenant->id, 'sites.read', $scope, $status))->toBe($public);
        $primary = DB::getDefaultConnection();
        $writer = DB::connectUsing('work-endpoint-revocation-test', DB::connection()->getConfig());
        try {
            $writer->statement("SET lock_timeout = '250ms'");
            DB::setDefaultConnection('work-endpoint-revocation-test');
            try {
                $registry->revoke($endpoint);
                $this->fail('Concurrent revocation bypassed the protected operation fence.');
            } catch (QueryException $error) {
                expect((string) $error->getCode())->toBe('55P03');
            }
        } finally {
            DB::setDefaultConnection($primary);
            DB::purge('work-endpoint-revocation-test');
        }
    });

    expect($registry->revoke($endpoint))->toBeTrue()
        ->and($read($tenant->id, 'sites.read', $scope, $status))->toBeNull()
        ->and($registry->approve($endpoint, $tenant, 'sites.read', $scope))->toBeFalse()
        ->and($registry->register(new AttestedWorkEndpointKey($public, ['f00', 'cafe', '123'], time() + 300)))->toBe($endpoint);
});
