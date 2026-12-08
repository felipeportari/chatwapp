<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Raw Evolution webhook, stored before processing (kept 14 days).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $instance_id
 * @property string $event
 * @property array<string, mixed> $payload
 * @property Carbon|null $processed_at
 * @property int $attempts
 * @property string|null $error
 * @property-read Instance $instance
 */
class WebhookEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = ['instance_id', 'event', 'payload', 'processed_at', 'attempts', 'error'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * Evolution sends names like "MESSAGES_UPSERT" or "messages.upsert".
     */
    public static function normalizeName(string $event): string
    {
        return str_replace('_', '.', strtolower(trim($event)));
    }

    /**
     * @return BelongsTo<Instance, $this>
     */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(Instance::class)->withTrashed();
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $data = $this->payload['data'] ?? [];

        return is_array($data) ? $data : [];
    }
}
