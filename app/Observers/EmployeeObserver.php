<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Observers;

use App\Models\Employee;
use App\Models\TenantKey;
use App\Traits\NormalizesPersonFields;

/** Keep exact-match projections synchronized with authenticated Employee data. */
class EmployeeObserver
{
    use NormalizesPersonFields;

    public function creating(Employee $employee): void
    {
        $this->updateBlindIndexes($employee);
    }

    public function updating(Employee $employee): void
    {
        if ($employee->isDirty(['first_name_enc', 'last_name_enc', 'date_of_birth_enc', 'phone_enc', 'email_enc'])) {
            $this->updateBlindIndexes($employee);
        }
    }

    /** Rebuild exact-match projections from authenticated tenant attributes. */
    private function updateBlindIndexes(Employee $employee): void
    {
        $tenantKey = TenantKey::forTenant($employee->tenant_id);

        $employee->first_name_idx = base64_encode($tenantKey->generateBlindIndex(mb_strtolower($employee->first_name)));
        $employee->last_name_idx = base64_encode($tenantKey->generateBlindIndex(mb_strtolower($employee->last_name)));

        // Compute date_of_birth_idx
        $dateOfBirth = $employee->date_of_birth;
        if ($dateOfBirth !== null) {
            $rawIdx = $tenantKey->generateBlindIndex($dateOfBirth);
            $employee->date_of_birth_idx = base64_encode($rawIdx);
        } else {
            $employee->date_of_birth_idx = null;
        }

        $phone = $employee->phone;
        if ($phone !== null) {
            $rawIdx = $tenantKey->generateBlindIndex($this->normalizePhone($phone));
            $employee->phone_idx = base64_encode($rawIdx);
        } else {
            $employee->phone_idx = null;
        }

        $email = $employee->email;
        $employee->email_idx = $email !== null ? Employee::emailBlindIndex($employee->tenant_id, $email) : null;
    }
}
