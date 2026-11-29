<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Policies;

use App\Models\OnboardingFormSubmission;
use App\Models\User;

final readonly class OnboardingFormSubmissionPolicy
{
    public function __construct(private EmployeePolicy $employees) {}

    public function approve(User $user, OnboardingFormSubmission $submission): bool
    {
        $employee = $submission->employee;

        return $employee !== null && $employee->tenant_id === $submission->tenant_id
            && $this->employees->allows($user, $employee, 'onboarding.approve');
    }

    /**
     * Determine if user can reject a submission.
     *
     * Users with onboarding.approve permission can reject submissions.
     */
    public function reject(User $user, OnboardingFormSubmission $submission): bool
    {
        return $this->approve($user, $submission);
    }
}
