<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\Access\AccessScope;
use App\Services\MembershipContext\AuthorizationGeneration;
use App\Services\WorkEndpoints\WorkEndpointProofBinding;
use App\Services\WorkEndpoints\WorkEndpointProofChallenges;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Tests\Support\RebuildsTestDatabase;

uses(RebuildsTestDatabase::class)->group('serial');

function workProofFixture(
    string $audience,
    string $publicKey,
    string $credentialGeneration = 'original-credential-generation',
): WorkEndpointProofBinding {
    return new WorkEndpointProofBinding(
        tenantId: 7,
        membershipId: '0193c0c4-9c00-7000-8000-000000000001',
        credential: new AuthorizationGeneration('0193c0c4-9c00-7000-8000-000000000002', $credentialGeneration, 'native'),
        endpointKeyDigest: hash('sha256', $publicKey),
        audience: $audience,
        action: 'customers.read',
        scope: AccessScope::customer('0193c0c4-9c00-7000-8000-000000000003'),
        requestDigest: hash('sha256', 'the resolved fixture request'),
    );
}

function signWorkProofFixture(string $challenge, OpenSSLAsymmetricKey $key): string
{
    $variant = SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING;
    expect(openssl_sign(
        "SecPal work endpoint proof v1\0".sodium_base642bin($challenge, $variant),
        $signature,
        $key,
        OPENSSL_ALGO_SHA256,
    ))->toBeTrue();

    return sodium_bin2base64($signature, $variant);
}

function workProofConsumer(WorkEndpointProofBinding $binding, string $challenge, string $signature, string $public): Closure
{
    $database = DB::connection()->getDatabaseName();
    $schema = (string) DB::scalar('SELECT current_schema()');

    return static function () use ($binding, $challenge, $signature, $public, $database, $schema): bool {
        // The separate Artisan process does not load the parallel test worker's database configuration.
        config()->set([
            'database.connections.pgsql.database' => $database,
            'database.connections.pgsql.url' => null,
            'database.connections.pgsql.search_path' => [$schema, 'public'],
        ]);
        DB::purge('pgsql');

        return app(WorkEndpointProofChallenges::class)->consume($binding, $challenge, $signature, $public);
    };
}

it('binds a one-use proof to its exact authority and preserves consumption when the protected operation rolls back', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    $public = openssl_pkey_get_details($key)['key'];
    $challenges = app(WorkEndpointProofChallenges::class);
    $binding = workProofFixture('https://test.secpal.dev', $public);
    $challenge = $challenges->issue($binding);
    $signature = signWorkProofFixture($challenge, $key);

    expect($challenges->consume(workProofFixture('https://different.secpal.dev', $public), $challenge, $signature, $public))->toBeFalse()
        ->and($challenges->consume(workProofFixture('https://test.secpal.dev', $public, 'rotated-credential'), $challenge, $signature, $public))->toBeFalse();

    expect(fn () => DB::transaction(function () use ($challenges, $binding, $challenge, $signature, $public): void {
        expect($challenges->consume($binding, $challenge, $signature, $public))->toBeTrue();
        throw new RuntimeException('Protected operation rolled back');
    }))->toThrow(RuntimeException::class, 'Protected operation rolled back');

    expect($challenges->consume($binding, $challenge, $signature, $public))->toBeFalse();
});

it('expires a correctly signed challenge at its PostgreSQL deadline', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    $public = openssl_pkey_get_details($key)['key'];
    $challenges = app(WorkEndpointProofChallenges::class);
    $binding = workProofFixture('https://test.secpal.dev', $public);
    $challenge = $challenges->issue($binding);
    $signature = signWorkProofFixture($challenge, $key);

    DB::table('work_endpoint_proof_challenges')
        ->where('nonce_hash', hash('sha256', $challenge))
        ->update(['expires_at' => DB::raw('clock_timestamp()')]);
    expect($challenges->consume($binding, $challenge, $signature, $public))->toBeFalse();
});

it('prunes expired proof state while retaining live proofs and their replay fences', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    $public = openssl_pkey_get_details($key)['key'];
    $challenges = app(WorkEndpointProofChallenges::class);
    $binding = workProofFixture('https://test.secpal.dev', $public);
    $expired = $challenges->issue($binding);
    $used = $challenges->issue($binding);
    $live = $challenges->issue($binding);
    $usedSignature = signWorkProofFixture($used, $key);
    expect($challenges->consume($binding, $used, $usedSignature, $public))->toBeTrue();

    DB::table('work_endpoint_proof_challenges')
        ->where('nonce_hash', hash('sha256', $expired))
        ->update(['expires_at' => DB::raw('clock_timestamp()')]);

    expect($challenges->pruneExpired())->toBe(1)
        ->and($challenges->consume($binding, $used, $usedSignature, $public))->toBeFalse()
        ->and($challenges->consume($binding, $live, signWorkProofFixture($live, $key), $public))->toBeTrue();

    DB::table('work_endpoint_proof_challenges')->update(['expires_at' => DB::raw('clock_timestamp()')]);
    expect($challenges->pruneExpired())->toBe(2)
        ->and($challenges->pruneExpired())->toBe(0);
});

it('admits only one of two simultaneous PostgreSQL proof submissions', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    $public = openssl_pkey_get_details($key)['key'];
    $binding = workProofFixture('https://test.secpal.dev', $public);
    $challenge = app(WorkEndpointProofChallenges::class)->issue($binding);
    $signature = signWorkProofFixture($challenge, $key);
    $consume = workProofConsumer($binding, $challenge, $signature, $public);

    $outcomes = Concurrency::driver('process')->run([$consume, $consume]);

    expect($outcomes)->toHaveCount(2)->toContain(true, false);
});
