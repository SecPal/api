<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Tenant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

test('fresh schema contains no obsolete Android enrollment migration or configuration surface', function (): void {
    $obsoleteMigrations = [
        '2026_04_06_100007_create_android_enrollment_sessions_table',
        '2026_06_29_160000_preserve_android_enrollment_history_on_user_delete',
    ];
    $environmentExample = file_get_contents(base_path('.env.example'));

    expect(DB::table('migrations')->whereIn('migration', $obsoleteMigrations)->exists())->toBeFalse()
        ->and(collect($obsoleteMigrations)
            ->contains(static fn (string $migration): bool => is_file(database_path("migrations/{$migration}.php"))))
        ->toBeFalse()
        ->and(Schema::hasTable('android_enrollment_sessions'))->toBeFalse()
        ->and(DB::table('access_permissions')->whereIn('code', ['android_enrollment.read', 'android_enrollment.write'])->exists())->toBeFalse()
        ->and($environmentExample)->toBeString()
        ->not->toContain('BOOTSTRAP_MANAGED_ANDROID_ENROLLMENT_ENABLED');
});

test('the removal migration drops existing enrollment data', function (): void {
    Schema::create('android_enrollment_sessions', function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });
    $migration = require database_path('migrations/2026_07_23_000000_drop_android_enrollment_sessions_table.php');
    $migration->up();

    expect(Schema::hasTable('android_enrollment_sessions'))->toBeFalse();
});

test('historical enrollment audit entries remain readable without changing forensic data', function (): void {
    $tenant = Tenant::factory()->create();
    $subjectId = (string) Str::uuid();
    $activity = Activity::factory()->create([
        'tenant_id' => $tenant->id,
        'subject_type' => 'App\\Models\\AndroidEnrollmentSession',
        'subject_id' => $subjectId,
    ])->refresh();
    $eventHash = $activity->event_hash;

    $migration = require database_path('migrations/2026_07_23_000000_drop_android_enrollment_sessions_table.php');
    $migration->up();

    $reloadedActivity = Activity::query()->with('subject')->findOrFail($activity->id);

    expect($reloadedActivity->relationLoaded('subject'))->toBeTrue()
        ->and($reloadedActivity->subject)->toBeNull()
        ->and($reloadedActivity->subject_type)->toBe('App\\Models\\AndroidEnrollmentSession')
        ->and($reloadedActivity->subject_id)->toBe($subjectId)
        ->and($reloadedActivity->event_hash)->toBe($eventHash)
        ->and($reloadedActivity->verifyChain())->toBeTrue();
});
