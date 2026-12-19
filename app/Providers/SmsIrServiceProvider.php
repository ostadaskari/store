<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Ipe\Sdk\SmsIrService;
class SmsIrServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->singleton(SmsIrService::class, function ($app) {
            return new SmsIrService(
                config('services.smsir.api_key'),
                rtrim(
                    config('services.smsir.base_url', 'https://api.sms.ir'),
                    '/'
                ) . '/v1/'
            );
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
