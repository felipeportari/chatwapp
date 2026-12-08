<?php

namespace App\Services\Conversations;

use App\Enums\ConversationStatus;
use App\Events\ConversationUpdated;
use App\Jobs\MarkConversationRead;
use App\Models\Conversation;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * State changes of a conversation done by people.
 */
class ConversationWorkflow
{
    /**
     * Takes a waiting conversation. Atomic: when two agents click at once, one wins.
     */
    public function assume(Conversation $conversation, User $user): Conversation
    {
        Gate::forUser($user)->authorize('assume', $conversation);

        $taken = Conversation::query()
            ->whereKey($conversation->id)
            ->where('status', ConversationStatus::Pending)
            ->update(['status' => ConversationStatus::Open, 'user_id' => $user->id, 'updated_at' => now()]);

        if ($taken === 0) {
            throw new ConversationActionException('Outro atendente já assumiu esta conversa.');
        }

        $conversation->refresh();
        event(ConversationUpdated::from($conversation, 'assumed'));
        $this->markRead($conversation, $user);

        return $conversation;
    }

    /**
     * Clears the unread counter when the agent holding the conversation sees it,
     * and (if the company allows) sends read receipts to WhatsApp.
     */
    public function markRead(Conversation $conversation, User $user): void
    {
        if ($conversation->user_id !== $user->id || $conversation->status !== ConversationStatus::Open || $conversation->unread_count === 0) {
            return;
        }

        $count = $conversation->unread_count;
        Conversation::query()->whereKey($conversation->id)->update(['unread_count' => 0]);
        $conversation->unread_count = 0;

        if (Setting::current()->mark_as_read) {
            MarkConversationRead::dispatch($conversation->tenant_id, $conversation->id, $count);
        }

        event(ConversationUpdated::from($conversation, 'read'));
    }
}
