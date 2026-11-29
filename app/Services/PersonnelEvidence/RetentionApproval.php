<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Str;

/** The facts recorded by a specifically authorized retention reviewer. */
final readonly class RetentionApproval
{
    public function __construct(
        public RetentionRule $rule,
        public string $ruleVersion,
        public string $legalBasis,
        public string $applicabilityReference,
        public CarbonImmutable $sourceReviewedOn,
        public CarbonImmutable $reviewDueAt,
        public ?string $specificAuthorityReference = null,
        public ?string $employmentPeriodId = null,
    ) {}

    /** @param list<self> $approvals */
    public static function validateFor(EvidenceClassification $classification, array $approvals, CarbonImmutable $at): void
    {
        if ($approvals === []) {
            throw new DomainException('Collection requires an applicable, reviewed purpose and a review date.');
        }
        foreach ($approvals as $approval) {
            $approval->validate($classification, count($approvals), $at);
        }
    }

    private function validate(EvidenceClassification $classification, int $purposeCount, CarbonImmutable $at): void
    {
        $compatible = match ($this->rule) {
            RetentionRule::GuardEmploymentEnd, RetentionRule::GuardContractEnd, RetentionRule::GuardRecordCreated => $classification === EvidenceClassification::Qualification,
            RetentionRule::BwrUploadCopy => $classification === EvidenceClassification::BwrUpload && $purposeCount === 1,
            RetentionRule::WorkAuthorizationCopy => $classification === EvidenceClassification::WorkAuthorization,
            RetentionRule::ClaimDefenseReview => in_array($classification, [
                EvidenceClassification::Agreement, EvidenceClassification::Termination, EvidenceClassification::Dispute,
            ], true),
            RetentionRule::RedundantMaterial => in_array($classification, [
                EvidenceClassification::Onboarding, EvidenceClassification::Agreement, EvidenceClassification::Termination,
            ], true),
            RetentionRule::ReviewedPurpose => $classification !== EvidenceClassification::BwrUpload && $this->hasSpecificAuthority(),
        };
        if (in_array($classification, [EvidenceClassification::Health, EvidenceClassification::CriminalRecords], true)
            && ! $this->hasSpecificAuthority()) {
            $compatible = false;
        }
        if (! $compatible || trim($this->legalBasis) === '' || mb_strlen($this->legalBasis) > 128
            || $this->rule->usesEmploymentEnd() !== ($this->employmentPeriodId !== null)
            || ($this->employmentPeriodId !== null && ! PrivacyDecision::isCanonicalId($this->employmentPeriodId))
            || ! Str::isUuid($this->applicabilityReference) || $this->sourceReviewedOn > $at || $this->reviewDueAt <= $at
            || ($this->rule === RetentionRule::ReviewedPurpose
                ? trim($this->ruleVersion) === '' || strlen($this->ruleVersion) > 80
                : $this->ruleVersion !== RetentionRule::VERSION)) {
            throw new DomainException('The purpose requires a current applicable source review before collection.');
        }
    }

    private function hasSpecificAuthority(): bool
    {
        return $this->specificAuthorityReference !== null && Str::isUuid($this->specificAuthorityReference);
    }
}
