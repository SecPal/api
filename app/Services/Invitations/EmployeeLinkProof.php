<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use App\Exceptions\CorruptedEncryptedAttributeException;
use App\Models\Employee;
use SensitiveParameter;

final readonly class EmployeeLinkProof
{
    public function __construct(
        #[SensitiveParameter] private string $firstName,
        #[SensitiveParameter] private string $lastName,
        #[SensitiveParameter] private string $dateOfBirth,
    ) {}

    /** An unavailable authoritative record is distinct from an incorrect proof. */
    public function matches(Employee $employee): ?bool
    {
        try {
            $firstName = trim($employee->first_name);
            $lastName = trim($employee->last_name);
            $dateOfBirth = $employee->date_of_birth;
        } catch (CorruptedEncryptedAttributeException) {
            return null;
        }
        if ($firstName === '' || $lastName === '' || ! mb_check_encoding([$firstName, $lastName], 'UTF-8')
            || $dateOfBirth === null || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $dateOfBirth, $date) !== 1
            || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1]) || $dateOfBirth >= now()->toDateString()) {
            return null;
        }

        // Preserve the accepted name threshold and variant handling from api#1119.
        $firstNameMatches = self::nameSimilarity($firstName, $this->firstName) >= 50;
        $lastNameMatches = self::nameSimilarity($lastName, $this->lastName) >= 50;

        return hash_equals($dateOfBirth, $this->dateOfBirth) && $firstNameMatches && $lastNameMatches;
    }

    public static function nameSimilarity(#[SensitiveParameter] string $original, #[SensitiveParameter] string $new): float
    {
        // Normalize: lowercase, trim
        $original = mb_strtolower(trim($original));
        $new = mb_strtolower(trim($new));

        // Same name = 100%
        if ($original === $new) {
            return 100.0;
        }

        // Special case: Umlaut normalization (Müller ↔ Mueller, Schön ↔ Schoen)
        $originalNormalized = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $original);
        $newNormalized = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $new);

        if ($originalNormalized === $newNormalized || $originalNormalized === $new || $original === $newNormalized) {
            // Umlaut variation detected - treat as minor correction
            return 90.0;
        }

        // Special case: New name contains original as prefix (Hans → Hans-Peter OR Max → Maximilian)
        // This indicates addition of name components, not a fundamental change
        $isNewPrefixedByOriginal = str_starts_with($new, $original.'-') ||
                                   str_starts_with($new, $original.' ') ||
                                   (str_starts_with($new, $original) && mb_strlen($original) >= 3);

        if ($isNewPrefixedByOriginal) {
            // Calculate based on ratio of added characters
            $addedChars = mb_strlen($new) - mb_strlen($original);
            $penalty = ($addedChars / mb_strlen($new)) * 40; // Max 40% penalty for additions

            return max(50.0, 100.0 - $penalty);
        }

        // Same check reversed: Original contains new as prefix
        $isOriginalPrefixedByNew = str_starts_with($original, $new.'-') ||
                                   str_starts_with($original, $new.' ') ||
                                   (str_starts_with($original, $new) && mb_strlen($new) >= 3);

        if ($isOriginalPrefixedByNew) {
            // Employee removed part of name
            $removedChars = mb_strlen($original) - mb_strlen($new);
            $penalty = ($removedChars / mb_strlen($original)) * 40;

            return max(50.0, 100.0 - $penalty);
        }

        // Use Levenshtein distance for other cases
        $maxLen = max(mb_strlen($original), mb_strlen($new));
        if ($maxLen === 0) {
            return 100.0;
        }

        $distance = self::distance($original, $new);
        $similarity = (1 - ($distance / $maxLen)) * 100;

        return max(0.0, min(100.0, $similarity));
    }

    /**
     * Multibyte-safe Levenshtein distance implementation for UTF-8 strings.
     *
     * PHP's built-in levenshtein() has two critical limitations:
     * 1. 255 character limit per string (returns -1 if exceeded)
     * 2. Not multibyte-safe (treats bytes not characters for UTF-8)
     *
     * This custom implementation:
     * - Supports unlimited string length
     * - Properly handles UTF-8 multibyte characters (German umlauts, etc.)
     * - Uses dynamic programming algorithm (O(m*n) time, O(n) space)
     *
     * @param  string  $str1  First string (UTF-8)
     * @param  string  $str2  Second string (UTF-8)
     * @return int Minimum number of single-character edits (insertions, deletions, substitutions)
     */
    private static function distance(#[SensitiveParameter] string $str1, #[SensitiveParameter] string $str2): int
    {
        // Split into UTF-8 character arrays
        $chars1 = preg_split('//u', $str1, -1, PREG_SPLIT_NO_EMPTY);
        $chars2 = preg_split('//u', $str2, -1, PREG_SPLIT_NO_EMPTY);

        // Ensure we got arrays back (preg_split can return false on error)
        if (! is_array($chars1) || ! is_array($chars2)) {
            return max(mb_strlen($str1), mb_strlen($str2)); // fallback to max length
        }

        $len1 = count($chars1);
        $len2 = count($chars2);

        // Base cases
        if ($len1 === 0) {
            return $len2;
        }
        if ($len2 === 0) {
            return $len1;
        }

        // Initialize first row (0, 1, 2, ..., len2)
        $previousRow = range(0, $len2);

        // Calculate Levenshtein distance using dynamic programming
        for ($i = 1; $i <= $len1; $i++) {
            $currentRow = [$i]; // First column is always $i

            for ($j = 1; $j <= $len2; $j++) {
                $cost = $chars1[$i - 1] === $chars2[$j - 1] ? 0 : 1;

                $currentRow[$j] = min(
                    $currentRow[$j - 1] + 1,      // insertion
                    $previousRow[$j] + 1,         // deletion
                    $previousRow[$j - 1] + $cost  // substitution
                );
            }

            $previousRow = $currentRow;
        }

        return $previousRow[$len2];
    }
}
