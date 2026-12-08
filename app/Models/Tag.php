<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property string $color
 */
class Tag extends Model
{
    use BelongsToTenant;

    /** Filament colors offered for tags, with their pt-BR names. */
    public const COLORS = [
        'gray' => 'Cinza',
        'primary' => 'Verde',
        'info' => 'Azul',
        'warning' => 'Amarelo',
        'danger' => 'Vermelho',
    ];

    protected $fillable = ['name', 'color'];

    protected $attributes = ['color' => 'gray'];

    /**
     * @return BelongsToMany<Contact, $this, ContactTag>
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class)->using(ContactTag::class)->withTimestamps();
    }
}
