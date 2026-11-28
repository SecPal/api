<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services;

use App\Models\Site;
use App\Models\SiteAssignment;
use App\Repositories\DomainAccessRepository;
use App\Support\SiteCoverage;

class OrganizationalUnitAssignmentService
{
    public function __construct(private readonly DomainAccessRepository $domainAccess) {}

    /** @param array<string, mixed> $validated */
    public function siteUpdateExpandsCoverage(Site $site, array $validated): bool
    {
        $updatedSite = clone $site;
        $updatedSite->fill($validated);

        return SiteCoverage::siteExpands($site, $updatedSite);
    }

    /** @param array<string, mixed> $validated */
    public function assignmentUpdateExpandsCoverage(SiteAssignment $assignment, array $validated): bool
    {
        $updatedAssignment = clone $assignment;
        $updatedAssignment->fill($validated);

        return SiteCoverage::assignmentExpands($assignment, $updatedAssignment);
    }

    public function siteAcceptsAssignments(?Site $site): bool
    {
        if ($site === null) {
            return false;
        }

        return $this->domainAccess->siteDomainIsActive(
            $site->tenant_id,
            $site->customer_id,
            $site->legal_entity_id,
            $site->establishment_id,
        );
    }

    /** @param array<string, mixed> $validated */
    public function siteTargetDomainIsActive(Site $site, array $validated): bool
    {
        $customerId = $validated['customer_id'] ?? $site->customer_id;
        $legalEntityId = $validated['legal_entity_id'] ?? $site->legal_entity_id;
        $establishmentId = $validated['establishment_id'] ?? $site->establishment_id;

        if (! is_string($customerId) || ! is_string($legalEntityId) || ! is_string($establishmentId)) {
            return false;
        }

        return $this->domainAccess->siteDomainIsActive(
            $site->tenant_id,
            $customerId,
            $legalEntityId,
            $establishmentId,
        );
    }
}
