<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Tenancy\BelongsToTenant;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string $email
 * @property UserRole $role
 * @property-read Tenant $tenant
 */
class User extends Authenticatable implements FilamentUser, HasName
{
    use BelongsToTenant;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = [
        'role' => 'agent',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'app' && $this->tenant->isActive();
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    /**
     * @return BelongsToMany<Department, $this, DepartmentUser>
     */
    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class)->using(DepartmentUser::class)->withTimestamps();
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isSupervisor(): bool
    {
        return $this->role === UserRole::Supervisor;
    }

    public function isAgent(): bool
    {
        return $this->role === UserRole::Agent;
    }

    /**
     * @return list<int>
     */
    public function departmentIds(): array
    {
        return $this->departments()->pluck('departments.id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
