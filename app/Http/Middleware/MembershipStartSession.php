<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Bind as Laravel's StartSession at cutover, including inside Sanctum's stateful pipeline. */
final class MembershipStartSession extends StartSession
{
    private const PERSISTENT_COOKIE_DAYS = 400;

    private const XSRF_COOKIE = 'XSRF-TOKEN';

    /**
     * @param  Session  $session
     * @param  Closure(Request): Response  $next
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next): Response
    {
        $name = $session->getName();
        $incomingId = $request->cookies->get($name);
        $csrfBootstrap = $request->routeIs('sanctum.csrf-cookie');
        $boundBootstrap = $csrfBootstrap && is_string($incomingId) && $this->hasCommittedBinding($incomingId);
        if ($csrfBootstrap && is_string($incomingId) && ! $boundBootstrap) {
            $next = $this->resumeAnonymousCsrf($next, $incomingId);
        }
        /** @var Response $response */
        $response = parent::handleStatefulRequest($request, $session, $next);
        $sessionId = $session->getId();
        $newBinding = $sessionId !== $incomingId && $this->hasCommittedBinding($sessionId);
        $boundBootstrap = $boundBootstrap && $sessionId === $incomingId && $this->hasCommittedBinding($sessionId);
        $expireOnClose = ($this->manager->getSessionConfig()['expire_on_close'] ?? false) === true;
        foreach ($response->headers->getCookies() as $cookie) {
            $isSession = $cookie->getName() === $name && $cookie->getValue() === $sessionId;
            $isXsrf = $cookie->getName() === self::XSRF_COOKIE;
            if (! $isSession && ! $isXsrf) {
                continue;
            }
            if (! $newBinding && ! ($isXsrf && $boundBootstrap)
                && (is_string($incomingId) || $response->getStatusCode() >= 400)) {
                // A delayed response must not overwrite either cookie from a successful rotation.
                $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            } elseif ($newBinding || ($isXsrf && $boundBootstrap)) {
                // The database enforces the sliding authentication deadline. The browser
                // keeps both values without requiring ordinary responses to reissue them.
                $expires = $expireOnClose ? 0 : now()->addDays(self::PERSISTENT_COOKIE_DAYS);
                $response->headers->setCookie($cookie->withExpires($expires));
            }
        }

        return $response;
    }

    /**
     * Recover an anonymous session's existing CSRF value from the framework-decrypted
     * cookie. A stale bootstrap response publishes neither cookie.
     *
     * @param  Closure(Request): Response  $next
     * @return Closure(Request): Response
     */
    private function resumeAnonymousCsrf(Closure $next, string $incomingId): Closure
    {
        return static function (Request $request) use ($next, $incomingId): Response {
            $session = $request->session();
            $previous = $request->cookies->get(self::XSRF_COOKIE);
            if ($session->getId() === $incomingId && is_string($previous) && preg_match('/\A[a-zA-Z0-9]{40}\z/', $previous) === 1) {
                $session->put('_token', $previous);
            }

            return $next($request);
        };
    }

    private function hasCommittedBinding(string $sessionId): bool
    {
        return DB::table('sessions')->where('id', $sessionId)->whereNotNull('membership_generation')->exists();
    }
}
