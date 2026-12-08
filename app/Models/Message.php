<?php

namespace App\Models;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Tenancy\BelongsToTenant;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something exchanged with the customer over WhatsApp. Internal notes and
 * system events live in conversation_events so they can never be sent.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $conversation_id
 * @property int $contact_id
 * @property int $instance_id
 * @property int|null $user_id
 * @property MessageDirection $direction
 * @property MessageType $type
 * @property string|null $body
 * @property array<string, mixed>|null $metadata
 * @property bool $automated
 * @property string|null $media_status
 * @property string|null $media_path
 * @property string|null $media_mime
 * @property string|null $media_name
 * @property int|null $media_size
 * @property string|null $wa_message_id
 * @property int|null $quoted_message_id
 * @property string|null $quoted_wa_message_id
 * @property MessageStatus $status
 * @property string|null $error
 * @property array<string, mixed>|null $raw_payload
 * @property Carbon|null $sent_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 * @property-read Contact $contact
 * @property-read Instance $instance
 * @property-read User|null $user
 * @property-read Message|null $quoted
 */
class Message extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<MessageFactory> */
    use HasFactory;

    public const MEDIA_PENDING = 'pending';

    public const MEDIA_READY = 'ready';

    public const MEDIA_FAILED = 'failed';

    protected $fillable = [
        'conversation_id', 'contact_id', 'instance_id', 'user_id', 'direction', 'type', 'body', 'metadata',
        'automated', 'media_status', 'media_path', 'media_mime', 'media_name', 'media_size', 'wa_message_id',
        'quoted_message_id', 'quoted_wa_message_id', 'status', 'error', 'raw_payload', 'sent_at', 'revoked_at',
    ];

    protected $attributes = [
        'status' => 'pending',
        'automated' => false,
    ];

    protected $hidden = ['raw_payload'];

    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'type' => MessageType::class,
            'status' => MessageStatus::class,
            'metadata' => 'array',
            'raw_payload' => 'array',
            'automated' => 'boolean',
            'sent_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function quoted(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'quoted_message_id');
    }

    /**
     * When it happened, for ordering the timeline.
     */
    public function timelineAt(): Carbon
    {
        return $this->sent_at ?? $this->created_at;
    }

    public function isInbound(): bool
    {
        return $this->direction === MessageDirection::In;
    }

    public function hasMedia(): bool
    {
        return $this->type->hasMedia();
    }

    public function preview(): string
    {
        if ($this->revoked_at) {
            return '🚫 Mensagem apagada';
        }

        $text = trim((string) $this->body);

        return match ($this->type) {
            MessageType::Text => $text,
            MessageType::Reaction => 'Reagiu '.$text,
            MessageType::Unsupported => 'Mensagem não suportada',
            default => trim($this->type->previewIcon().' '.($text !== '' ? $text : $this->type->getLabel())),
        };
    }

    /**
     * Raises the status without ever going backwards.
     */
    public function advanceStatus(MessageStatus $incoming): bool
    {
        $next = $this->status->advance($incoming);

        if ($next === $this->status) {
            return false;
        }

        $this->status = $next;

        if ($next !== MessageStatus::Failed) {
            $this->error = null;
        }

        return true;
    }
}
