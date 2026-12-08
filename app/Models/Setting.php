<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Company settings, one row per tenant (created on first read).
 *
 * @property int $id
 * @property int $tenant_id
 * @property bool $mark_as_read
 * @property bool $signature_enabled
 * @property array<string, mixed>|null $business_hours
 * @property bool $greeting_enabled
 * @property string|null $greeting_message
 * @property bool $away_enabled
 * @property string|null $away_message
 * @property bool $closing_enabled
 * @property string|null $closing_message
 */
class Setting extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'mark_as_read', 'signature_enabled', 'business_hours',
        'greeting_enabled', 'greeting_message', 'away_enabled', 'away_message', 'closing_enabled', 'closing_message',
    ];

    protected $attributes = [
        'mark_as_read' => true,
        'signature_enabled' => false,
        'greeting_enabled' => false,
        'away_enabled' => false,
        'closing_enabled' => false,
    ];

    protected function casts(): array
    {
        return [
            'mark_as_read' => 'boolean',
            'signature_enabled' => 'boolean',
            'business_hours' => 'array',
            'greeting_enabled' => 'boolean',
            'away_enabled' => 'boolean',
            'closing_enabled' => 'boolean',
        ];
    }

    /**
     * The settings of the current tenant (the scope limits the lookup).
     */
    public static function current(): self
    {
        return self::query()->first() ?? self::query()->createOrFirst([]);
    }
}
