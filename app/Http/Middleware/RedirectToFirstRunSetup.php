<?php

namespace App\Http\Middleware;

use App\Support\Desktop\FirstRunSetup;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Desktop only: until the first administrator exists, every page leads to the setup screen.
 * The web/Docker deployment is never affected (its admin comes from DatabaseSeeder).
 */
class RedirectToFirstRunSetup
{
    public function handle(Request $request, Closure $next): Response
    {
        if (FirstRunSetup::required() && ! $request->routeIs('setup', 'setup.store')) {
            return redirect()->route('setup');
        }

        return $next($request);
    }
}
