<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;
use App\Policies\Concerns\TenantAwarePolicy;
use App\Services\Conversations\ConversationVisibility;

class ConversationPolicy extends TenantAwarePolicy
{
    public function __construct(private readonly ConversationVisibility $visibility) {}

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Conversation $conversation): bool
    {
        return $this->sameTenant($user, $conversation) && $this->visibility->canView($user, $conversation);
    }
}
