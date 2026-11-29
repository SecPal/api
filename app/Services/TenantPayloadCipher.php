<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\TenantKeyDecryptionException;
use App\Models\TenantKey;
use SensitiveParameter;

/** Authenticates the expected Tenant, purpose and owner-supplied reference. */
final readonly class TenantPayloadCipher
{
    public function __construct(private TenantKekRegistry $keys) {}

    public function seal(int $tenant, string $purpose, string $reference, #[SensitiveParameter] string $content): string
    {
        $context = $this->context($tenant, $purpose, $reference);
        $encrypted = $this->keys->withLease(
            fn (): array => TenantKey::forTenant($tenant)->encrypt($content, $context),
        );

        return json_encode([
            'ciphertext' => base64_encode($encrypted['ciphertext']),
            'nonce' => base64_encode($encrypted['nonce']),
        ], JSON_THROW_ON_ERROR);
    }

    public function open(int $tenant, string $purpose, string $reference, string $blob): string
    {
        $decoded = json_decode($blob, true);
        if (! is_array($decoded) || ! is_string($decoded['ciphertext'] ?? null) || ! is_string($decoded['nonce'] ?? null)) {
            throw new TenantKeyDecryptionException('Invalid tenant payload envelope');
        }

        $ciphertext = base64_decode($decoded['ciphertext'], true);
        $nonce = base64_decode($decoded['nonce'], true);
        if ($ciphertext === false || $nonce === false) {
            throw new TenantKeyDecryptionException('Invalid tenant payload encoding');
        }

        $context = $this->context($tenant, $purpose, $reference);

        return $this->keys->withLease(
            fn (): string => TenantKey::forTenant($tenant)->decrypt($ciphertext, $nonce, $context),
        );
    }

    private function context(int $tenant, string $purpose, string $reference): string
    {
        return json_encode(['secpal/tenant-payload/v1', $tenant, $purpose, $reference], JSON_THROW_ON_ERROR);
    }
}
