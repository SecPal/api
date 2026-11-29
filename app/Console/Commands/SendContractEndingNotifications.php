<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\TenantMembershipState;
use App\Mail\ContractEndingSoonMail;
use App\Models\Employment\EmploymentPeriod;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Daily command to send contract ending notifications.
 *
 * This command runs automatically every day at 08:00 and:
 * - Finds current employment periods with a boundary in exactly 7 days
 * - Sends notification emails to remind them
 */
class SendContractEndingNotifications extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'employees:send-contract-ending-notifications
                          {--dry-run : Show what would be sent without actually sending emails}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send reminders seven days before the recorded employment boundary';

    /**
     * Number of days before contract end to send notification.
     */
    private const NOTIFICATION_DAYS = 7;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $isDryRun = $this->option('dry-run');
        $today = Carbon::today();
        $notificationDate = $today->copy()->addDays(self::NOTIFICATION_DAYS);

        $this->info('Checking contract ending notifications for '.$notificationDate->format('Y-m-d'));

        if ($isDryRun) {
            $this->warn('DRY RUN MODE - No emails will be sent');
        }

        $periods = EmploymentPeriod::query()
            ->where('valid_from', '<=', now()->format('Y-m-d H:i:s.uP'))
            ->where('valid_until', '>=', $notificationDate->format('Y-m-d H:i:s.uP'))
            ->where('valid_until', '<', $notificationDate->copy()->addDay()->format('Y-m-d H:i:s.uP'))
            ->whereHas('employee.tenantMembership', static fn ($query) => $query->where('state', TenantMembershipState::Active))
            ->with('employee')
            ->get();

        if ($periods->isEmpty()) {
            $this->line('  No contracts ending in '.self::NOTIFICATION_DAYS.' days');

            return self::SUCCESS;
        }

        $count = 0;

        foreach ($periods as $period) {
            $employee = $period->employee;
            if ($employee === null || ! $employee->email || $period->valid_until === null) {
                continue;
            }

            try {
                $this->line("  Notifying: employee {$employee->id}");

                if (! $isDryRun) {
                    Mail::to($employee->email)->queue(new ContractEndingSoonMail($employee, $period->valid_until));
                }

                $count++;
            } catch (\Exception $e) {
                $this->error("  Failed to send notification to employee {$employee->id}");
                Log::error('Failed to send contract ending notification', [
                    'employee_id' => $employee->id,
                    'exception' => $e::class,
                ]);
            }
        }

        // Summary
        $this->newLine();
        $this->info('Summary:');
        $this->line("  Notifications sent: {$count}");

        if ($isDryRun) {
            $this->warn('DRY RUN MODE - No actual emails were sent');
        }

        Log::info('Contract ending notifications sent', [
            'count' => $count,
            'date' => $notificationDate->format('Y-m-d'),
            'dry_run' => $isDryRun,
        ]);

        return self::SUCCESS;
    }
}
