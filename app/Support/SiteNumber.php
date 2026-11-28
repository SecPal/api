<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class SiteNumber
{
    /** The caller keeps the tenant lock through the Site insert. */
    public static function next(int $tenantId): string
    {
        return DB::transaction(static function () use ($tenantId): string {
            $year = now()->year;
            $latest = DB::table('sites')
                ->where('tenant_id', $tenantId)
                ->where('site_number', 'like', "OBJ-{$year}-%")
                ->orderByDesc('site_number')
                ->lockForUpdate()
                ->value('site_number');

            $sequence = is_string($latest) ? ((int) substr($latest, -4)) + 1 : 1;

            return sprintf('OBJ-%d-%04d', $year, $sequence);
        });
    }
}
