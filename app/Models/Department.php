<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 */
class Department extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    protected $fillable = ['name'];

    /**
     * @return BelongsToMany<User, $this, DepartmentUser>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(DepartmentUser::class)->withTimestamps();
    }
}
