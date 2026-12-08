<?php

namespace App\Jobs;

use App\Models\Instance;
use App\Services\Evolution\Exceptions\EvolutionNotFoundException;
use App\Services\Instances\InstanceManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Reconciles one instance's status with Evolution's connectionState.
 */
class SyncInstanceState extends TenantJob implements ShouldBeUnique
{
    public int $tries = 2;

    public int $uniqueFor = 240;

    public function __construct(int $tenantId, public readonly int $instanceId)
    {
        parent::__construct($tenantId);
    }

    public function uniqueId(): string
    {
        return "tenant:{$this->tenantId}:instance:{$this->instanceId}:sync";
    }

    public function handle(InstanceManager $instances): void
    {
        $instance = Instance::query()->find($this->instanceId);

        if (! $instance) {
            return;
        }

        try {
            $instances->syncState($instance);
        } catch (EvolutionNotFoundException) {
            $instance->update(['status' => 'disconnected', 'last_error' => 'Conexão não encontrada no gateway. Exclua e crie novamente.']);
        }
    }
}
