<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

return [
    'account_deactivated' => [
        'subject' => 'Account Deactivated',
    ],
    'compliance_alert' => [
        'subject' => 'Compliance documents require attention: :severity',
        'severities' => [
            'warning' => 'expiring soon',
            'critical' => 'critical',
            'expired' => 'expired',
        ],
    ],
    'contract_ending_soon' => [
        'subject' => 'Employment contract reminder',
        'message' => 'We are writing to remind you of the end date currently recorded for your employment period.',
        'date' => 'Recorded end date',
    ],
    'qualification_expiring' => [
        'qualification_fallback' => 'Qualification',
        'subject' => 'Qualification Expiring Soon: :qualification_name',
    ],
    'welcome_active' => [
        'subject' => 'Welcome to the Team!',
    ],
];
