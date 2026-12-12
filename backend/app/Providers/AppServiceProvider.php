<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Services\PermissionPolicy::class);
        $this->app->scoped(\App\Services\ExhibitionVisitors::class);
        // Physical-edit allowance is request/job scoped and cleared in a finally block.
        $this->app->scoped(\App\Services\MetricFloorPlans::class);
        // Pair authorization exists only during one request/job and is cleared in finally.
        $this->app->scoped(\App\Services\AccountingAcquisitionReturns::class);
        $this->app->bind(\App\Services\VisitorAdmissionSource::class, fn()=>config('visitor_tickets.gate_enabled')
            ? new \App\Services\FirstPartyVisitorAdmissionSource : new \App\Services\UnavailableVisitorAdmissionSource);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(fn($user,$token)=>rtrim(config('app.url'),'/').'/#/reset-password?token='.urlencode($token).'&email='.urlencode($user->email));
        //
    }
}
