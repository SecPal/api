<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class CustomerDuplicateGuard
{
    public const NORMALIZED_HOUSE_NUMBER = "(regexp_replace(lower(COALESCE(billing_address->>'house_number', '')), '[[:space:]]+', '', 'g'))";

    public static function addNormalizedColumns(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE customers
            ADD COLUMN vat_id_normalized text GENERATED ALWAYS AS (
                NULLIF(regexp_replace(lower(btrim(COALESCE(vat_id, ''))), '[^[:alnum:]]+', '', 'g'), '')
            ) STORED,
            ADD COLUMN name_billing_address_normalized text GENERATED ALWAYS AS (
                regexp_replace(lower(btrim(name)), '[[:space:]]+', ' ', 'g') || '|' ||
                regexp_replace(lower(btrim(billing_address->>'street')), '[[:space:]]+', ' ', 'g') || '|' ||
                regexp_replace(lower(btrim(billing_address->>'city')), '[[:space:]]+', ' ', 'g') || '|' ||
                regexp_replace(lower(btrim(billing_address->>'postal_code')), '[[:space:]]+', ' ', 'g') || '|' ||
                regexp_replace(lower(btrim(billing_address->>'country')), '[[:space:]]+', ' ', 'g')
            ) STORED
            SQL);
    }
}
