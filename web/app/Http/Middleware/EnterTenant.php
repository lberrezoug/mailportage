<?php

namespace App\Http\Middleware;

use App\Tenancy\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnterTenant
{
    public function __construct(private readonly Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $request->user()?->tenant_id;
        abort_if($tenant === null, 404);
        $this->tenancy->enter($tenant);
        try {
            return $next($request);
        } finally {
            $this->tenancy->leave();
        }
    }
}
