<?php

namespace App\Console\Commands\Platform;

use App\Models\WebhookEvent;
use App\Tenancy\CrossTenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('webhook-events:prune')]
#[Description('Delete raw webhook events older than the retention period (14 days)')]
class PruneWebhookEvents extends Command
{
    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('evolution.webhook_retention_days', 14));

        $deleted = CrossTenant::run(fn () => WebhookEvent::query()->where('created_at', '<', $cutoff)->delete());

        $this->info("Deleted {$deleted} webhook event(s).");

        return self::SUCCESS;
    }
}
