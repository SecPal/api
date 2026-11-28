<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support;

use App\Models\Organization\Site;
use App\Models\Site as LegacySite;
use App\Models\SiteAssignment;
use Carbon\CarbonInterface;

/** Compare current and future coverage of inclusive calendar-date intervals. */
final class SiteCoverage
{
    public static function siteExpands(Site|LegacySite $current, Site|LegacySite $updated): bool
    {
        $today = now()->startOfDay();
        if (! $updated->is_active || self::expired($updated->valid_until, $today)) {
            return false;
        }

        return ! $current->is_active
            || self::expired($current->valid_until, $today)
            || self::startsEarlier($current->valid_from, $updated->valid_from, $today)
            || self::endsLater($current->valid_until, $updated->valid_until, $today);
    }

    public static function assignmentExpands(SiteAssignment $current, SiteAssignment $updated): bool
    {
        $today = now()->startOfDay();
        if (self::expired($updated->valid_until, $today)) {
            return false;
        }

        return self::startsEarlier($current->valid_from, $updated->valid_from, $today)
            || self::endsLater($current->valid_until, $updated->valid_until, $today)
            || $current->role !== $updated->role;
    }

    public static function expired(?CarbonInterface $until, CarbonInterface $today): bool
    {
        return $until !== null && $until->lessThan($today);
    }

    private static function startsEarlier(?CarbonInterface $current, ?CarbonInterface $updated, CarbonInterface $today): bool
    {
        $currentStart = $current?->greaterThan($today) ? $current : $today;
        $updatedStart = $updated?->greaterThan($today) ? $updated : $today;

        return $updatedStart->lessThan($currentStart);
    }

    private static function endsLater(?CarbonInterface $current, ?CarbonInterface $updated, CarbonInterface $today): bool
    {
        return $current !== null && ($updated === null || (! $updated->lessThan($today) && $updated->greaterThan($current)));
    }
}
