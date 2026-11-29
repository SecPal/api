<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PersonnelEvidence\PrivacyInterval;
use App\Services\PersonnelEvidence\PrivacyRecovery;
use Illuminate\Console\Command;
use Throwable;

final class RecoverPersonnelEvidence extends Command
{
    protected $signature = 'personnel-evidence:recover {--quarantine} {--recovery-set=} {--snapshot-sequence=} {--latest-sequence=} {--failure-class=} {--interval=}';

    protected $description = 'Apply verified personnel privacy evidence before releasing an isolated RecoverySet';

    public function handle(PrivacyRecovery $recovery): int
    {
        try {
            $recovery->quarantine();
            if ($this->option('quarantine') === true) {
                return self::SUCCESS;
            }
            $set = $this->option('recovery-set');
            $snapshot = $this->sequence($this->option('snapshot-sequence'));
            $latest = $this->sequence($this->option('latest-sequence'));
            $failureClass = $this->option('failure-class');
            $file = $this->option('interval');
            if (is_string($set) && $snapshot !== null && $latest !== null && is_string($failureClass) && $failureClass !== ''
                && is_string($file) && is_file($file) && is_readable($file)) {
                $contents = file_get_contents($file);
                if (is_string($contents) && $recovery->reconcile($set, $snapshot, $latest, PrivacyInterval::parse($contents), $failureClass)) {
                    return self::SUCCESS;
                }
            }
        } catch (Throwable) {
            // The recovery consumer needs a bounded diagnostic without paths or decision payloads.
        }
        $this->error('Personnel privacy reconciliation did not authorize restored data access.');

        return self::FAILURE;
    }

    private function sequence(mixed $option): ?int
    {
        if (! is_string($option) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $option) !== 1) {
            return null;
        }
        $sequence = filter_var($option, FILTER_VALIDATE_INT);

        return is_int($sequence) ? $sequence : null;
    }
}
