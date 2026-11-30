<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\PersonnelEvidence\BwrEvidenceKind;
use App\Services\PersonnelEvidence\EmploymentEndBasis;
use App\Services\PersonnelEvidence\EvidenceClassification;
use App\Services\PersonnelEvidence\EvidenceHoldAuthority;
use App\Services\PersonnelEvidence\EvidenceObservation;
use App\Services\PersonnelEvidence\EvidenceSignature;
use App\Services\PersonnelEvidence\RetentionRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use JsonException;

/**
 * @phpstan-type EvidenceCollectionInput array{
 *     classification: string, title: string, file: UploadedFile,
 *     approvals: non-empty-list<array{
 *         rule: string, rule_version: string, legal_basis: string, applicability_reference: string,
 *         source_reviewed_on: string, review_due_at: string,
 *         specific_authority_reference?: string, employment_period_id?: string
 *     }>
 * }
 */
final class PersonnelEvidenceRequest extends FormRequest
{
    private const INSTANT = 'date_format:Y-m-d\TH:i:s\Z';

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        $data = array_filter($this->payload(), is_string(...), ARRAY_FILTER_USE_KEY);
        if (is_string($data['approvals'] ?? null) && ! $this->isJson()) {
            try {
                $data['approvals'] = json_decode($data['approvals'], true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                // Leave the invalid value to the required array rule.
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'create', 'correct' => $this->collectionRules(),
            'observe' => [
                'observation' => ['required', Rule::enum(EvidenceObservation::class)],
                'reference' => ['required', 'uuid'],
                'observed_at' => ['required', self::INSTANT],
                ...(($this->validationData()['observation'] ?? null) === EvidenceObservation::Signature->value
                    ? ['signature_form' => ['required', Rule::enum(EvidenceSignature::class)]] : []),
            ],
            'hold' => [
                'authority' => ['required', Rule::enum(EvidenceHoldAuthority::class)],
                'authority_reference' => ['required', 'uuid'],
                'reason' => ['required', 'string', 'max:1000'],
                'review_due_at' => ['required', self::INSTANT],
            ],
            'releaseHold' => ['release_reference' => ['required', 'uuid']],
            'purposeDecision' => $this->purposeDecisionRules(),
            'erase' => ['review_reference' => ['required', 'uuid']],
            'reviewEndBoundary' => $this->employmentBoundaryRules(),
            'decideEnd' => [
                ...$this->employmentBoundaryRules(),
                'boundary_id' => ['required', 'uuid'],
                'reason' => ['required', 'string', 'max:1000'],
                'observations' => ['sometimes', 'array', 'list', 'max:30'],
                'observations.*' => ['required', 'uuid', 'distinct:ignore_case'],
                'replaces_approval_id' => ['sometimes', 'required', 'uuid'],
                'coverage_establishment_id' => ['sometimes', 'required', 'uuid'],
            ],
            'recordBwr' => $this->bwrRules(),
            default => [],
        };
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fields = array_filter(array_keys($validator->getRules()), static fn (string $key): bool => ! str_contains($key, '.'));
            if (array_diff(array_keys($this->payload()), $fields) !== []) {
                $validator->errors()->add('payload', 'The request contains unsupported fields.');
            }
            if (in_array($this->route()?->getActionMethod(), ['create', 'correct'], true)
                && ! str_starts_with((string) $this->header('Content-Type'), 'multipart/form-data;')) {
                $validator->errors()->add('payload', 'A multipart document is required.');
            }
        });
    }

    /** @return array<array-key, mixed> */
    private function payload(): array
    {
        return $this->isJson() ? $this->json()->all() : [...$this->request->all(), ...$this->allFiles()];
    }

    /** @return array<string, mixed> */
    private function collectionRules(): array
    {
        return [
            'classification' => ['required', Rule::enum(EvidenceClassification::class)->except(EvidenceClassification::BwrUpload)],
            'title' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file'],
            'approvals' => ['required', 'array', 'list', 'min:1'],
            'approvals.*' => ['required', 'array:rule,rule_version,legal_basis,applicability_reference,source_reviewed_on,review_due_at,specific_authority_reference,employment_period_id'],
            'approvals.*.rule' => ['required', Rule::enum(RetentionRule::class)->except(RetentionRule::BwrUploadCopy)],
            'approvals.*.rule_version' => ['required', 'string', 'max:80'],
            'approvals.*.legal_basis' => ['required', 'string', 'max:128'],
            'approvals.*.applicability_reference' => ['required', 'uuid'],
            'approvals.*.source_reviewed_on' => ['required', 'date_format:Y-m-d'],
            'approvals.*.review_due_at' => ['required', self::INSTANT],
            'approvals.*.specific_authority_reference' => ['sometimes', 'required', 'uuid'],
            'approvals.*.employment_period_id' => ['sometimes', 'required', 'uuid'],
        ];
    }

    /** @return array<string, mixed> */
    private function purposeDecisionRules(): array
    {
        return [
            'action' => ['required', Rule::in(['record_event', 'renew_review', 'close', 'review_corrected_end', 'minimize'])],
            ...match ($this->validationData()['action'] ?? null) {
                'record_event' => [
                    'event_reference' => ['required', 'uuid'],
                    'verified_at' => ['sometimes', 'required', self::INSTANT],
                ],
                'renew_review' => [
                    'review_reference' => ['required', 'uuid'],
                    'review_due_at' => ['required', self::INSTANT],
                ],
                'review_corrected_end' => [
                    'end_approval_id' => ['required', 'uuid'],
                    'review_reference' => ['required', 'uuid'],
                    'review_due_at' => ['required', self::INSTANT],
                ],
                'close', 'minimize' => ['review_reference' => ['required', 'uuid']],
                default => [],
            },
        ];
    }

    /** @return array<string, mixed> */
    private function employmentBoundaryRules(): array
    {
        return [
            'basis' => ['required', Rule::enum(EmploymentEndBasis::class)],
            'evidence_id' => ['required', 'uuid'],
            'authority_reference' => ['required', 'uuid'],
            'effective_at' => ['required', self::INSTANT],
        ];
    }

    /** @return array<string, mixed> */
    private function bwrRules(): array
    {
        $data = $this->validationData();
        $kind = $data['kind'] ?? null;
        $state = $data['registration_state'] ?? null;

        return [
            'kind' => ['required', Rule::enum(BwrEvidenceKind::class)],
            'reference' => ['required', 'uuid'],
            'observed_at' => ['required', self::INSTANT],
            ...($kind === BwrEvidenceKind::UploadCompleted->value ? [] : ['upload_id' => ['required', 'uuid']]),
            ...($kind === BwrEvidenceKind::RegistrationState->value
                ? ['registration_state' => ['required', Rule::in(['pending', 'active', 'suspended', 'revoked'])]] : []),
            ...($kind === BwrEvidenceKind::RegistrationState->value && $state !== 'pending'
                ? ['bwr_id' => ['sometimes', 'required', 'string', 'regex:/\A[0-9]{7}\z/']] : []),
        ];
    }
}
