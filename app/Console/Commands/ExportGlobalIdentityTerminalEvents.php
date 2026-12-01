<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\GlobalIdentityKeyException;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use JsonException;

final class ExportGlobalIdentityTerminalEvents extends Command
{
    protected $signature = 'identity:terminal-events
        {--after=0 : Last persisted source sequence, exclusive}
        {--through= : Fixed source boundary, inclusive}
        {--limit=100 : Maximum events to export (1–1000)}';

    protected $description = 'Read a bounded committed Global Identity terminal event interval for an authorized recovery operator';

    public function handle(): int
    {
        $after = $this->number($this->option('after'));
        $rawThrough = $this->option('through');
        $through = $rawThrough === null ? null : $this->number($rawThrough);
        $limit = $this->number($this->option('limit'));
        if ($after === null || ($rawThrough !== null && $through === null)
            || $limit === null || $limit < 1 || $limit > 1000 || DB::transactionLevel() !== 0) {
            $this->error('Invalid terminal event export request.');

            return self::FAILURE;
        }

        try {
            $page = DB::transaction(fn (): array => $this->readPage($after, $through, $limit));
            $this->output->writeln(json_encode($page, JSON_THROW_ON_ERROR));
        } catch (QueryException|GlobalIdentityKeyException|JsonException) {
            $this->error('Terminal event source interval unavailable.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array{after: string, through: string, next_after: string, events: list<array{
     *     sequence: string, operation_id: string, state: string, delivery_key_id: string,
     *     delivery_key_version: string, recorded_at: int, incident_reference: ?string
     * }>}
     */
    private function readPage(int $after, ?int $through, int $limit): array
    {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $head = DB::table('global_identity_terminal_event_head')->where('id', 1)->value('last_sequence');
        if (! is_int($head) || $head < 0 || ($through !== null && $through > $head) || $after > ($through ?? $head)) {
            throw new GlobalIdentityKeyException('Invalid terminal event source boundary.');
        }
        $through ??= $head;

        $rows = DB::table('global_identity_terminal_events')
            ->where('sequence', '>', $after)
            ->where('sequence', '<=', $through)
            ->orderBy('sequence')
            ->limit($limit)
            ->get(['sequence', 'operation_id', 'state', 'delivery_key_id', 'delivery_key_version', 'recorded_at', 'incident_reference']);

        $events = [];
        $cursor = $after;
        foreach ($rows as $row) {
            if ($row->sequence !== ++$cursor) {
                throw new GlobalIdentityKeyException('Terminal event source interval is discontinuous.');
            }
            if (! is_string($row->operation_id) || ! is_string($row->state)
                || ! is_string($row->delivery_key_id) || ! is_int($row->delivery_key_version)
                || ! is_int($row->recorded_at)
                || ($row->incident_reference !== null && ! is_string($row->incident_reference))) {
                throw new GlobalIdentityKeyException('Invalid terminal event source record.');
            }
            $events[] = [
                'sequence' => (string) $cursor,
                'operation_id' => $row->operation_id,
                'state' => $row->state,
                'delivery_key_id' => $row->delivery_key_id,
                'delivery_key_version' => (string) $row->delivery_key_version,
                'recorded_at' => $row->recorded_at,
                'incident_reference' => $row->incident_reference,
            ];
        }
        if (count($events) !== min($limit, $through - $after)) {
            throw new GlobalIdentityKeyException('Terminal event source interval is incomplete.');
        }

        return ['after' => (string) $after, 'through' => (string) $through, 'next_after' => (string) $cursor, 'events' => $events];
    }

    private function number(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value) !== 1) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $number === false ? null : $number;
    }
}
