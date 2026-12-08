<?php

namespace App\Policies;

use App\Models\Message;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;

/**
 * A message (and its media) is visible to whoever can view its conversation.
 */
class MessagePolicy extends TenantAwarePolicy
{
    public function view(User $user, Message $message): bool
    {
        return $this->sameTenant($user, $message) && $user->can('view', $message->conversation);
    }
}
