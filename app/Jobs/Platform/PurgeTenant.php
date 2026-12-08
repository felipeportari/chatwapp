<?php

namespace App\Jobs\Platform;

use App\Models\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a company entirely: its WhatsApp instances on the gateway, its media
 * and every row (tenant_id foreign keys cascade on delete).
 */
class PurgeTenant implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $tenantId) {}

    public function handle(): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if (! $tenant) {
            return;
        }

        Storage::disk('local')->deleteDirectory($tenant->mediaDirectory());

        $tenant->delete();
    }
}
