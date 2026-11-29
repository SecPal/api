<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Models\Tenant;
use App\Models\TenantKey;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class TenantProvisioner
{
    public function __construct(private readonly TenantKekRegistry $kek) {}

    public function create(string $name): TenantKey
    {
        $name = $this->displayName($name);

        return $this->kek->withLease(function () use ($name): TenantKey {
            $this->kek->initialize(requireUninitialized: ! Tenant::query()->exists());

            return $this->attach(Tenant::query()->create(['name' => $name]));
        }, exclusive: true);
    }

    public function setup(?string $name = null): ?TenantKey
    {
        return $this->kek->withLease(function () use ($name): ?TenantKey {
            if (Tenant::query()->exists()) {
                $this->kek->verifyTenantInventory();

                return null;
            }

            $name = $this->displayName($name ?? '');
            $this->kek->initialize(requireUninitialized: true);

            return $this->attach(Tenant::query()->create(['name' => $name]));
        }, exclusive: true);
    }

    private function displayName(string $name): string
    {
        $name = Str::trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('A Tenant display name is required.');
        }

        return $name;
    }

    private function attach(Tenant $tenant): TenantKey
    {
        return $tenant->key()->create(TenantKey::generateEnvelopeKeys($tenant->id));
    }
}
