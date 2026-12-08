<?php

namespace App\Providers;

use App\Auth\CrossTenantUserProvider;
use App\Services\Evolution\EvolutionClient;
use App\Services\Outbound\OutboundMessenger;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: discarded by the container between queue jobs (and Octane requests).
        $this->app->scoped(TenantContext::class);

        $this->app->bind(EvolutionClient::class, fn ($app) => new EvolutionClient($app->make(HttpFactory::class), $app['config']->get('evolution')));
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // Attachments in the chat go up to the WhatsApp media limit.
        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.OutboundMessenger::MAX_FILE_KB]]);

        RateLimiter::for('evolution-webhooks', fn (Request $request) => Limit::perMinute(1200)->by('wh:'.sha1((string) $request->route('token'))));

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
