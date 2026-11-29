<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Install the independent User and credential ownership at functional cutover. */
final class FunctionalUserSchema
{
    public function active(): bool
    {
        return ! Schema::hasColumn('users', 'tenant_id') && ! Schema::hasColumn('employees', 'user_id');
    }

    public function apply(): void
    {
        DB::transaction(static function (): void {
            Schema::table('users', static function (Blueprint $table): void {
                $table->dropConstrainedForeignId('tenant_id');
            });
            Schema::table('employees', static function (Blueprint $table): void {
                $table->dropConstrainedForeignId('user_id');
            });
            Schema::table('two_factor_authentications', static function (Blueprint $table): void {
                $table->foreign('authenticatable_id', 'two_factor_authentications_user_foreign')
                    ->references('id')->on('users')->cascadeOnDelete();
            });
        });
    }
}
