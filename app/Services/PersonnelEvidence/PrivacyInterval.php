<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use InvalidArgumentException;

final readonly class PrivacyInterval
{
    /** @param list<PrivacyDecision> $entries */
    public function __construct(
        public string $stream,
        public string $recoverySet,
        public int $snapshotSequence,
        public int $latestSequence,
        public array $entries,
        public string $signature,
        public ?string $coverageEvidenceId = null,
        public ?string $failureClass = null,
        public ?string $coverageSignature = null,
    ) {}

    public function checkpoint(): string
    {
        $digest = hash_init('sha256');
        foreach ($this->entries as $entry) {
            hash_update($digest, $entry->canonicalBytes());
        }

        return json_encode([
            'secpal/personnel-privacy/recovery-checkpoint/v1', $this->stream, $this->recoverySet,
            $this->snapshotSequence, $this->latestSequence, hash_final($digest),
        ], JSON_THROW_ON_ERROR);
    }

    public function serialized(): string
    {
        return json_encode([
            'secpal/personnel-privacy/recovery-interval/v1', $this->stream, $this->recoverySet,
            $this->snapshotSequence, $this->latestSequence,
            array_map(static fn (PrivacyDecision $decision): string => $decision->canonicalBytes(), $this->entries),
            $this->signature,
            $this->coverageEvidenceId, $this->failureClass, $this->coverageSignature,
        ], JSON_THROW_ON_ERROR);
    }

    public static function parse(string $contents): self
    {
        $data = json_decode($contents, true, depth: 4, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! array_is_list($data) || count($data) !== 10
            || $data[0] !== 'secpal/personnel-privacy/recovery-interval/v1'
            || ! is_string($data[1]) || ! is_string($data[2]) || ! is_int($data[3]) || ! is_int($data[4])
            || ! is_array($data[5]) || ! array_is_list($data[5])
            || ! array_all($data[5], static fn (mixed $entry): bool => is_string($entry)) || ! is_string($data[6])
            || ($data[7] !== null && ! is_string($data[7])) || ($data[8] !== null && ! is_string($data[8]))
            || ($data[9] !== null && ! is_string($data[9]))) {
            throw new InvalidArgumentException('Invalid personnel privacy interval.');
        }

        /** @var list<string> $entries */
        $entries = $data[5];

        return new self(
            $data[1], $data[2], $data[3], $data[4], array_map(PrivacyDecision::fromBytes(...), $entries),
            $data[6], $data[7], $data[8], $data[9],
        );
    }

    /** The RecoverySet authority attests coverage beyond the journal's own observations. */
    public function coverageStatement(): string
    {
        return json_encode([
            'secpal/personnel-privacy/committed-coverage/v1',
            hash('sha256', $this->checkpoint()), $this->coverageEvidenceId, $this->failureClass,
        ], JSON_THROW_ON_ERROR);
    }

    public function isContinuous(): bool
    {
        if (! PrivacyDecision::isCanonicalId($this->stream) || ! PrivacyDecision::isCanonicalId($this->recoverySet)
            || $this->snapshotSequence < 0 || $this->latestSequence < $this->snapshotSequence
            || ! array_is_list($this->entries) || count($this->entries) !== $this->latestSequence - $this->snapshotSequence) {
            return false;
        }
        $sequence = $this->snapshotSequence;
        foreach ($this->entries as $entry) {
            if ($entry->sequence !== ++$sequence) {
                return false;
            }
        }

        return true;
    }
}
