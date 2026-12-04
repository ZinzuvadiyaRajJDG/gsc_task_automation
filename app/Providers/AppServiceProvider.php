<?php

namespace App\Providers;

use App\Services\Gsc\GoogleGscTransport;
use App\Services\Gsc\GscTransport;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(GscTransport::class, GoogleGscTransport::class);
        $this->app->singleton(\App\Services\AppSettings::class);
    }

    public function boot(): void
    {
        Paginator::defaultView('vendor.pagination.app');
        Paginator::defaultSimpleView('vendor.pagination.app');
    }
}
