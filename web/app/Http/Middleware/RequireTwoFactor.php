<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** No page is reachable without a second factor given in this very session. */
final class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->totp_confirmed_at !== null && $request->session()->get('two_factor') === $request->user()->id) {
            return $next($request);
        }
        abort_if($request->expectsJson(), 403);

        return redirect('/two-factor');
    }
}
