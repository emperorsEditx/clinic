<?php

namespace App\Http\Middleware;

use App\Support\Desktop\Desktop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Launcher mode only: the app listens on 127.0.0.1, so any program (or web page, via DNS rebinding) on
 * the laptop could reach it. The launcher starts PHP with a random CLINIC_LAUNCH_TOKEN and opens
 * /_launch?token=<secret> in Edge; that visit sets an HttpOnly, SameSite=Strict cookie, and every other
 * request without that cookie gets 403. Registered as global middleware so it runs before routing,
 * sessions and the health check. Does nothing on the web/Docker deployment or under NativePHP.
 */
class RequireLaunchCookie
{
    public const LAUNCH_PATH = '_launch';

    public function handle(Request $request, Closure $next): Response
    {
        if (! Desktop::isLauncher()) {
            return $next($request);
        }

        $expected = self::cookieValue();

        if ($request->path() === self::LAUNCH_PATH) {
            $token = $request->query('token');
            if ($expected === null || ! is_string($token) || ! hash_equals($expected, self::hash($token))) {
                return $this->forbidden();
            }

            return redirect('/')->withCookie(self::cookie($expected));
        }

        $cookie = $request->cookies->get(Desktop::LAUNCH_COOKIE);
        if ($expected === null || ! is_string($cookie) || ! hash_equals($expected, $cookie)) {
            return $this->forbidden();
        }

        return $next($request);
    }

    /** The cookie stores a hash of the token, so the secret itself never sits in the browser profile. */
    public static function cookieValue(): ?string
    {
        $token = config('clinic.launcher.token');

        return is_string($token) && strlen($token) >= 32 ? self::hash($token) : null;
    }

    public static function cookie(string $value): Cookie
    {
        // Session cookie (no expiry): each launch has a new token and opens /_launch again.
        return Cookie::create(Desktop::LAUNCH_COOKIE, $value, 0, '/', null, false, true, false, Cookie::SAMESITE_STRICT);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', 'clinic-launch|'.$token);
    }

    private function forbidden(): Response
    {
        return response('Open Clinic Management System from its desktop shortcut.', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
