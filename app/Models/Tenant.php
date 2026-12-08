<?php

namespace App\Models;

use App\Enums\TenantStatus;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer company. Platform-level table: not tenant scoped itself.
 *
 * @property int $id
 * @property string $name
 * @property TenantStatus $status
 * @property int $max_users
 * @property int $max_instances
 * @property string $timezone
 */
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['name', 'status', 'max_users', 'max_instances', 'timezone'];

    protected $attributes = [
        'status' => 'active',
        'timezone' => 'America/Sao_Paulo',
        'max_users' => 5,
        'max_instances' => 1,
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'max_users' => 'integer',
            'max_instances' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    /**
     * Only usable inside the tenant's own context or the platform bypass.
     *
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<Instance, $this>
     */
    public function instances(): HasMany
    {
        return $this->hasMany(Instance::class);
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function mediaDirectory(): string
    {
        return 'tenants/'.$this->id;
    }
}
