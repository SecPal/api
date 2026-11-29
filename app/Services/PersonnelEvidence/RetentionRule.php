<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use Carbon\CarbonImmutable;

/** Evaluate a single purpose after its applicability and trigger are verified. */
enum RetentionRule: string
{
    public const VERSION = 'de-2026-11-29.v1';

    case GuardEmploymentEnd = 'guard_employment_end';
    case GuardContractEnd = 'guard_contract_end';
    case GuardRecordCreated = 'guard_record_created';
    case BwrUploadCopy = 'bwr_upload_copy';
    case WorkAuthorizationCopy = 'work_authorization_copy';
    case ClaimDefenseReview = 'claim_defense_review';
    case RedundantMaterial = 'redundant_material';
    case ReviewedPurpose = 'reviewed_purpose';

    public function source(): string
    {
        return match ($this) {
            self::GuardEmploymentEnd => 'BewachV § 21 Abs. 4 Nr. 2',
            self::GuardContractEnd => 'BewachV § 21 Abs. 4 Nr. 1',
            self::GuardRecordCreated => 'BewachV § 21 Abs. 4 Satz 1',
            self::BwrUploadCopy => 'GewO § 11b Abs. 5 Satz 3',
            self::WorkAuthorizationCopy => 'AufenthG § 4a Abs. 5 Satz 3 Nr. 2',
            self::ClaimDefenseReview => 'SecPal/api#3113',
            self::RedundantMaterial => 'GDPR Art. 5(1)(c), (e), Art. 17(1)(a)',
            self::ReviewedPurpose => 'Customer-specific approved source',
        };
    }

    public function usesEmploymentEnd(): bool
    {
        return in_array($this, [self::WorkAuthorizationCopy, self::GuardEmploymentEnd, self::ClaimDefenseReview], true);
    }

    public function evaluate(?CarbonImmutable $event, CarbonImmutable $at): RetentionDecision
    {
        if ($event === null) {
            return new RetentionDecision(match ($this) {
                self::WorkAuthorizationCopy, self::ClaimDefenseReview, self::ReviewedPurpose => RetentionState::Retain,
                default => RetentionState::AwaitEvent,
            });
        }

        $boundary = match ($this) {
            self::GuardEmploymentEnd, self::GuardContractEnd, self::GuardRecordCreated, self::ClaimDefenseReview => $event->setTimezone('Europe/Berlin')->startOfYear()->addYears(4),
            default => $event,
        };

        $state = match ($this) {
            self::BwrUploadCopy => $at < $boundary ? RetentionState::AwaitEvent : RetentionState::RequiredDestruction,
            self::RedundantMaterial => $at < $boundary ? RetentionState::AwaitEvent : RetentionState::PurposeEnded,
            self::ClaimDefenseReview => $at < $event ? RetentionState::Retain : RetentionState::Review,
            default => $at < $boundary ? RetentionState::Retain : RetentionState::Review,
        };

        return new RetentionDecision($state, $boundary);
    }
}
