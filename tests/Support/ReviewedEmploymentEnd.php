<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace Tests\Support;

use App\Models\Employment\EmploymentPeriod;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\PersonnelEvidence\EmploymentEndBasis;
use App\Services\PersonnelEvidence\EmploymentEndDecision;
use App\Services\PersonnelEvidence\EvidenceAction;
use App\Services\PersonnelEvidence\PersonnelEmploymentEnd;
use App\Services\PersonnelEvidence\PersonnelEvidenceService;
use App\Services\PersonnelEvidence\RetentionApproval;
use App\Services\PersonnelEvidence\RetentionRule;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class ReviewedEmploymentEnd
{
    /** @return Closure(): EmploymentPeriod */
    public static function prepare(EmploymentPeriod $period, CarbonImmutable $end): Closure
    {
        Storage::fake('local');
        $reviewer = User::factory()->create();
        $member = app(TenantMembershipService::class)->link($period->tenant_id, $reviewer->id, null);
        $basis = EmploymentEndBasis::CourtDecisionOrSettlement;
        $classification = $basis->classification();
        $at = now()->toImmutable();
        foreach ([EvidenceAction::Create, EvidenceAction::Retention, EvidenceAction::Observe, EvidenceAction::Approve] as $action) {
            DB::transaction(fn () => app(AccessAssignmentRepository::class)->issue($member, null, AccessAssignmentInput::permission(
                $classification->permission($action), [AccessScope::tenant()], $at->subDay(), null,
            ), []));
        }
        $purpose = new RetentionApproval(RetentionRule::ReviewedPurpose, 'synthetic-court-review', 'GDPR Art. 6(1)(f)',
            (string) Str::uuid7(), $at, $at->addMonth(), specificAuthorityReference: (string) Str::uuid7());
        $evidence = app(PersonnelEvidenceService::class)->create(
            $member, $period->tenant_id, $period->employee_id, $classification,
            UploadedFile::fake()->createWithContent('decision.pdf', "%PDF-1.4\n% Synthetic decision"),
            'Court decision', [$purpose],
        );
        $service = app(PersonnelEmploymentEnd::class);
        $boundary = $service->reviewBoundary($member, $period->tenant_id, $period->id, $evidence, $basis, $end, (string) Str::uuid7());
        $decision = new EmploymentEndDecision($basis, $evidence, (string) Str::uuid7(), 'Reviewed end', $end, boundaryId: $boundary);

        return static fn (): EmploymentPeriod => $service->apply($member, $period->tenant_id, $period->id, $decision);
    }
}
