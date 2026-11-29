<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Casts;

use App\Exceptions\CorruptedEncryptedAttributeException;
use App\Exceptions\TenantKeyDecryptionException;
use App\Models\Tenant;
use App\Models\TenantEncryptedModel;
use App\Models\TenantKey;
use App\Services\TenantDekReader;
use App\Services\TenantKekRegistry;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use JsonException;

/**
 * Cast for encrypting attributes using the tenant's DEK (Data Encryption Key).
 *
 * This cast:
 * - GET: Decrypts ciphertext using tenant DEK (via TenantKey::decrypt)
 * - SET: Encrypts plaintext using tenant DEK (via TenantKey::encrypt)
 *
 * Storage format in DB: JSON with {ciphertext: base64, nonce: base64}
 * This allows proper key rotation via keys:rotate-dek command.
 *
 * @implements CastsAttributes<string|array<array-key, mixed>|null, string|array<array-key, mixed>|null>
 */
class EncryptedWithDek implements CastsAttributes
{
    public function __construct(
        private readonly ?string $column = null,
        private readonly string $type = 'string',
    ) {}

    /**
     * Cast the given value from storage (decrypt).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): string|array|null
    {
        if ($this->column !== null) {
            $value = $attributes[$this->column] ?? null;
        }

        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new CorruptedEncryptedAttributeException("Expected string value for {$key}, got ".gettype($value));
        }

        // Decode JSON structure: {ciphertext: base64, nonce: base64}
        $data = json_decode($value, true);
        if (! is_array($data) || ! isset($data['ciphertext'], $data['nonce'])) {
            throw new CorruptedEncryptedAttributeException("Invalid encrypted data format for {$key}");
        }

        if (! is_string($data['ciphertext']) || ! is_string($data['nonce'])) {
            throw new CorruptedEncryptedAttributeException("Invalid ciphertext/nonce types for {$key}");
        }

        $ciphertext = base64_decode($data['ciphertext'], true);
        $nonce = base64_decode($data['nonce'], true);

        if ($ciphertext === false || $nonce === false) {
            throw new CorruptedEncryptedAttributeException("Failed to decode base64 data for {$key}");
        }

        try {
            $tenant = $attributes['tenant_id'] ?? null;
            $context = $this->column === null
                ? null : $this->context($model, $tenant, $attributes[$model->getKeyName()] ?? null);
            $plaintext = app(TenantDekReader::class)->decrypt($tenant, $ciphertext, $nonce, $context);
        } catch (TenantKeyDecryptionException $exception) {
            throw new CorruptedEncryptedAttributeException(
                "Failed to decrypt encrypted data for {$key}",
                previous: $exception,
            );
        }

        if ($this->type === 'string') {
            return $plaintext;
        }

        try {
            $decoded = json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new CorruptedEncryptedAttributeException("Expected encrypted array for {$key}");
            }

            return $decoded;
        } catch (JsonException $exception) {
            throw new CorruptedEncryptedAttributeException("Invalid encrypted array for {$key}", previous: $exception);
        } finally {
            sodium_memzero($plaintext);
        }
    }

    /**
     * Prepare the given value for storage (encrypt).
     *
     * @param  array<string, mixed>  $attributes
     * @return string|array<string, string|null>|null
     */
    public function set(Model $model, string $key, #[\SensitiveParameter] mixed $value, array $attributes): string|array|null
    {
        if ($value === null) {
            return $this->column === null ? null : [$this->column => null];
        }

        if ($this->type === 'array') {
            if (! is_array($value)) {
                throw new \RuntimeException("Expected array value for {$key}");
            }

            $value = json_encode($value, JSON_THROW_ON_ERROR);
        }

        if (! is_string($value)) {
            throw new \RuntimeException("Expected string value for {$key}, got ".gettype($value));
        }

        if (! $model instanceof TenantEncryptedModel) {
            throw new \LogicException('Tenant DEK writes require a persistence fence.');
        }

        // Eloquent normally allocates UUIDs after it fills the model. A bound
        // cast returns the generated identifier with its ciphertext so Eloquent
        // persists the exact record authenticated by the initial write.
        $record = $this->column === null ? null : ($model->getKey() ?? $model->newUniqueId());
        $context = $this->column === null ? null : $this->context($model, $attributes['tenant_id'] ?? null, $record);

        $envelope = app(TenantKekRegistry::class)->withLease(function () use ($model, $attributes, $value, $context, $record): string {
            $tenantKey = TenantKey::forTenant($attributes['tenant_id'] ?? null);
            $encrypted = $tenantKey->encrypt($value, $context);
            $model->rememberTenantDekWrite($tenantKey->tenant_id, $tenantKey->key_version, is_string($record) ? $record : null);

            return json_encode([
                'ciphertext' => base64_encode($encrypted['ciphertext']),
                'nonce' => base64_encode($encrypted['nonce']),
            ], JSON_THROW_ON_ERROR);
        });

        return $this->column === null ? $envelope : [
            $model->getKeyName() => is_string($record) ? $record : null,
            $this->column => $envelope,
        ];
    }

    private function context(Model $model, mixed $tenant, mixed $record): string
    {
        $id = Tenant::parseId($tenant);
        if ($id === null || ! is_string($record) || ! Str::isUuid($record)) {
            throw new CorruptedEncryptedAttributeException('Encrypted field context is missing its owner.');
        }

        return json_encode(['secpal/tenant-field/v1', $id, $model->getTable(), strtolower($record), $this->column], JSON_THROW_ON_ERROR);
    }
}
