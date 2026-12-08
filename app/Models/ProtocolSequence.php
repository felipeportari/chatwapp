<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $year
 * @property int $last_value
 */
class ProtocolSequence extends Model
{
    use BelongsToTenant;

    protected $fillable = ['year', 'last_value'];
}
