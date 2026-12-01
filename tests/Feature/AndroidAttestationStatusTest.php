<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\WorkEndpoints\AndroidAttestationStatus;
use Illuminate\Support\Facades\Http;

it('uses the provider freshness window for the complete attestation revocation list', function (): void {
    Http::preventStrayRequests();
    Http::fake([
        'https://android.googleapis.com/attestation/status' => Http::response(
            '{"entries":{"abcdef":{"status":"REVOKED"},"1000":{"status":"SUSPENDED"}}}',
            200,
            ['Cache-Control' => 'public, max-age=43200', 'Age' => '21600', 'Date' => gmdate(DATE_RFC7231, time() - 21600)],
        ),
    ]);

    $snapshot = app(AndroidAttestationStatus::class)->fetch();

    expect($snapshot)->not->toBeNull()
        ->and($snapshot->current())->toBeTrue()
        ->and($snapshot->deniedSerials)->toBe(['abcdef', '1000']);
});

it('denies unverifiable or unavailable attestation status responses', function (int $status, string $age, string $cache, string $body): void {
    Http::preventStrayRequests();
    Http::fake([
        'https://android.googleapis.com/attestation/status' => Http::response(
            $body,
            $status,
            ['Cache-Control' => $cache, 'Age' => $age, 'Date' => gmdate(DATE_RFC7231)],
        ),
    ]);

    expect(app(AndroidAttestationStatus::class)->fetch())->toBeNull();
})->with([
    'expired at provider' => [200, '43200', 'max-age=43200', '{"entries":{}}'],
    'duplicate freshness' => [200, '1', 'max-age=10,max-age=20', '{"entries":{}}'],
    'invalid serial' => [200, '1', 'max-age=10', '{"entries":{"00abc":{"status":"REVOKED"}}}'],
    'invalid revocation' => [200, '1', 'max-age=10', '{"entries":{"abc":{"status":"UNKNOWN"}}}'],
    'unsupported document' => [200, '1', 'max-age=10', '{"entries":[]}'],
    'redirect' => [302, '1', 'max-age=10', '{"entries":{}}'],
]);
