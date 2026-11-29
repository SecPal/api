<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace App\Policies;

use App\Models\ServiceBooking;
use App\Models\User;
use App\Services\Access\CustomerScopeAccess;
use Illuminate\Auth\Access\Response;

final readonly class ServiceBookingPolicy
{
    public function __construct(private CustomerScopeAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->customerIds($user, 'service_bookings.read') !== [];
    }

    public function view(User $user, ServiceBooking $record): Response
    {
        return $this->record($user, $record, 'service_bookings.read');
    }

    public function create(User $user): bool
    {
        return $this->access->customerIds($user, 'service_bookings.create') !== [];
    }

    public function update(User $user, ?ServiceBooking $record = null): bool|Response
    {
        return $record === null
            ? $this->access->customerIds($user, 'service_bookings.update') !== []
            : $this->record($user, $record, 'service_bookings.update');
    }

    public function retire(User $user, ?ServiceBooking $record = null): bool|Response
    {
        return $record === null
            ? $this->access->customerIds($user, 'service_bookings.retire') !== []
            : $this->record($user, $record, 'service_bookings.retire');
    }

    private function record(User $user, ServiceBooking $record, string $permission): Response
    {
        return $this->access->allows($user, $permission, $record->tenant_id, $record->contract->customer_id)
            ? Response::allow() : Response::denyAsNotFound();
    }
}
