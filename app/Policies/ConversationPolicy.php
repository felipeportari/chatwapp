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

    /**
     * The holder hands it over; admins and supervisors (of a department they see)
     * move any unfinished conversation; agents may move a waiting one from their queue.
     */
    public function transfer(User $user, Conversation $conversation): bool
    {
        return $this->manages($user, $conversation)
            && $conversation->status !== ConversationStatus::Closed
            && ($this->holds($user, $conversation)
                || ($conversation->status === ConversationStatus::Pending && $this->visibility->canView($user, $conversation)));
    }

    public function close(User $user, Conversation $conversation): bool
    {
        return $this->manages($user, $conversation)
            && $conversation->status !== ConversationStatus::Closed
            && $this->holds($user, $conversation);
    }

    /**
     * Reopening brings the same protocol back to whoever reopens it.
     */
    public function reopen(User $user, Conversation $conversation): bool
    {
        return $this->manages($user, $conversation)
            && $conversation->status === ConversationStatus::Closed
            && $this->holds($user, $conversation);
    }

    /**
     * Internal notes: anyone who can see the conversation.
     */
    public function addNote(User $user, Conversation $conversation): bool
    {
        return $this->view($user, $conversation) && $user->tenant->isActive();
    }

    private function manages(User $user, Conversation $conversation): bool
    {
        return $this->sameTenant($user, $conversation)
            && $user->tenant->isActive()
            && $this->visibility->canView($user, $conversation);
    }

    /**
     * The assigned user, or a manager of the conversation (admin, or supervisor who sees it).
     */
    private function holds(User $user, Conversation $conversation): bool
    {
        return $conversation->user_id === $user->id || $user->isAdmin() || $user->isSupervisor();
    }
}
