<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use Illuminate\Support\Facades\DB;

/** Callers supply the server-approved Android build, not a build asserted by the endpoint. */
final readonly class WorkEndpointEnrollment
{
    public function __construct(
        private AndroidWorkAttestation $attestation,
        private WorkEndpointProofChallenges $challenges,
        private WorkEndpointRegistry $registry,
    ) {}

    public function issue(string $signer, int $version, string $model): ?string
    {
        return DB::transactionLevel() === 0 && $this->attestation->supportsBuild($signer, $version, $model)
            ? $this->challenges->issueEnrollment($this->buildDigest($signer, $version, $model))
            : null;
    }

    /** @param array<array-key, mixed> $chain */
    public function register(array $chain, string $nonce, string $signer, int $version, string $model): ?string
    {
        if (! $this->attestation->supportsBuild($signer, $version, $model)) {
            return null;
        }
        $build = $this->buildDigest($signer, $version, $model);
        if (! $this->challenges->canEnroll($nonce, $build)) {
            return null;
        }
        try {
            $key = $this->attestation->verify($chain, $nonce, $signer, $version, $model);
        } finally {
            $consumed = $this->challenges->consumeEnrollment($nonce, $build);
        }

        return $consumed && $key !== null ? $this->registry->register($key) : null;
    }

    private function buildDigest(string $signer, int $version, string $model): string
    {
        return hash('sha256', json_encode([$signer, $version, $model], JSON_THROW_ON_ERROR));
    }
}
