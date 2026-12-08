<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TimezoneMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $timezone = $this->resolveTimezone($request);

        // Only remember the viewer's timezone. Do NOT change PHP's default timezone here:
        // Eloquent reads/serializes naive DB datetimes in the default timezone, so a
        // per-viewer default shifts stored dates (e.g. UTC midnight -> previous day).
        // Use the stored timezone explicitly where a viewer-local value is needed.
        if ($timezone !== null) {
            session()->put('modularous_timezone', $timezone);
        }

        return $next($request);
    }

    /**
     * Resolve a valid IANA timezone from header, cookie, input, or session.
     */
    protected function resolveTimezone(Request $request): ?string
    {
        // Fresh browser-sent values first; the session is only a fallback for requests
        // that carry no timezone (e.g. API calls). Otherwise a stale session value would
        // override the viewer's current timezone forever.
        $candidates = [
            $request->header('X-Timezone'),
            $request->input('_timezone'),
            // JS-set cookie is not Laravel-encrypted; read raw $_COOKIE.
            isset($_COOKIE['timezone']) ? urldecode((string) $_COOKIE['timezone']) : null,
            session('modularous_timezone'),
            session('timezone'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            if (in_array($candidate, timezone_identifiers_list(), true)) {
                return $candidate;
            }
        }

        return null;
    }
}
