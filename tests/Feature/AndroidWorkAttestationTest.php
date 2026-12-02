<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Contracts\ProcessExecutor;
use App\Services\WorkEndpoints\AndroidWorkAttestation;
use App\Services\WorkEndpoints\WorkEndpointEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\RebuildsTestDatabase;

uses(RebuildsTestDatabase::class)->group('serial');

it('passes server-selected proof expectations and current revocations to the isolated Android verifier', function (): void {
    $path = '/opt/secpal/work-attestation/bin/keyattestation';
    config()->set('work_endpoints.android_verifier', $path);
    Http::preventStrayRequests();
    Http::fake([
        'https://android.googleapis.com/attestation/status' => Http::response(
            '{"entries":{"abcdef":{"status":"REVOKED"}}}',
            200,
            ['Cache-Control' => 'max-age=43200', 'Date' => gmdate(DATE_RFC7231)],
        ),
    ]);

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $public = openssl_pkey_get_details($key)['key'];
    $der = base64_decode(str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n"], '', $public));
    $wire = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $nonce = $wire(random_bytes(32));
    $signer = str_repeat('a', 64);
    $chain = [$wire('leaf fixture'), $wire('intermediate fixture'), $wire('root fixture')];

    $executor = Mockery::mock(ProcessExecutor::class);
    $executor->shouldReceive('execute')->once()->with([$path], Mockery::on(static function (string $input) use ($nonce, $signer, $chain): bool {
        return json_decode($input, true, flags: JSON_THROW_ON_ERROR) === [
            'nonce' => $nonce, 'signer' => $signer, 'version' => 17, 'model' => 'SM-G556B',
            'chain' => $chain, 'denied' => ['abcdef'],
        ];
    }), 10)->andReturn([
        'stdout' => json_encode([
            'public_key_der' => $wire($der),
            'certificate_serials' => ['1234', '5500', '4321'],
            'valid_until' => time() + 300,
        ], JSON_THROW_ON_ERROR),
        'stderr' => '',
        'exitCode' => 0,
    ]);
    $this->app->instance(ProcessExecutor::class, $executor);

    $verified = app(AndroidWorkAttestation::class)->verify($chain, $nonce, $signer, 17, 'SM-G556B');

    expect($verified?->publicKey)->toBe($public)
        ->and($verified?->certificateSerials)->toBe(['1234', '5500', '4321']);
});

it('keeps Android attestation unavailable without the deployment verifier', function (): void {
    config()->set('work_endpoints.android_verifier', null);
    Http::preventStrayRequests();

    expect(app(AndroidWorkAttestation::class)->verify([], '', '', 1, 'SM-G556B'))->toBeNull();
    Http::assertNothingSent();
});

it('denies a non-string enrollment chain entry without contacting the verifier or provider', function (): void {
    config()->set('work_endpoints.android_verifier', '/qualified/verifier');
    Http::preventStrayRequests();
    $executor = Mockery::mock(ProcessExecutor::class);
    $executor->shouldNotReceive('execute');
    $this->app->instance(ProcessExecutor::class, $executor);
    $enrollment = app(WorkEndpointEnrollment::class);
    $signer = str_repeat('a', 64);
    $nonce = $enrollment->issue($signer, 1, 'SM-G556B');
    expect($nonce)->toBeString();

    expect($enrollment->register(['YQ', false, 'Yg'], $nonce, $signer, 1, 'SM-G556B'))->toBeNull()
        ->and(DB::table('work_endpoint_proof_challenges')->whereNotNull('consumed_at')->count())->toBe(1)
        ->and(DB::table('work_endpoint_keys')->count())->toBe(0);
    Http::assertNothingSent();
});

it('consumes only the exact registered Android enrollment challenge and leaves rejected evidence unregistered', function (): void {
    config()->set('work_endpoints.android_verifier', '/qualified/verifier');
    Http::preventStrayRequests();
    Http::fake([
        'https://android.googleapis.com/attestation/status' => fn () => Http::response(
            '{"entries":{}}',
            200,
            ['Cache-Control' => 'max-age=43200', 'Date' => gmdate(DATE_RFC7231)],
        ),
    ]);
    $executor = Mockery::mock(ProcessExecutor::class);
    $executor->shouldReceive('execute')->once()->andReturn(['stdout' => '', 'stderr' => '', 'exitCode' => 1]);
    $this->app->instance(ProcessExecutor::class, $executor);
    $enrollment = app(WorkEndpointEnrollment::class);
    $signer = str_repeat('a', 64);
    $nonce = $enrollment->issue($signer, 1, 'SM-G556B');
    expect($nonce)->toBeString();
    $wire = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $chain = [$wire('leaf fixture'), $wire('intermediate fixture'), $wire('root fixture')];

    expect($enrollment->register($chain, $nonce, $signer, 2, 'SM-G556B'))->toBeNull()
        ->and($enrollment->register($chain, $nonce, $signer, 1, 'SM-G556B'))->toBeNull()
        ->and($enrollment->register($chain, $nonce, $signer, 1, 'SM-G556B'))->toBeNull()
        ->and(DB::table('work_endpoint_keys')->count())->toBe(0);
});
