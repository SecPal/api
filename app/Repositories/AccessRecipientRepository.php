<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\TenantMembershipState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class AccessRecipientRepository
{
    private const PAGE_SIZE = 25;

    /**
     * A null scope list represents explicit tenant-wide authority.
     *
     * @param  list<string>|null  $recipientIds
     * @param  list<string>|null  $suspendedIds
     * @return array{data: list<array{membership_id: string, display_name: ?string, status: string}>, next_cursor: ?string}
     */
    public function page(int $tenantId, ?array $recipientIds, ?array $suspendedIds, ?string $search, ?string $after, CarbonImmutable $at): array
    {
        $eligible = DB::table('tenant_memberships')->select(['id', 'user_id', 'state'])
            ->where('tenant_id', $tenantId)->whereNotNull('user_id')->where('basis_dirty', false)
            ->where(fn (Builder $query) => $query->whereNull('next_boundary_at')->orWhere('next_boundary_at', '>', $at->format('Y-m-d H:i:s.uP')))
            ->where(function (Builder $query) use ($suspendedIds): void {
                $query->whereIn('state', [TenantMembershipState::Active->value, TenantMembershipState::Planned->value]);
                if ($suspendedIds !== []) {
                    $query->orWhere(function (Builder $suspended) use ($suspendedIds): void {
                        $suspended->where('state', TenantMembershipState::Suspended->value);
                        if ($suspendedIds !== null) {
                            $suspended->whereIn('id', $suspendedIds);
                        }
                    });
                }
            });
        if ($recipientIds !== null) {
            $eligible->whereIn('id', $recipientIds);
        }

        $label = "CASE WHEN strpos(identity.name, '@') = 0 THEN nullif(left(btrim(identity.name), 255), '') END";
        $query = DB::query()->fromSub($eligible, 'recipient')
            ->join('users as identity', 'identity.id', '=', 'recipient.user_id')
            ->select(['recipient.id as membership_id', 'recipient.state as status'])
            ->selectRaw($label.' AS display_name');
        if ($search !== null) {
            if (Str::isUuid($search)) {
                $query->where('recipient.id', strtolower($search));
            } else {
                $query->whereRaw('strpos(lower('.$label.'), lower(?)) > 0', [$search]);
            }
        }
        if ($after !== null) {
            $query->where('recipient.id', '>', $after);
        }
        $rows = $query->orderBy('recipient.id')->limit(self::PAGE_SIZE + 1)->get();
        $data = [];
        foreach ($rows->take(self::PAGE_SIZE) as $row) {
            if (! is_string($row->membership_id) || ! is_string($row->status)
                || ($row->display_name !== null && ! is_string($row->display_name))) {
                throw new LogicException('Invalid access recipient projection.');
            }
            $data[] = ['membership_id' => $row->membership_id, 'display_name' => $row->display_name, 'status' => $row->status];
        }

        return ['data' => $data, 'next_cursor' => $rows->count() > self::PAGE_SIZE ? $data[self::PAGE_SIZE - 1]['membership_id'] : null];
    }
}
