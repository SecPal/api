<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

final class UpdateSiteRequest extends StoreSiteRequest
{
    protected const string PERMISSION = 'sites.update';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->siteRules(create: false);
    }
}
