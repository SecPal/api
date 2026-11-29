<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

final readonly class MembershipContext
{
    /** @param list<array{membership_id: string, tenant_name: string, status: 'active'|'planned', selected: bool, employee_id?: string}> $memberships */
    public function __construct(
        public ?string $selectedId,
        private MembershipPreference $preference,
        private array $memberships,
    ) {}

    /** @return array{preference: 'ask'|'resume_last', memberships: list<array{membership_id: string, tenant_name: string, status: 'active'|'planned', selected: bool, employee_id?: string}>} */
    public function wire(): array
    {
        return ['preference' => $this->preference->value, 'memberships' => $this->memberships];
    }
}
