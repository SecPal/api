<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use App\Contracts\ProcessExecutor;
use JsonException;

final readonly class AndroidWorkAttestation
{
    public function __construct(
        private ProcessExecutor $process,
        private AndroidAttestationStatus $status,
        private WorkEndpointProofProfile $profile,
    ) {}

    public function isConfigured(): bool
    {
        return $this->executable() !== null;
    }

    public function supportsBuild(string $signer, int $version, string $model): bool
    {
        return $this->isConfigured() && preg_match('/\A[a-f0-9]{64}\z/', $signer) === 1
            && $version > 0 && preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,127}\z/', $model) === 1;
    }

    /**
     * The caller resolves the expected build and enrollment nonce from server policy and state.
     *
     * @param  array<array-key, mixed>  $chain
     */
    public function verify(array $chain, string $nonce, string $signer, int $version, string $model): ?AttestedWorkEndpointKey
    {
        $executable = $this->executable();
        if ($executable === null || ! $this->supportsBuild($signer, $version, $model)
            || count($chain) < 3 || count($chain) > 8 || $this->profile->decode($nonce, 32, 32) === null
            || ! array_is_list($chain)) {
            return null;
        }
        foreach ($chain as $certificate) {
            if (! is_string($certificate) || $this->profile->decode($certificate, 1, 8192) === null) {
                return null;
            }
        }
        $revocations = $this->status->fetch();
        if ($revocations === null) {
            return null;
        }

        try {
            $input = json_encode([
                'nonce' => $nonce, 'signer' => $signer, 'version' => $version, 'model' => $model,
                'chain' => $chain, 'denied' => $revocations->deniedSerials,
            ], JSON_THROW_ON_ERROR);
            $result = $this->process->execute([$executable], $input, 10);
            if ($result['exitCode'] !== 0 || strlen($result['stdout']) > 4096 || ! $revocations->current()) {
                return null;
            }

            return $this->verifiedKey(json_decode($result['stdout'], true, 8, JSON_THROW_ON_ERROR), $revocations, count($chain));
        } catch (JsonException) {
            return null;
        }
    }

    private function executable(): ?string
    {
        $path = config('work_endpoints.android_verifier');

        return is_string($path) && str_starts_with($path, '/') && ! str_contains($path, "\0") ? $path : null;
    }

    private function verifiedKey(mixed $result, AndroidAttestationRevocations $revocations, int $chainLength): ?AttestedWorkEndpointKey
    {
        if (! is_array($result) || count($result) !== 3 || ! is_string($result['public_key_der'] ?? null)
            || ! is_array($serials = $result['certificate_serials'] ?? null) || ! array_is_list($serials)
            || count($serials) !== $chainLength || ! is_int($expiry = $result['valid_until'] ?? null) || $expiry <= time()) {
            return null;
        }
        foreach ($serials as $serial) {
            if (! is_string($serial) || ! preg_match('/\A[a-f1-9][a-f0-9]{0,63}\z/', $serial)
                || in_array($serial, $revocations->deniedSerials, true)) {
                return null;
            }
        }
        $der = $this->profile->decode($result['public_key_der'], 1, 128);
        if ($der === null) {
            return null;
        }
        $public = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = $this->profile->publicKey($public);
        $details = $key === null ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['key'] !== $public) {
            return null;
        }

        return new AttestedWorkEndpointKey($public, $serials, $expiry);
    }
}
