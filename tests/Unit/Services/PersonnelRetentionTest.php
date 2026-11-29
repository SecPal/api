<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\PersonnelEvidence\EvidenceClassification;
use App\Services\PersonnelEvidence\RetentionApproval;
use App\Services\PersonnelEvidence\RetentionRule;
use App\Services\PersonnelEvidence\RetentionState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

it('uses the type-specific German calendar event and protects the entire last day', function (): void {
    $event = CarbonImmutable::parse('2026-12-31T23:30:00Z');
    $lastMinute = CarbonImmutable::parse('2030-12-31T22:59:59Z');
    $boundary = CarbonImmutable::parse('2030-12-31T23:00:00Z');

    foreach ([RetentionRule::GuardEmploymentEnd, RetentionRule::GuardContractEnd, RetentionRule::GuardRecordCreated] as $rule) {
        expect($rule->evaluate($event, $lastMinute)->state)->toBe(RetentionState::Retain)
            ->and($rule->evaluate($event, $boundary)->state)->toBe(RetentionState::Review)
            ->and($rule->evaluate($event, $boundary)->boundary?->equalTo($boundary))->toBeTrue();
    }
});

it('distinguishes confirmed upload cleanup, residence-copy retention and the claims review target', function (): void {
    $event = CarbonImmutable::parse('2026-06-03T10:00:00+02:00');
    $pastReview = CarbonImmutable::parse('2030-01-01T00:00:00+01:00');

    expect(RetentionRule::BwrUploadCopy->evaluate(null, $event)->state)->toBe(RetentionState::AwaitEvent)
        ->and(RetentionRule::BwrUploadCopy->evaluate($event, $event->subMicrosecond())->state)->toBe(RetentionState::AwaitEvent)
        ->and(RetentionRule::BwrUploadCopy->evaluate($event, $event)->state)->toBe(RetentionState::RequiredDestruction)
        ->and(RetentionRule::WorkAuthorizationCopy->evaluate($event, $event->subMicrosecond())->state)->toBe(RetentionState::Retain)
        ->and(RetentionRule::WorkAuthorizationCopy->evaluate($event, $event)->state)->toBe(RetentionState::Review)
        ->and(RetentionRule::ClaimDefenseReview->evaluate($event, $pastReview)->state)->toBe(RetentionState::Review)
        ->and(RetentionRule::RedundantMaterial->evaluate($event, $event)->state)->toBe(RetentionState::PurposeEnded);
});

it('exposes the rule provenance and does not present a claims review target as a legal deadline', function (): void {
    expect(RetentionRule::GuardEmploymentEnd->source())->toBe('BewachV § 21 Abs. 4 Nr. 2')
        ->and(RetentionRule::GuardContractEnd->source())->toBe('BewachV § 21 Abs. 4 Nr. 1')
        ->and(RetentionRule::GuardRecordCreated->source())->toBe('BewachV § 21 Abs. 4 Satz 1')
        ->and(RetentionRule::ClaimDefenseReview->source())->toBe('SecPal/api#3113')
        ->and(RetentionRule::ClaimDefenseReview->evaluate(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-01-01'))->state)
        ->toBe(RetentionState::Review);
});

it('requires a bounded current review and keeps a BWR upload copy purpose separate', function (): void {
    $at = CarbonImmutable::parse('2026-11-29T12:00:00+01:00');
    $reference = (string) Str::uuid7();
    $bwr = new RetentionApproval(RetentionRule::BwrUploadCopy, RetentionRule::VERSION, 'GDPR Art. 6(1)(c)',
        $reference, $at, $at->addDay());
    $residence = new RetentionApproval(RetentionRule::WorkAuthorizationCopy, RetentionRule::VERSION, 'GDPR Art. 6(1)(c)',
        $reference, $at, $at->addMonth(), employmentPeriodId: (string) Str::uuid7());
    $stale = new RetentionApproval(RetentionRule::BwrUploadCopy, RetentionRule::VERSION, 'GDPR Art. 6(1)(c)',
        $reference, $at->subWeek(), $at->subDay());

    expect(fn () => RetentionApproval::validateFor(EvidenceClassification::BwrUpload, [$bwr], $at))->not->toThrow(Throwable::class)
        ->and(fn () => RetentionApproval::validateFor(EvidenceClassification::WorkAuthorization, [$residence], $at))->not->toThrow(Throwable::class)
        ->and(fn () => RetentionApproval::validateFor(EvidenceClassification::BwrUpload, [$bwr, $residence], $at))->toThrow(DomainException::class)
        ->and(fn () => RetentionApproval::validateFor(EvidenceClassification::BwrUpload, [$stale], $at))->toThrow(DomainException::class)
        ->and(fn () => RetentionApproval::validateFor(EvidenceClassification::Health, [], $at))->toThrow(DomainException::class);
});
