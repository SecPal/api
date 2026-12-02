<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use App\Services\Access\AccessScope;
use App\Services\MembershipContext\AuthorizationGeneration;

/** Values resolved by the server before issuing or consuming a Work proof. */
final readonly class WorkEndpointProofBinding
{
    public function __construct(
        private int $tenantId,
        private string $membershipId,
        private AuthorizationGeneration $credential,
        public string $endpointKeyDigest,
        private string $audience,
        private string $action,
        private AccessScope $scope,
        private string $requestDigest,
    ) {}

    public function digest(): string
    {
        return hash('sha256', json_encode([
            $this->tenantId,
            $this->membershipId,
            $this->credential->userId,
            $this->credential->id,
            $this->credential->transport,
            $this->endpointKeyDigest,
            $this->audience,
            $this->action,
            $this->scope->key(),
            $this->requestDigest,
        ], JSON_THROW_ON_ERROR));
    }
}
