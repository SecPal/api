<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Employee;
use App\Models\Employment\EmploymentPeriod;
use App\Models\Employment\EmploymentPeriodEnd;
use App\Models\Employment\EmploymentTermsVersion;
use DateTimeInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

final class EmploymentRepository
{
    public function lockEmployee(int $tenantId, string $employeeId, bool $requiredActive = true): void
    {
        $this->requireUuid($employeeId, Employee::class);
        $query = DB::table('employees')->where('tenant_id', $tenantId)->where('id', $employeeId);
        if ($requiredActive) {
            $query->whereNull('deleted_at');
        }

        try {
            // Account locks are already held. An existing Employee writer may
            // acquire the account lock next, so never wait in the opposite order.
            $employee = (clone $query)->lock('for no key update nowait')->first(['id']);
        } catch (QueryException $failure) {
            if ((string) $failure->getCode() === '55P03') {
                throw new DeadlockException('The employment owner transaction must be retried.', 40001);
            }

            throw $failure;
        }
        if ($employee === null) {
            throw (new ModelNotFoundException)->setModel(Employee::class);
        }

        // Membership link changes and employment writes share this row fence.
        $query->update(['updated_at' => DB::raw('updated_at')]);
    }

    public function employeeForPeriod(int $tenantId, string $periodId): string
    {
        $this->requireUuid($periodId, EmploymentPeriod::class);

        return EmploymentPeriod::query()->where('tenant_id', $tenantId)->whereKey($periodId)
            ->firstOrFail(['employee_id'])->employee_id;
    }

    public function lockPeriod(int $tenantId, string $periodId): EmploymentPeriod
    {
        $this->requireUuid($periodId, EmploymentPeriod::class);

        return EmploymentPeriod::query()->where('tenant_id', $tenantId)->whereKey($periodId)->lockForUpdate()->firstOrFail();
    }

    /** @param list<string>|null $establishments
     * @return EloquentBuilder<EmploymentPeriod>
     */
    public function forEmployee(int $tenantId, string $employeeId, ?array $establishments): EloquentBuilder
    {
        $periods = EmploymentPeriod::query()->where('tenant_id', $tenantId)->where('employee_id', $employeeId);
        if ($establishments !== null) {
            $periods->whereExists(static function (Builder $assignments) use ($establishments): void {
                $assignments->from('employee_establishment_assignments')
                    ->whereColumn('tenant_id', 'employment_periods.tenant_id')
                    ->whereColumn('employment_period_id', 'employment_periods.id')
                    ->whereNull('cancelled_at')
                    ->whereIn('establishment_id', $establishments);
            });
        }

        return $periods->orderBy('valid_from');
    }

    /** @param array<string, mixed> $attributes */
    public function createPeriod(array $attributes): EmploymentPeriod
    {
        return EmploymentPeriod::query()->create($attributes)->refresh();
    }

    public function end(EmploymentPeriod $period, DateTimeInterface $until, string $evidenceId, string $verificationId): EmploymentPeriod
    {
        $period->forceFill([
            'confirmed_end_at' => $until,
            'end_evidence_id' => $evidenceId,
            'end_verification' => $verificationId,
        ])->saveOrFail();

        return $period->refresh();
    }

    /** @param array<string, mixed> $conditions */
    public function appendTerms(
        string $id,
        EmploymentPeriod $period,
        DateTimeInterface $from,
        string $evidenceId,
        #[SensitiveParameter] array $conditions,
        ?string $replacesId,
    ): EmploymentTermsVersion {
        $version = new EmploymentTermsVersion;
        $version->id = $id;
        $version->fill([
            'tenant_id' => $period->tenant_id,
            'employee_id' => $period->employee_id,
            'employment_period_id' => $period->id,
            'evidence_id' => $evidenceId,
            'replaces_id' => $replacesId,
            'effective_from' => $from,
        ]);
        $version->setConditionsPlain($conditions);
        $version->save();

        return $version->refresh();
    }

