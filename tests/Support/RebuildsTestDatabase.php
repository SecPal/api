<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;

/** Isolate tests that own transactions without truncating retained evidence. */
trait RebuildsTestDatabase
{
    use DatabaseTruncation;

    protected function truncateDatabaseTables(): void
    {
        $this->beforeTruncatingDatabase();
        RefreshDatabaseState::$migrated = false;
        $this->assertSame(0, Artisan::call('migrate:fresh', $this->migrateFreshUsing()), Artisan::output());
        $this->afterTruncatingDatabase();
    }
}
