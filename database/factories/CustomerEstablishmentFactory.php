<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Tenant;
use App\Services\EstablishmentService;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CustomerEstablishment> */
class CustomerEstablishmentFactory extends Factory
{
    protected $model = CustomerEstablishment::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'customer_id' => self::createCustomer(...),
            'establishment_id' => self::createEstablishment(...),
            'contact_name_plain' => fake()->optional()->name(),
            'phone_plain' => fake()->optional()->phoneNumber(),
            'email_plain' => fake()->optional()->safeEmail(),
            'comments_plain' => fake()->optional()->sentence(),
        ];
    }

    /** @param array<string, mixed> $attributes */
    private static function createCustomer(array $attributes): string
    {
        return Customer::factory()->forTenant(self::tenantId($attributes))->create()->id;
    }

    /** @param array<string, mixed> $attributes */
    private static function createEstablishment(array $attributes): string
    {
        return app(EstablishmentService::class)->create(self::tenantId($attributes), 'Synthetic Establishment', null, [
            'street' => 'Hafenstraße', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
        ])->establishment_id;
    }

    /** @param array<string, mixed> $attributes */
    private static function tenantId(array $attributes): int
    {
        return Tenant::parseId($attributes['tenant_id'] ?? null)
            ?? throw new \LogicException('A Customer Establishment fixture requires a Tenant.');
    }
}
