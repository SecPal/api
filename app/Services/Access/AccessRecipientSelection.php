<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\TenantMembership;
use App\Repositories\AccessRecipientRepository;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class AccessRecipientSelection
{
    public function __construct(private AccessAssignmentService $access, private AccessRecipientRepository $recipients) {}

    /** @return array{data: list<array{membership_id: string, display_name: ?string, status: string}>, next_cursor: ?string} */
    public function page(TenantMembership $actor, ?string $search, ?string $after): array
    {
        $permissions = [AccessPermissionCatalog::DISCOVER_RECIPIENTS, AccessPermissionCatalog::READ];
        $snapshot = $this->access->scopeSnapshot($actor, $permissions);
        $discover = $this->recipientIds($snapshot['scopes'][AccessPermissionCatalog::DISCOVER_RECIPIENTS]);
        if ($discover === []) {
            throw new AuthorizationException;
        }

        return $this->recipients->page(
            $actor->tenant_id,
            $discover,
            $this->recipientIds($snapshot['scopes'][AccessPermissionCatalog::READ]),
            $search,
            $after,
            $snapshot['checked_at'],
        );
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @return list<string>|null
     */
    private function recipientIds(array $scopes): ?array
    {
        $ids = [];
        foreach ($scopes as $scope) {
            if ($scope->type === AccessScopeType::Tenant) {
                return null;
            }
            if ($scope->type === AccessScopeType::RecipientMembership && $scope->id !== null) {
                $ids[] = $scope->id;
            }
        }

        return $ids;
    }
}
