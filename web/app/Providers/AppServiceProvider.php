<?php

namespace App\Providers;

use App\Auth\TenantUserProvider;
use App\Models\User;
use App\Services\Format;
use App\Services\Reasons;
use App\Tenancy\Tenancy;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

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
        Gate::define('manage', fn (User $user): bool => $user->isManager());
    }
}
