<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;

trait HasSitePresentation
{
    /**
     * Get the full formatted address as a string.
     *
     * Combines the street line, postal code, and city from the address array
     * into a single comma-separated string.
     *
     * @return Attribute<string, never>
     */
    protected function fullAddress(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if (! is_array($this->address)) {
                    return '';
                }

                $street = $this->address['street'] ?? null;
                $houseNumber = $this->address['house_number'] ?? null;
                $streetLine = trim(
                    (is_string($street) ? $street : '').' '.(is_string($houseNumber) ? $houseNumber : '')
                );

                /** @var array<int, string> $parts */
                $parts = array_values(array_filter([
                    $streetLine,
                    $this->address['postal_code'] ?? null,
                    $this->address['city'] ?? null,
                ], static fn (mixed $part): bool => is_string($part) && $part !== ''));

                return implode(', ', $parts);
            }
        );
    }

    /**
     * Check if the site validity period has expired.
     *
     * A site is considered expired if:
     * - valid_until is set AND is in the past
     *
     * @return Attribute<bool, never>
     */
    protected function isExpired(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->valid_until !== null && $this->valid_until->isPast()
        );
    }
}
