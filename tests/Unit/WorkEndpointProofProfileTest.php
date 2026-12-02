<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\WorkEndpoints\WorkEndpointProofProfile;

it('verifies the qualified Android v1 proof encoding for the exact challenge and key', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class)
        ->and($other)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    $public = openssl_pkey_get_details($key)['key'];
    $otherPublic = openssl_pkey_get_details($other)['key'];
    $nonce = str_repeat("\xAB", 32);
    $encode = static fn (string $input): string => sodium_bin2base64($input, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

    expect(openssl_sign("SecPal work endpoint proof v1\0".$nonce, $signature, $key, OPENSSL_ALGO_SHA256))->toBeTrue();
    $profile = new WorkEndpointProofProfile;
    expect($profile->verifies($encode($nonce), $encode($signature), $public))->toBeTrue()
        ->and($profile->verifies($encode(str_repeat("\xAC", 32)), $encode($signature), $public))->toBeFalse()
        ->and($profile->verifies($encode($nonce), $encode($signature), $otherPublic))->toBeFalse()
        ->and($profile->verifies($encode($nonce).'=', $encode($signature), $public))->toBeFalse()
        ->and($profile->verifies($encode($nonce), $encode($signature."\0"), $public))->toBeFalse()
        ->and($profile->verifies($encode($nonce), $encode($signature), 'invalid'))->toBeFalse();
});

it('rejects a signature that would verify with an unsupported key algorithm or curve', function (): void {
    $nonce = str_repeat("\x01", 32);
    $encode = static fn (string $input): string => sodium_bin2base64($input, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp256k1']);
    expect($key)->toBeInstanceOf(OpenSSLAsymmetricKey::class);
    expect(openssl_sign("SecPal work endpoint proof v1\0".$nonce, $signature, $key, OPENSSL_ALGO_SHA256))->toBeTrue();

    expect((new WorkEndpointProofProfile)->verifies($encode($nonce), $encode($signature), openssl_pkey_get_details($key)['key']))
        ->toBeFalse();
});
