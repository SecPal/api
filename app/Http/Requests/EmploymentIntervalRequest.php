<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type InitialTerms array{evidence_id: string, contract_type: string, position?: ?string, weekly_hours?: int|float|null, monthly_hours?: int|float|null}
 * @phpstan-type IntervalInput array{establishment_id: string, valid_from: CarbonImmutable, valid_until: ?CarbonImmutable, initial_terms?: InitialTerms, replaces_assignment_id?: string}
 */
final class EmploymentIntervalRequest extends FormRequest
{
    private const INSTANT = ['date', 'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/'];

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isMethod('GET')
            ? array_filter($this->query->all(), is_string(...), ARRAY_FILTER_USE_KEY)
            : ['interval' => $this->getInputSource()->all()];
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        if ($this->isMethod('GET')) {
            return ['effective_at' => ['required', ...self::INSTANT]];
        }

        $employment = $this->routeIs('employment-periods.store');
        $extra = $employment ? 'initial_terms' : 'replaces_assignment_id';
        $rules = [
            'interval' => ['required', 'array:establishment_id,valid_from,valid_until,'.$extra],
            'interval.establishment_id' => ['required', 'uuid'],
            'interval.valid_from' => ['required', ...self::INSTANT],
            'interval.valid_until' => ['present', 'nullable', ...self::INSTANT],
        ];

        return $employment ? [
            ...$rules,
            'interval.initial_terms' => ['required', 'array:evidence_id,contract_type,position,weekly_hours,monthly_hours'],
            'interval.initial_terms.evidence_id' => ['required', 'uuid'],
            'interval.initial_terms.contract_type' => ['required', 'in:full_time,part_time,minijob,freelance'],
            'interval.initial_terms.position' => ['nullable', 'string', 'max:255'],
            'interval.initial_terms.weekly_hours' => ['nullable', 'numeric:strict', 'min:0'],
            'interval.initial_terms.monthly_hours' => ['nullable', 'numeric:strict', 'min:0'],
        ] : [...$rules, 'interval.replaces_assignment_id' => ['sometimes', 'required', 'uuid']];
    }

    /** @return IntervalInput */
    public function validatedInterval(): array
    {
        /** @var array{establishment_id: string, valid_from: string, valid_until: ?string, initial_terms?: InitialTerms, replaces_assignment_id?: string} $data */
        $data = $this->validated('interval');
        $from = CarbonImmutable::parse($data['valid_from']);
        $until = $data['valid_until'] === null ? null : CarbonImmutable::parse($data['valid_until']);
        if ($until !== null && $until <= $from) {
            throw ValidationException::withMessages(['valid_until' => 'The end must follow the start.']);
        }

        return [...$data, 'valid_from' => $from, 'valid_until' => $until];
    }

    public function effectiveAt(): CarbonImmutable
    {
        /** @var string $instant */
        $instant = $this->validated('effective_at');

        return CarbonImmutable::parse($instant);
    }
}
