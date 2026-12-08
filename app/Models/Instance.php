<?php

namespace App\Models;

use App\Enums\InstanceStatus;
use App\Tenancy\BelongsToTenant;
use Database\Factories\InstanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A WhatsApp connection (one Evolution instance).
 *
 * Soft deleted so conversation history survives removing the connection.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $label
 * @property string $evolution_name
 * @property string $token
 * @property string $webhook_token
 * @property string $webhook_token_hash
 * @property int $department_id
 * @property InstanceStatus $status
 * @property string|null $phone_number
 * @property string|null $wuid
 * @property string|null $profile_name
 * @property string|null $last_error
 * @property Carbon|null $connected_at
 * @property-read Department $department
 */
class Instance extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<InstanceFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'label',
        'department_id',
        'status',
        'phone_number',
        'wuid',
        'profile_name',
        'last_error',
        'connected_at',
        'status_checked_at',
    ];

    // Gateway secrets never leave the server.
    protected $hidden = ['token', 'webhook_token', 'webhook_token_hash', 'evolution_name'];

    protected $attributes = [
        'status' => 'disconnected',
    ];

    protected function casts(): array
    {
        return [
            'status' => InstanceStatus::class,
            'token' => 'encrypted',
            'webhook_token' => 'encrypted',
            'connected_at' => 'datetime',
            'status_checked_at' => 'datetime',
        ];
    }

    public static function hashWebhookToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function isConnected(): bool
    {
        return $this->status === InstanceStatus::Connected;
    }

    public function cacheKey(string $suffix): string
    {
        return "tenant:{$this->tenant_id}:instance:{$this->id}:{$suffix}";
    }
}
