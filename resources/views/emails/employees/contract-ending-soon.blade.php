{{-- SPDX-FileCopyrightText: 2025-2026 SecPal Contributors --}}
{{-- SPDX-License-Identifier: AGPL-3.0-or-later --}}

<x-mail::message>
# {{ __('emails.contract_ending_soon.subject') }}

{{ __('Hello :first_name,', ['first_name' => $employee->first_name]) }}

{{ __('emails.contract_ending_soon.message') }}

**{{ __('emails.contract_ending_soon.date') }}** {{ $end->format('d.m.Y') }}

## {{ __('Would You Like to Continue?') }}

{{ __('If you are interested in extending your contract, please contact your supervisor or the HR department promptly.') }}

{{ __('If you have any questions, please contact us at :email.', ['email' => config('mail.from.address')]) }}

{{ __('Best regards,') }}
{{ __('Your HR Team') }}

---

{{ __('This email was generated automatically.') }}
</x-mail::message>
