<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace App\Policies;

use App\Models\Contract;
use App\Models\User;
use App\Services\Access\CustomerScopeAccess;
use Illuminate\Auth\Access\Response;

final readonly class ContractPolicy
{
    public function __construct(private CustomerScopeAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->customerIds($user, 'contracts.read') !== [];
    }

    public function view(User $user, Contract $record): Response
    {
        return $this->record($user, $record, 'contracts.read');
    }

    public function create(User $user): bool
    {
        return $this->access->customerIds($user, 'contracts.create') !== [];
    }

    public function update(User $user, ?Contract $record = null): bool|Response
    {
        return $record === null
            ? $this->access->customerIds($user, 'contracts.update') !== []
            : $this->record($user, $record, 'contracts.update');
    }

    public function retire(User $user, ?Contract $record = null): bool|Response
    {
        return $record === null
            ? $this->access->customerIds($user, 'contracts.retire') !== []
            : $this->record($user, $record, 'contracts.retire');
    }

    private function record(User $user, Contract $record, string $permission): Response
    {
        return $this->access->allows($user, $permission, $record->tenant_id, $record->customer_id)
            ? Response::allow() : Response::denyAsNotFound();
    }
}
