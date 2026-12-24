<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Pages of the service itself. For anyone else they do not exist. */
final class EnterOperator
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isOperator() === true, 404);

        return $next($request);
    }
}
