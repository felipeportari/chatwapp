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
}
