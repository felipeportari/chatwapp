<?php

namespace App\Services\Instances;

use App\Enums\InstanceStatus;
use App\Models\Instance;
use App\Models\Tenant;
use App\Services\Evolution\Data\QrCode;
use App\Services\Evolution\EvolutionClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lifecycle of WhatsApp connections: create on the gateway, pair, track status.
 * Always called inside a tenant context.
 */
class InstanceManager
{
    public const QR_TTL_SECONDS = 60;

    public function __construct(private readonly EvolutionClient $evolution) {}

    public function activeCount(): int
    {
        return Instance::query()->count();
    }

    public function canCreate(Tenant $tenant): bool
    {
        return $this->activeCount() < $tenant->max_instances;
    }

    /**
     * @throws InstanceLimitReachedException
     */
    public function create(Tenant $tenant, string $label, int $departmentId): Instance
    {
        return Cache::lock("tenant:{$tenant->id}:lock:instances", 30)->block(10, function () use ($tenant, $label, $departmentId) {
            if (! $this->canCreate($tenant)) {
                throw new InstanceLimitReachedException('Limite de conexões do plano atingido.');
            }

            $webhookToken = Str::random(64);

            $instance = new Instance(['label' => $label, 'department_id' => $departmentId]);
            $instance->forceFill([
                'evolution_name' => config('evolution.instance_prefix').Str::lower((string) Str::ulid()),
                'token' => Str::random(48),
                'webhook_token' => $webhookToken,
                'webhook_token_hash' => Instance::hashWebhookToken($webhookToken),
                'status' => InstanceStatus::Disconnected,
            ])->save();

            try {
                $this->evolution->createInstance($instance->evolution_name, $instance->token);
                $this->registerWebhook($instance);
            } catch (Throwable $e) {
                // Roll back both sides so nothing half-created is left behind.
                rescue(fn () => $this->evolution->deleteInstance($instance->evolution_name), report: false);
                $instance->forceDelete();

                throw $e;
            }

            return $instance;
        });
    }

    public function webhookUrl(Instance $instance): string
    {
        return config('evolution.webhook_url').'/webhooks/evolution/'.$instance->webhook_token;
    }

    /**
     * One webhook per instance, single URL, no base64, groups ignored.
     */
    public function registerWebhook(Instance $instance): void
    {
        $this->evolution->setWebhook($instance, $this->webhookUrl($instance));
        $this->evolution->setSettings($instance);
    }

    public function connect(Instance $instance): QrCode
    {
        $qr = $this->evolution->connect($instance);

        if (! $qr->isEmpty()) {
            $this->storeQrCode($instance, $qr->base64);
        }

        if (! $instance->isConnected()) {
            $instance->update(['status' => InstanceStatus::Connecting, 'last_error' => null]);
        }

        return $qr;
    }

    public function restart(Instance $instance): void
    {
        $this->evolution->restart($instance);
        $this->syncState($instance);
    }

    public function disconnect(Instance $instance): void
    {
        $this->evolution->logout($instance);
        $this->markDisconnected($instance);
    }

    public function delete(Instance $instance): void
    {
        $this->evolution->deleteInstance($instance->evolution_name);
        $instance->update(['status' => InstanceStatus::Disconnected]);
        $instance->delete();
        Cache::forget($instance->cacheKey('qr'));
    }

    public function storeQrCode(Instance $instance, ?string $base64): void
    {
        if ($base64) {
            Cache::put($instance->cacheKey('qr'), $base64, self::QR_TTL_SECONDS);
        }
    }

    public function currentQrCode(Instance $instance): ?string
    {
        return Cache::get($instance->cacheKey('qr'));
    }

    /**
     * Reconciles the local status with the gateway's connectionState.
     */
    public function syncState(Instance $instance): void
    {
        $state = $this->evolution->connectionState($instance);

        $this->applyState($instance, InstanceStatus::fromEvolution($state));
        $instance->forceFill(['status_checked_at' => now()])->save();
    }

    /**
     * Applies a CONNECTION_UPDATE (state, wuid, profileName).
     *
     * @param  array<string, mixed>  $data
     */
    public function applyConnectionUpdate(Instance $instance, array $data): void
    {
        $status = InstanceStatus::fromEvolution(is_string($data['state'] ?? null) ? $data['state'] : null);
        $wuid = is_string($data['wuid'] ?? null) ? $data['wuid'] : null;

        if ($status === InstanceStatus::Connected && $wuid !== null) {
            $instance->wuid = $wuid;
            $instance->phone_number = self::phoneFromJid($wuid);
            $instance->profile_name = is_string($data['profileName'] ?? null) ? $data['profileName'] : $instance->profile_name;
        }

        $this->applyState($instance, $status);
    }

    private function applyState(Instance $instance, InstanceStatus $status): void
    {
        if ($status === InstanceStatus::Disconnected) {
            $this->markDisconnected($instance);

            return;
        }

        if ($status === InstanceStatus::Connected) {
            $this->markConnected($instance);

            return;
        }

        $instance->update(['status' => $status]);
    }

    private function markConnected(Instance $instance): void
    {
        if ($instance->isConnected() && ! $instance->isDirty()) {
            return;
        }

        try {
            // Savepoint: a unique violation must not abort an outer transaction.
            DB::transaction(fn () => $instance->forceFill([
                'status' => InstanceStatus::Connected,
                'connected_at' => now(),
                'last_error' => null,
            ])->save());
            Cache::forget($instance->cacheKey('qr'));
        } catch (UniqueConstraintViolationException) {
            // The partial unique index guarantees one connected instance per number
            // platform-wide. Never reveal which company holds it.
            Log::warning('Phone number already connected elsewhere; disconnecting instance.', ['instance_id' => $instance->id]);

            $instance->refresh();
            rescue(fn () => $this->evolution->logout($instance), report: true);
            $instance->forceFill([
                'status' => InstanceStatus::Disconnected,
                'phone_number' => null,
                'wuid' => null,
                'last_error' => 'Este número de WhatsApp já está conectado em outra conexão da plataforma.',
            ])->save();
        }
    }

    private function markDisconnected(Instance $instance): void
    {
        $instance->forceFill(['status' => InstanceStatus::Disconnected, 'connected_at' => null])->save();
    }

    public static function phoneFromJid(string $jid): string
    {
        return preg_replace('/\D/', '', explode(':', explode('@', $jid)[0])[0]) ?? '';
    }
}
