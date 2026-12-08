<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\Pivot;

class DepartmentUser extends Pivot
{
    use BelongsToTenant;

    public $incrementing = true;

    protected $table = 'department_user';
}
