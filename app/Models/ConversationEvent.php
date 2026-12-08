<?php

namespace App\Models;

use App\Enums\ConversationEventType;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Internal note or system event of a conversation. Never sent to the customer.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $conversation_id
 * @property int|null $user_id
 * @property ConversationEventType $type
 * @property string|null $body
 * @property array<string, mixed>|null $data
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 * @property-read User|null $user
 */
class ConversationEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = ['conversation_id', 'user_id', 'type', 'body', 'data'];

    protected function casts(): array
    {
        return [
            'type' => ConversationEventType::class,
            'data' => 'array',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * One line for the timeline, e.g. "Ana transferiu para Suporte (Carla)".
     */
    public function summary(): string
    {
        $who = $this->user->name ?? 'Sistema';

        return match ($this->type) {
            ConversationEventType::Transferred => trim($who.' transferiu para '.($this->data['to_department'] ?? 'outro setor')
                .(isset($this->data['to_user']) ? ' ('.$this->data['to_user'].')' : '')),
            ConversationEventType::Started => $who.' iniciou a conversa',
            ConversationEventType::Assumed => $who.' assumiu o atendimento',
            ConversationEventType::Closed => $who.' finalizou o atendimento',
            ConversationEventType::Reopened => $who.' reabriu o atendimento',
            ConversationEventType::Note => $who.' adicionou uma nota',
        };
    }
}
