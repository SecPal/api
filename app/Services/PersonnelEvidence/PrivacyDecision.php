<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Minimal portable record of an already authorized application decision. */
final readonly class PrivacyDecision
{
    public function __construct(
        public int $sequence,
        public int $tenantId,
        public string $documentId,
        public string $objectVersion,
        public PrivacyAction $action,
        public string $purposeId,
        public string $actorMembershipId,
        public CarbonImmutable $effectiveAt,
        public ?CarbonImmutable $reviewDueAt = null,
        public ?string $authorityReference = null,
        public ?CarbonImmutable $eventAt = null,
        public ?string $reviewReference = null,
    ) {
        if ($sequence < 1 || $tenantId < 1 || ! self::isCanonicalId($documentId)
            || ! self::isCanonicalId($purposeId) || ! self::isCanonicalId($actorMembershipId)
            || preg_match('/\A[a-f0-9]{64}\z/', $objectVersion) !== 1
            || ($authorityReference !== null && ! self::isCanonicalId($authorityReference))
            || ($eventAt !== null) !== $action->recordsPurposeEvent()
            || ($action->recordsPurposeEvent() && $authorityReference === null)
            || ($reviewDueAt !== null) !== ($action->createsHold() || $action === PrivacyAction::ReopenPurpose)
            || ($reviewReference !== null) !== ($action === PrivacyAction::ReopenPurpose)
            || ($reviewReference !== null && ! self::isCanonicalId($reviewReference))
            || ($reviewDueAt !== null && $reviewDueAt <= $effectiveAt)) {
            throw new InvalidArgumentException('Invalid personnel privacy decision.');
        }
    }

    public function canonicalBytes(): string
    {
        return json_encode([
            'secpal/personnel-privacy/decision/v1',
            $this->sequence,
            $this->tenantId,
            $this->documentId,
            $this->objectVersion,
            $this->action->value,
            $this->purposeId,
            $this->actorMembershipId,
            $this->effectiveAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
            $this->reviewDueAt?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            $this->authorityReference,
            $this->eventAt?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            $this->reviewReference,
        ], JSON_THROW_ON_ERROR);
    }

    public function receipt(string $stream): string
    {
        return json_encode([
            'secpal/personnel-privacy/durable-receipt/v1', $stream, $this->sequence, hash('sha256', $this->canonicalBytes()),
        ], JSON_THROW_ON_ERROR);
    }

    public static function fromBytes(string $bytes): self
    {
        $fields = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($fields) || ! array_is_list($fields) || count($fields) !== 13
            || ! is_int($fields[1]) || ! is_int($fields[2])
            || ! is_string($fields[3]) || ! is_string($fields[4]) || ! is_string($fields[5])
            || ! is_string($fields[6]) || ! is_string($fields[7]) || ! is_string($fields[8])
            || ($fields[9] !== null && ! is_string($fields[9])) || ($fields[10] !== null && ! is_string($fields[10]))
            || ($fields[11] !== null && ! is_string($fields[11])) || ($fields[12] !== null && ! is_string($fields[12]))) {
            throw new InvalidArgumentException('Invalid personnel privacy decision encoding.');
        }
        $decision = new self($fields[1], $fields[2], $fields[3], $fields[4], PrivacyAction::from($fields[5]), $fields[6], $fields[7],
            CarbonImmutable::parse($fields[8]), $fields[9] === null ? null : CarbonImmutable::parse($fields[9]), $fields[10],
            $fields[11] === null ? null : CarbonImmutable::parse($fields[11]), $fields[12]);
        if ($decision->canonicalBytes() !== $bytes) {
            throw new InvalidArgumentException('Noncanonical personnel privacy decision.');
        }

        return $decision;
    }

    public static function isCanonicalId(string $id): bool
    {
        return Str::isUuid($id) && strtolower($id) === $id;
    }
}