    public function termsAt(
        int $tenantId,
        string $periodId,
        DateTimeInterface $effectiveAt,
    ): ?EmploymentTermsVersion {
        if (! Str::isUuid($periodId)) {
            return null;
        }

        $effective = $effectiveAt->format('Y-m-d H:i:s.uP');
        $query = EmploymentTermsVersion::query()
            ->where('tenant_id', $tenantId)
            ->where('employment_period_id', $periodId)
            ->where('effective_from', '<=', $effective)
            ->whereExists(static function (Builder $period) use ($effective): void {
                $period->from('employment_periods')
                    ->whereColumn('employment_periods.id', 'employment_terms_versions.employment_period_id')
                    ->where('employment_periods.valid_from', '<=', $effective)
                    ->where(static function (Builder $end) use ($effective): void {
                        $end->whereNull('employment_periods.valid_until')
                            ->orWhere('employment_periods.valid_until', '>', $effective);
                    });
            });

        return $query->orderByDesc('effective_from')->orderByDesc('recorded_at')->first();
    }

    public function version(int $tenantId, string $periodId, string $versionId): EmploymentTermsVersion
    {
        $this->requireUuid($periodId, EmploymentPeriod::class);
        $this->requireUuid($versionId, EmploymentTermsVersion::class);

        return EmploymentTermsVersion::query()->where('tenant_id', $tenantId)
            ->where('employment_period_id', $periodId)->whereKey($versionId)->firstOrFail();
    }

    /** @return Collection<int, EmploymentPeriodEnd> */
    public function endHistory(int $tenantId, string $periodId): Collection
    {
        $this->requireUuid($periodId, EmploymentPeriod::class);

        return EmploymentPeriodEnd::query()->where('tenant_id', $tenantId)
            ->where('employment_period_id', $periodId)->orderBy('id')->get();
    }

    /** @return array{current: ?EmploymentPeriod, future: ?EmploymentPeriod} */
    public function basis(int $tenantId, string $employeeId, DateTimeInterface $at): array
    {
        if (! Str::isUuid($employeeId)) {
            return ['current' => null, 'future' => null];
        }

        $periods = $this->basisQuery($tenantId, $employeeId, $at)->limit(2)->get();
        $first = $periods->first();
        if ($first !== null && $first->valid_from <= $at) {
            return ['current' => $first, 'future' => $periods->get(1)];
        }

        return ['current' => null, 'future' => $first];
    }

    /** @return iterable<EmploymentPeriod> */
    public function basisPeriods(int $tenantId, string $employeeId, DateTimeInterface $at): iterable
    {
        if (Str::isUuid($employeeId)) {
            yield from $this->basisQuery($tenantId, $employeeId, $at)->cursor();
        }
    }

    public function hasUnconfirmedExpiry(int $tenantId, string $employeeId, DateTimeInterface $at): bool
    {
        return EmploymentPeriod::query()->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
            ->whereNull('end_verification')->where('contractual_valid_until', '<=', $at->format('Y-m-d H:i:s.uP'))
            ->exists();
    }

    /** @return EloquentBuilder<EmploymentPeriod> */
    private function basisQuery(int $tenantId, string $employeeId, DateTimeInterface $at): EloquentBuilder
    {
        $instant = $at->format('Y-m-d H:i:s.uP');

        return EmploymentPeriod::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where(static function ($query) use ($instant): void {
                $query->whereNull('valid_until')->orWhere('valid_until', '>', $instant);
            })
            ->whereExists(static function (Builder $employee): void {
                $employee->from('employees')->whereColumn('employees.id', 'employment_periods.employee_id')
                    ->whereNull('employees.deleted_at');
            })
            ->whereExists(static function (Builder $version): void {
                $version->from('employment_terms_versions')
                    ->whereColumn('employment_terms_versions.id', 'employment_periods.initial_terms_id')
                    ->whereColumn('employment_terms_versions.employment_period_id', 'employment_periods.id')
                    ->whereColumn('employment_terms_versions.effective_from', 'employment_periods.valid_from');
            })
            ->orderBy('valid_from');
    }

    /** @param class-string<Model> $model */
    private function requireUuid(string $value, string $model): void
    {
        if (! Str::isUuid($value)) {
            throw (new ModelNotFoundException)->setModel($model);
        }
    }
}
