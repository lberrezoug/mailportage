<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Name chosen in the settings, on the pages and in the emails they send. */
final class Branding
{
    public function handle(Request $request, Closure $next): Response
    {
        self::apply();

        return $next($request);
    }

    public static function apply(): void
    {
        $names = DB::connection('app')->table('settings')->first(['product_name', 'operator_name']);
        if (($names->product_name ?? '') !== '') {
            config(['app.name' => $names->product_name]);
        }
        config(['mailportage.operator_name' => $names->operator_name ?? '']);
    }
}
