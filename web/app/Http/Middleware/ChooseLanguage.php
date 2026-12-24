<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ChooseLanguage
{
    public function handle(Request $request, Closure $next): Response
    {
        $known = array_keys((array) config('mailportage.languages'));
        $chosen = $request->session()->get('language');
        app()->setLocale(in_array($chosen, $known, true) ? $chosen : ($request->getPreferredLanguage($known) ?? 'en'));

        return $next($request);
    }
}
