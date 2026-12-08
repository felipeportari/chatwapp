<?php

namespace App\Services\Conversations;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who sees which conversations inside a company:
 *
 * - admin: everything;
 * - supervisor: everything in their departments;
 * - agent: the waiting queue of their departments plus conversations assigned to them.
 *
 * Used both to filter lists and (through ConversationPolicy) to authorize one record.
 */
class ConversationVisibility
{
    /**
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function scope(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query;
        }

        $departments = $user->departmentIds();

        if ($user->isSupervisor()) {
            return $query->whereIn('department_id', $departments);
        }

        return $query->where(function (Builder $q) use ($user, $departments) {
            $q->where('user_id', $user->id)
                ->orWhere(fn (Builder $q) => $q
                    ->where('status', ConversationStatus::Pending)
                    ->whereIn('department_id', $departments));
        });
    }

    public function canView(User $user, Conversation $conversation): bool
    {
        if ((int) $conversation->tenant_id !== (int) $user->tenant_id) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $inDepartment = in_array($conversation->department_id, $user->departmentIds(), true);

        if ($user->isSupervisor()) {
            return $inDepartment;
        }

        return $conversation->user_id === $user->id
            || ($conversation->status === ConversationStatus::Pending && $inDepartment);
    }

    /**
     * Previous conversations of a contact are shown to whoever is handling the
     * contact now: admins, and anyone who can see an unfinished conversation of
     * the contact (their queue or their own). Supervisors also see closed
     * conversations of their departments through view().
     */
    public function canViewContactHistory(User $user, int $contactId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $this->scope(Conversation::query(), $user)
            ->where('contact_id', $contactId)
            ->where('status', '!=', ConversationStatus::Closed)
            ->exists();
    }

    /**
     * Conversation ids of a contact whose messages the user may read in the thread.
     *
     * @return list<int>
     */
    public function readableConversationIds(User $user, int $contactId): array
    {
        $query = Conversation::query()->where('contact_id', $contactId);

        if (! $this->canViewContactHistory($user, $contactId)) {
            $query = $this->scope($query, $user);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
