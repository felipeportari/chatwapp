<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\Pivot;

class ContactTag extends Pivot
{
    use BelongsToTenant;

    public $incrementing = true;

    protected $table = 'contact_tag';
}
