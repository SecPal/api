<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\Access\AccessAssignmentSchema;
use App\Services\EmployeeEstablishmentAssignmentSchema;
use App\Services\EmploymentSchema;
use App\Services\Invitations\TenantInvitationSchema;
use App\Services\MembershipContext\FunctionalUserSchema;
use App\Services\MembershipContext\MembershipContextSchema;
use App\Services\PersonnelEvidence\PersonnelEvidenceSchema;
use App\Services\TenantMembershipSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(EmploymentSchema::class)->apply();
        app(TenantMembershipSchema::class)->apply();
        app(EmployeeEstablishmentAssignmentSchema::class)->apply();
        app(AccessAssignmentSchema::class)->apply();
        app(MembershipContextSchema::class)->apply();
        app(TenantInvitationSchema::class)->apply();
        app(PersonnelEvidenceSchema::class)->apply();
        app(FunctionalUserSchema::class)->apply();
    }

    public function down(): void
    {
        throw new RuntimeException('The functional Tenant baseline cannot be rolled back to the retired hierarchy.');
    }
};
