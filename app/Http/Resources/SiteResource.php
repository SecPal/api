<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API Resource for Site model.
 *
 * Transforms Site model data for API responses.
 *
 * @see SecPal/api#314 Site CRUD API endpoints
 *
 * @mixin \App\Models\Organization\Site
 */
class SiteResource extends JsonResource
{
    /** @param array{access_instructions?: ?string, notes?: ?string} $internal */
    public function __construct(mixed $resource, private readonly array $internal = [])
    {
        parent::__construct($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'establishment_id' => $this->establishment_id,
            'site_number' => $this->site_number,
            'name' => $this->name,
            'type' => $this->type,
            'address' => $this->address,
            'full_address' => $this->full_address,
            'contact' => $this->contact,
            ...$this->internal,
            'metadata' => $this->metadata,
            'is_active' => $this->is_active,
            'is_expired' => $this->is_expired,
            'valid_from' => $this->valid_from?->toDateString(),
            'valid_until' => $this->valid_until?->toDateString(),

            // Relationships
            'customer' => new CustomerResource($this->whenLoaded('customer')),
            'cost_centers_count' => $this->whenCounted('costCenters'),

            // Timestamps
            'created_at' => \App\Support\ApiTimestamp::format($this->created_at),
            'updated_at' => \App\Support\ApiTimestamp::format($this->updated_at),
            'deleted_at' => \App\Support\ApiTimestamp::nullable($this->deleted_at),
        ];
    }
}
