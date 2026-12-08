<?php

namespace App\Services\Conversations;

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Events\ConversationUpdated;
use App\Jobs\MarkConversationRead;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Department;
use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * State changes of a conversation done by people. Each one is authorized by
 * the ConversationPolicy, runs under a row lock and is recorded in
 * conversation_events (never in messages, so nothing internal is sent).
 */
class ConversationWorkflow
{
    public function __construct(
        private readonly ConversationRouter $router,
        private readonly AutoMessages $autoMessages,
    ) {}

    /**
     * Takes a waiting conversation. Atomic: when two agents click at once, one wins.
     */
    public function assume(Conversation $conversation, User $user): Conversation
    {
        Gate::forUser($user)->authorize('assume', $conversation);

        $conversation = $this->transition($conversation, function (Conversation $locked) use ($user) {
            if ($locked->status !== ConversationStatus::Pending) {
                throw new ConversationActionException('Outro atendente já assumiu esta conversa.');
            }

            $locked->forceFill(['status' => ConversationStatus::Open, 'user_id' => $user->id])->save();
            $this->record($locked, $user, ConversationEventType::Assumed);
        });

        event(ConversationUpdated::from($conversation, 'assumed'));
        $this->markRead($conversation, $user);

        return $conversation;
    }

    /**
     * To a department queue (no agent) or straight to an agent of that department.
     */
    public function transfer(Conversation $conversation, User $user, int $departmentId, ?int $targetUserId = null, ?string $note = null): Conversation
    {
        Gate::forUser($user)->authorize('transfer', $conversation);

        // Both lookups go through the tenant scope: another company's ids do not exist here.
        $department = Department::query()->findOrFail($departmentId);
        $target = $targetUserId ? User::query()->findOrFail($targetUserId) : null;

        if ($target && ! $target->isAdmin() && ! in_array($department->id, $target->departmentIds(), true)) {
            throw new ConversationActionException('Este atendente não faz parte do setor escolhido.');
        }

        $note = trim((string) $note) ?: null;

        $conversation = $this->transition($conversation, function (Conversation $locked) use ($user, $department, $target, $note) {
            if ($locked->status === ConversationStatus::Closed) {
                throw new ConversationActionException('Este atendimento já foi finalizado.');
            }

            $sameQueue = ! $target && $locked->status === ConversationStatus::Pending && $locked->department_id === $department->id;
            $sameAgent = $target && $locked->user_id === $target->id && $locked->department_id === $department->id;

            if ($sameQueue || $sameAgent) {
                throw new ConversationActionException('A conversa já está nesse destino.');
            }

            $from = ['from_department' => $locked->department->name, 'from_user' => $locked->user?->name];

            $locked->forceFill([
                'department_id' => $department->id,
                'user_id' => $target?->id,
                'status' => $target ? ConversationStatus::Open : ConversationStatus::Pending,
            ])->save();

            $this->record($locked, $user, ConversationEventType::Transferred, $note, [
                ...$from,
                'to_department_id' => $department->id,
                'to_department' => $department->name,
                'to_user_id' => $target?->id,
                'to_user' => $target?->name,
            ]);
        });

        event(ConversationUpdated::from($conversation, 'transferred'));

        return $conversation;
    }

    public function close(Conversation $conversation, User $user): Conversation
    {
        Gate::forUser($user)->authorize('close', $conversation);

        $conversation = $this->transition($conversation, function (Conversation $locked) use ($user) {
            if ($locked->status === ConversationStatus::Closed) {
                throw new ConversationActionException('Este atendimento já foi finalizado.');
            }

            $locked->forceFill(['status' => ConversationStatus::Closed, 'closed_at' => now(), 'unread_count' => 0])->save();
            $this->record($locked, $user, ConversationEventType::Closed);
        });

        event(ConversationUpdated::from($conversation, 'closed'));
        $this->autoMessages->afterClose($conversation, $user);

        return $conversation;
    }

    /**
     * Brings a finished conversation back (same protocol) to whoever reopens it.
     * Only possible while the contact has no other unfinished conversation on that connection.
     */
    public function reopen(Conversation $conversation, User $user): Conversation
    {
        Gate::forUser($user)->authorize('reopen', $conversation);

        if ($conversation->instance->trashed()) {
            throw new ConversationActionException('A conexão deste atendimento foi excluída.');
        }

        $this->ensureNoOtherActive($conversation);

        try {
            $conversation = $this->transition($conversation, function (Conversation $locked) use ($user) {
                if ($locked->status !== ConversationStatus::Closed) {
                    throw new ConversationActionException('Este atendimento já está em andamento.');
                }

                $locked->forceFill(['status' => ConversationStatus::Open, 'user_id' => $user->id, 'closed_at' => null])->save();
                $this->record($locked, $user, ConversationEventType::Reopened);
            });
        } catch (UniqueConstraintViolationException) {
            $this->ensureNoOtherActive($conversation);

            throw new ConversationActionException('Este contato já tem outro atendimento em andamento.');
        }

        event(ConversationUpdated::from($conversation, 'reopened'));

        return $conversation;
    }

    public function addNote(Conversation $conversation, User $user, string $body): ConversationEvent
    {
        Gate::forUser($user)->authorize('addNote', $conversation);

        $body = trim($body);

        if ($body === '') {
            throw new ConversationActionException('Escreva a nota.');
        }

        $event = $this->record($conversation, $user, ConversationEventType::Note, mb_substr($body, 0, 5000));
        event(ConversationUpdated::from($conversation, 'note'));

        return $event;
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

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function record(Conversation $conversation, ?User $user, ConversationEventType $type, ?string $body = null, ?array $data = null): ConversationEvent
    {
        return ConversationEvent::create([
            'conversation_id' => $conversation->id,
            'user_id' => $user?->id,
            'type' => $type,
            'body' => $body,
            'data' => $data,
        ]);
    }

    /**
     * @param  Closure(Conversation): void  $change
     */
    private function transition(Conversation $conversation, Closure $change): Conversation
    {
        return DB::transaction(function () use ($conversation, $change) {
            $locked = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $change($locked);

            return $locked;
        });
    }

    private function ensureNoOtherActive(Conversation $conversation): void
    {
        $active = $this->router->active($conversation->contact, $conversation->instance);

        if ($active && $active->id !== $conversation->id) {
            throw new ConversationActionException("Este contato já tem outro atendimento em andamento (protocolo {$active->protocol}).");
        }
    }
}
