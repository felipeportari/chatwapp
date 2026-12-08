<?php

namespace App\Models;

use App\Enums\ConversationStatus;
use App\Tenancy\BelongsToTenant;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One customer service session ("atendimento").
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $contact_id
 * @property int $instance_id
 * @property int $department_id
 * @property int|null $user_id
 * @property ConversationStatus $status
 * @property string $protocol
 * @property int $unread_count
 * @property string|null $last_message_preview
 * @property Carbon|null $last_message_at
 * @property Carbon|null $first_response_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $greeting_sent_at
 * @property Carbon|null $away_sent_at
 * @property Carbon|null $closing_sent_at
 * @property Carbon $created_at
 * @property-read Contact $contact
 * @property-read Instance $instance
 * @property-read Department $department
 * @property-read User|null $user
 */
class Conversation extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ConversationFactory> */
    use HasFactory;

    protected $fillable = [
        'contact_id', 'instance_id', 'department_id', 'user_id', 'status', 'protocol',
        'unread_count', 'last_message_preview', 'last_message_at', 'first_response_at', 'closed_at',
    ];

    protected $attributes = [
        'status' => 'pending',
        'unread_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'last_message_at' => 'datetime',
            'first_response_at' => 'datetime',
            'closed_at' => 'datetime',
            'greeting_sent_at' => 'datetime',
            'away_sent_at' => 'datetime',
            'closing_sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<Instance, $this>
     */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(Instance::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * @return HasMany<ConversationEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ConversationEvent::class);
    }

    public function isClosed(): bool
    {
        return $this->status === ConversationStatus::Closed;
    }
}
