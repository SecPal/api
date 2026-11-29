<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

it('never exposes or schedules whole-employee purging based on a single deadline', function (): void {
    expect(Artisan::all())->not->toHaveKey('employees:delete-expired')
        ->and(collect(app(Schedule::class)->events())->contains(
            static fn ($event) => $event->description === 'employee-retention-deletion',
        ))->toBeFalse();
});
