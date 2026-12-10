<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string|null $name
 * @property string|null $push_name
 * @property string|null $phonebook_name
 * @property string|null $phone
 * @property string|null $jid
 * @property string|null $lid
 * @property string|null $avatar_url
 * @property string|null $notes
 * @property-read string $display_name
 * @property-read Collection<int, Tag> $tags
 */
class Contact extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    protected $fillable = ['name', 'push_name', 'phone', 'jid', 'lid', 'avatar_url', 'notes'];

    /**
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * @return BelongsToMany<Tag, $this, ContactTag>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->using(ContactTag::class)->withTimestamps()->orderBy('tags.name');
    }

    /**
     * Name shown in the app: typed by the team, else saved in the connected
     * phone's address book, else the contact's own WhatsApp profile name.
     *
     * @return Attribute<string, never>
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn () => $this->name
            ?: $this->phonebook_name
            ?: $this->push_name
            ?: ($this->phone ? self::formatPhone($this->phone) : 'Contato sem número'));
    }

    /**
     * The address used to send messages: the phone JID when known, else the LID.
     */
    public function sendAddress(): string
    {
        return $this->jid ?? (string) $this->lid;
    }

    public static function formatPhone(string $digits): string
    {
        if (str_starts_with($digits, '55') && in_array(strlen($digits), [12, 13], true)) {
            $ddd = substr($digits, 2, 2);
            $rest = substr($digits, 4);

            return sprintf('+55 (%s) %s-%s', $ddd, substr($rest, 0, -4), substr($rest, -4));
        }

        return '+'.$digits;
    }
}
