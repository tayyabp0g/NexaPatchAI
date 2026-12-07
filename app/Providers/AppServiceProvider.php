<?php

namespace App\Providers;

use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        Paginator::useBootstrapFive();

        $appUrl = config('app.url');

        if ($this->app->environment('production') && is_string($appUrl) && str_starts_with($appUrl, 'https://')) {
            URL::useOrigin($appUrl);
            URL::forceScheme('https');
        }
    }
}
