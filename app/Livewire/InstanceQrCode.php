<?php

namespace App\Livewire;

use App\Enums\InstanceStatus;
use App\Models\Instance;
use App\Services\Evolution\Exceptions\EvolutionException;
use App\Services\Instances\InstanceManager;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Self-refreshing QR code shown while pairing. The instance is loaded through
 * the tenant scope and re-authorized on every poll.
 */
class InstanceQrCode extends Component
{
    #[Locked]
    public int $instanceId;

    public ?string $qrCode = null;

    public string $status = 'disconnected';

    public ?string $error = null;

    public int $polls = 0;

    public function mount(InstanceManager $manager): void
    {
        $instance = $this->instance();

        try {
            $qr = $manager->connect($instance);
            $this->qrCode = $qr->base64 ?? $manager->currentQrCode($instance);
        } catch (EvolutionException $e) {
            Log::warning('QR code request failed', ['instance_id' => $instance->id, 'error' => $e->getMessage()]);
            $this->error = 'Não foi possível gerar o QR Code agora. Tente novamente.';
        }

        $this->status = $instance->fresh()->status->value;
    }

    public function refreshQr(InstanceManager $manager): void
    {
        $instance = $this->instance();
        $this->polls++;
        $this->status = $instance->status->value;
        $this->error = $instance->last_error;

        if ($instance->status === InstanceStatus::Connected) {
            $this->qrCode = null;

            return;
        }

        $this->qrCode = $manager->currentQrCode($instance) ?? $this->qrCode;

        // Webhook is the primary source; every ~15s ask the gateway directly as a fallback.
        if ($this->polls % 5 === 0) {
            try {
                $manager->syncState($instance);
                $this->status = $instance->fresh()->status->value;

                if ($this->status !== InstanceStatus::Connected->value) {
                    $this->qrCode = $manager->connect($instance)->base64 ?? $this->qrCode;
                }
            } catch (EvolutionException) {
                // Keep showing the last QR code.
            }
        }
    }

    private function instance(): Instance
    {
        $instance = Instance::query()->findOrFail($this->instanceId);
        Gate::authorize('update', $instance);

        return $instance;
    }

    public function render(): View
    {
        return view('livewire.instance-qr-code');
    }
}
