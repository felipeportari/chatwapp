<?php

namespace App\Jobs\Platform;

use App\Models\Instance;
use App\Models\Tenant;
use App\Services\Evolution\EvolutionClient;
use App\Tenancy\TenantContext;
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

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $tenantId) {}

    public function handle(EvolutionClient $evolution, TenantContext $context): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if (! $tenant) {
            return;
        }

        // Act as the tenant itself (never cross-tenant) to list what to remove.
        $context->run($tenant->id, function () use ($evolution) {
            Instance::withTrashed()->orderBy('id')->each(
                fn (Instance $instance) => $evolution->deleteInstance($instance->evolution_name)
            );
        });

        Storage::disk('local')->deleteDirectory($tenant->mediaDirectory());

        $tenant->delete();
    }
}
