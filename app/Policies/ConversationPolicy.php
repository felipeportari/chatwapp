<?php

namespace App\Policies;

use App\Enums\ConversationStatus;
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

    /**
     * Only the agent who holds the conversation writes to the customer,
     * and never while the company is suspended.
     */
    public function reply(User $user, Conversation $conversation): bool
    {
        return $this->sameTenant($user, $conversation)
            && $user->tenant->isActive()
            && $conversation->status === ConversationStatus::Open
            && $conversation->user_id === $user->id;
    }

    /**
     * Taking a waiting conversation from a queue the user can see.
     */
    public function assume(User $user, Conversation $conversation): bool
    {
        return $this->sameTenant($user, $conversation)
            && $user->tenant->isActive()
            && $conversation->status === ConversationStatus::Pending
            && $this->visibility->canView($user, $conversation);
    }
}
