<?php

namespace App\Providers;

use App\Auth\OpenEmrUserProvider;
use App\Models\OpenEmrUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // Register 'openemr' as a custom provider driver that extends Eloquent
        // but uses OpenEMR's password hashing. Must be called before resolving guards.
        Auth::provider('openemr', function ($app, array $config) {
            return new OpenEmrUserProvider($app['hash'], $config['model']);
        });
    }
}
