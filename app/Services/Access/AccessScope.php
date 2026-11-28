<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AccessScope
{
    private function __construct(public AccessScopeType $type, public ?string $id) {}

    public static function make(AccessScopeType $type, ?string $id): self
    {
        if ($type === AccessScopeType::Tenant ? $id !== null : ($id === null || ! Str::isUuid($id))) {
            throw new InvalidArgumentException('Invalid access scope.');
        }

        return new self($type, $id === null ? null : strtolower($id));
    }

    public static function tenant(): self
    {
        return self::make(AccessScopeType::Tenant, null);
    }

    public static function establishment(string $id): self
    {
        return self::make(AccessScopeType::Establishment, $id);
    }

    public static function customer(string $id): self
    {
        return self::make(AccessScopeType::Customer, $id);
    }

    public static function site(string $id): self
    {
        return self::make(AccessScopeType::Site, $id);
    }

    public static function linkedEmployee(string $id): self
    {
        return self::make(AccessScopeType::LinkedEmployee, $id);
    }

    /** A Tenant assignment contains its applicable concrete scopes. */
    public function covers(self $target): bool
    {
        return $this->type === AccessScopeType::Tenant
            || ($this->type === $target->type && $this->id === $target->id);
    }

    public function key(): string
    {
        return $this->type->value.':'.($this->id ?? '');
    }
}
