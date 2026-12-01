<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use OpenSSLAsymmetricKey;
use SodiumException;

/**
 * Signature format from SecPal/android#959. Approval and durable challenge
 * consumption belong to the server authority that uses this profile.
 */
final class WorkEndpointProofProfile
{
    private const PREFIX = "SecPal work endpoint proof v1\0";

    private const P256_CURVE_OID = '1.2.840.10045.3.1.7';

    private const ENCODING = SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING;

    public function verifies(string $challenge, string $signature, string $attestedPublicKey): bool
    {
        $nonce = $this->decode($challenge, 32, 32);
        $der = $this->decode($signature, 8, 72);
        if ($nonce === null || $der === null) {
            return false;
        }

        $key = $this->publicKey($attestedPublicKey);

        return $key !== null && openssl_verify(self::PREFIX.$nonce, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    public function publicKey(string $attestedPublicKey): ?OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($attestedPublicKey);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $curve = $details === false ? null : ($details['ec'] ?? null);
        if ($key === false || $details === false || $details['type'] !== OPENSSL_KEYTYPE_EC
            || ! is_array($curve) || ($curve['curve_oid'] ?? null) !== self::P256_CURVE_OID) {
            return null;
        }

        return $key;
    }

    public function decode(string $input, int $minBytes, int $maxBytes): ?string
    {
        if (strlen($input) > intdiv($maxBytes * 4 + 2, 3)) {
            return null;
        }

        try {
            $decoded = sodium_base642bin($input, self::ENCODING);
        } catch (SodiumException) {
            return null;
        }

        return strlen($decoded) >= $minBytes && strlen($decoded) <= $maxBytes
            && sodium_bin2base64($decoded, self::ENCODING) === $input ? $decoded : null;
    }
}
