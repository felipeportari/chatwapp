<?php

namespace App\Console\Commands\Platform;

use App\Jobs\SyncInstanceState;
use App\Models\Instance;
use App\Tenancy\CrossTenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Platform-wide: lists every live instance (CrossTenant) and queues one
 * tenant-scoped SyncInstanceState job per instance.
 */
#[Signature('instances:reconcile')]
#[Description('Reconcile WhatsApp connection status with Evolution connectionState')]
class ReconcileInstances extends Command
{
    public function handle(): int
    {
        $count = 0;

        CrossTenant::run(function () use (&$count) {
            Instance::query()->select(['id', 'tenant_id'])->orderBy('id')->each(function (Instance $instance) use (&$count) {
                SyncInstanceState::dispatch($instance->tenant_id, $instance->id);
                $count++;
            });
        });

        $this->info("Queued {$count} instance(s) for reconciliation.");

        return self::SUCCESS;
    }
}
