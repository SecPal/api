<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class AndroidAttestationStatus
{
    private const ORIGIN = 'https://android.googleapis.com/attestation/status';

    private const MAX_BODY_BYTES = 1_048_576;

    public function fetch(): ?AndroidAttestationRevocations
    {
        $started = hrtime(true) / 1e9;
        try {
            $response = Http::acceptJson()
                ->withHeaders(['Cache-Control' => 'no-cache'])
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(10)
                ->withOptions(['stream' => true, 'read_timeout' => 5])
                ->get(self::ORIGIN)
                ->toPsrResponse();
            $received = hrtime(true) / 1e9;
            $until = $this->validUntil($response, $started, $received);
            if ($until === null) {
                return null;
            }
            $body = Utils::copyToString($response->getBody(), self::MAX_BODY_BYTES + 1);
            if (strlen($body) > self::MAX_BODY_BYTES || ! $response->getBody()->eof()) {
                return null;
            }
            $document = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        } catch (ConnectionException|JsonException|RuntimeException) {
            return null;
        }

        if (! $document instanceof stdClass || array_keys(get_object_vars($document)) !== ['entries']
            || ! $document->entries instanceof stdClass) {
            return null;
        }
        $denied = [];
        foreach (get_object_vars($document->entries) as $serial => $entry) {
            $serial = (string) $serial;
            if (! preg_match('/\A[a-f1-9][a-f0-9]*\z/', $serial) || ! $entry instanceof stdClass
                || ! in_array($entry->status ?? null, ['REVOKED', 'SUSPENDED'], true)) {
                return null;
            }
            $denied[] = $serial;
        }
        $snapshot = new AndroidAttestationRevocations($denied, $until);

        return $snapshot->current() ? $snapshot : null;
    }

    private function validUntil(ResponseInterface $response, float $started, float $received): ?float
    {
        $dates = $response->getHeader('Date');
        $ages = $response->getHeader('Age');
        $maxAge = null;
        foreach (HeaderUtils::split($response->getHeaderLine('Cache-Control'), ',=') as $directive) {
            if (! is_array($directive) || ! is_string($directive[0] ?? null)) {
                return null;
            }
            $name = strtolower($directive[0]);
            if ($name === 'no-cache' || $name === 'no-store') {
                return null;
            }
            if ($name === 'max-age') {
                if ($maxAge !== null || count($directive) !== 2 || ! is_string($directive[1] ?? null)) {
                    return null;
                }
                $maxAge = $directive[1];
            }
        }
        $age = trim($ages[0] ?? '0');
        if ($response->getStatusCode() !== 200 || count($dates) !== 1 || count($ages) > 1
            || $maxAge === null || ! preg_match('/\A[0-9]{1,10}\z/', $maxAge)
            || ! preg_match('/\A[0-9]{1,10}\z/', $age)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!'.DATE_RFC7231, $dates[0], new DateTimeZone('UTC'));
        if ($date === false || $date->format(DATE_RFC7231) !== $dates[0]) {
            return null;
        }
        $apparentAge = microtime(true) - $date->getTimestamp();
        $responseAge = max($apparentAge, (int) $age + $received - $started);

        return $apparentAge >= -60 && $responseAge < (int) $maxAge
            ? $received + (int) $maxAge - $responseAge
            : null;
    }
}
