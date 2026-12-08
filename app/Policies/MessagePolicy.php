<?php

namespace App\Policies;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;
use App\Services\Conversations\ConversationVisibility;

/**
 * A message (and its media) is visible to whoever can view its conversation,
 * or the contact history (see ConversationVisibility::canViewContactHistory).
 */
class MessagePolicy extends TenantAwarePolicy
{
    public function view(User $user, Message $message): bool
    {
        return $this->sameTenant($user, $message)
            && ($user->can('view', $message->conversation) || app(ConversationVisibility::class)->canViewContactHistory($user, $message->contact_id));
    }

    /**
     * Resending is only for our own messages WhatsApp never confirmed.
     */
    public function retry(User $user, Message $message): bool
    {
        return $this->sameTenant($user, $message)
            && $message->direction === MessageDirection::Out
            && $message->status === MessageStatus::Failed
            && $message->wa_message_id === null
            && ! $message->automated
            && $user->can('reply', $message->conversation);
    }
}
