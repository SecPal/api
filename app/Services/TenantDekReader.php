<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\TenantKeyDecryptionException;
use App\Models\Tenant;
use App\Models\TenantKey;
use Closure;
use Illuminate\Container\Attributes\Scoped;

/** Keeps one authenticated DEK inside an authorized resource projection. */
#[Scoped]
final class TenantDekReader
{
    /** @var array{tenant: int, decrypt: Closure(string, string, ?string=): string}|null */
    private ?array $projection = null;

    public function __construct(private readonly TenantKekRegistry $registry) {}

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public function withinTenant(int $tenant, callable $read): mixed
    {
        if ($this->projection !== null) {
            $this->assertProjectionTenant($tenant);

            return $read();
        }

        return $this->registry->withLease(
            fn (): mixed => TenantKey::forTenant($tenant)->withDecryptor(function (Closure $decrypt) use ($tenant, $read): mixed {
                $this->projection = ['tenant' => $tenant, 'decrypt' => $decrypt];
                try {
                    return $read();
                } finally {
                    $this->projection = null;
                }
            }),
        );
    }

    public function decrypt(mixed $tenant, string $ciphertext, string $nonce, ?string $context = null): string
    {
        $tenantId = Tenant::parseId($tenant);
        $projection = $this->projection;
        if ($projection !== null) {
            $this->assertProjectionTenant($tenantId);

            return ($projection['decrypt'])($ciphertext, $nonce, $context);
        }

        return $this->registry->withLease(
            fn (): string => TenantKey::forTenant($tenantId)->decrypt($ciphertext, $nonce, $context),
        );
    }

    private function assertProjectionTenant(?int $tenant): void
    {
        if ($tenant === null || ($this->projection['tenant'] ?? null) !== $tenant) {
            throw new TenantKeyDecryptionException('Encrypted field does not belong to the current tenant projection.');
        }
    }
}
