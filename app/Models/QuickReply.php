<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Canned answer. The body may use {{nome}}, {{protocolo}} and {{atendente}}.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $shortcut
 * @property string $body
 */
class QuickReply extends Model
{
    use BelongsToTenant;

    protected $fillable = ['shortcut', 'body'];

    /**
     * Shortcuts are stored lowercase, without the leading slash.
     */
    public static function normalizeShortcut(?string $shortcut): string
    {
        return mb_strtolower(ltrim(trim((string) $shortcut), '/'));
    }
}
