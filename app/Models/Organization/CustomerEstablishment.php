<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models\Organization;

use App\Models\CustomerEstablishmentRecord;
use Database\Factories\CustomerEstablishmentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property-read Establishment $establishment */
#[UseFactory(CustomerEstablishmentFactory::class)]
final class CustomerEstablishment extends CustomerEstablishmentRecord
{
    /** @use HasFactory<CustomerEstablishmentFactory> */
    use HasFactory, HasUuids;

    /** @return BelongsTo<Establishment, $this> */
    public function establishment(): BelongsTo
    {
        return $this->belongsTo(Establishment::class);
    }
}
