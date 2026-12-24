<?php

namespace App\Providers;

use App\Auth\TenantUserProvider;
use App\Models\User;
use App\Services\Format;
use App\Services\Reasons;
use App\Tenancy\Tenancy;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Tenancy::class);
        // Short names used by the pages.
        AliasLoader::getInstance(['Format' => Format::class, 'Reasons' => Reasons::class]);
    }

    public function boot(): void
    {
        Auth::provider('tenant', fn ($app) => new TenantUserProvider($app['hash']));
        TrustProxies::at(config('mailportage.trusted_proxies'));
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        if (! $this->app->runningInConsole() && str_starts_with((string) config('app.url'), 'https://') && config('mailportage.trusted_proxies') === []) {
            // Every visitor would have the address of the proxy, and share one limit of sign-in attempts.
            throw new RuntimeException('MP_TRUSTED_PROXIES is empty: give the address of the HTTPS reverse proxy, or "gateway" when it runs on this machine.');
        }
        Gate::define('manage', fn (User $user): bool => $user->isManager());
    }
}
