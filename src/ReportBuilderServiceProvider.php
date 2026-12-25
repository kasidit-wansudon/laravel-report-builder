<?php

namespace OakStack\LaravelReportBuilder;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ReportBuilderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/report-builder.php', 'report-builder');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'report-builder');

        if (config('report-builder.routes.enabled')) {
            Route::prefix(config('report-builder.routes.prefix'))
                ->middleware(config('report-builder.routes.middleware'))
                ->group(__DIR__.'/../routes/api.php');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/report-builder.php' => config_path('report-builder.php')], 'report-builder-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/report-builder')], 'report-builder-views');
        }
    }
}
