<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\PersonnelEvidence\PrivacyAction;
use App\Services\PersonnelEvidence\PrivacyDecision;
use App\Services\PersonnelEvidence\PrivacyInterval;
use Illuminate\Support\Str;

it('binds an ordered complete interval to its stream, RecoverySet and exact decisions', function (): void {
    $stream = (string) Str::uuid7();
    $recoverySet = (string) Str::uuid7();
    $document = (string) Str::uuid7();
    $actor = (string) Str::uuid7();
    $target = (string) Str::uuid7();
    $version = hash('sha256', 'opaque version');
    $at = now()->toImmutable();
    $restrict = new PrivacyDecision(4, 1, $document, $version, PrivacyAction::Restrict, $target, $actor, $at, $at->addDay());
    $release = new PrivacyDecision(5, 1, $document, $version, PrivacyAction::Release, $target, $actor, $at);
    $otherTenant = new PrivacyDecision(4, 2, $document, $version, PrivacyAction::Restrict, $target, $actor, $at, $at->addDay());
    $interval = new PrivacyInterval($stream, $recoverySet, 3, 5, [$restrict, $release], 'signature');
    $altered = new PrivacyInterval($stream, $recoverySet, 3, 5, [$otherTenant, $release], 'signature');

    expect($interval->isContinuous())->toBeTrue()
        ->and((new PrivacyInterval($stream, $recoverySet, 3, 5, [$release, $restrict], 'signature'))->isContinuous())->toBeFalse()
        ->and((new PrivacyInterval($stream, $recoverySet, 3, 5, [$release], 'signature'))->isContinuous())->toBeFalse()
        ->and($interval->checkpoint())->not->toBe($altered->checkpoint())
        ->and(PrivacyDecision::fromBytes($restrict->canonicalBytes())->canonicalBytes())->toBe($restrict->canonicalBytes());
});
