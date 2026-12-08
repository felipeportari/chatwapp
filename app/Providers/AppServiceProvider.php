<?php

namespace App\Providers;

use App\Auth\CrossTenantUserProvider;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: discarded by the container between queue jobs (and Octane requests).
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Auth::provider('cross_tenant_eloquent', function ($app, array $config) {
            return new CrossTenantUserProvider($app['hash'], $config['model']);
        });

        // Belt and braces: never let a tenant context survive from one job to the next.
        // (Sync jobs run inside the caller's own unit of work, whose context must survive.)
        $reset = function (JobProcessing|JobProcessed|JobFailed $event): void {
            if ($event->connectionName !== 'sync') {
                $this->app->make(TenantContext::class)->forget();
            }
        };
        Event::listen(JobProcessing::class, $reset);
        Event::listen(JobProcessed::class, $reset);
        Event::listen(JobFailed::class, $reset);
    }
}
