<?php

namespace App\Services\Conversations;

use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Instance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds the unfinished conversation of a contact on an instance, or opens a new
 * one waiting in the instance's default department with a fresh protocol.
 */
class ConversationRouter
{
    public function __construct(private readonly ProtocolGenerator $protocols) {}

    public function active(Contact $contact, Instance $instance): ?Conversation
    {
        return Conversation::query()
            ->where('contact_id', $contact->id)
            ->where('instance_id', $instance->id)
            ->where('status', '!=', ConversationStatus::Closed)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes  used only when a new conversation is opened (e.g. status, user_id)
     * @return array{0: Conversation, 1: bool} the conversation and whether it was created
     */
    public function activeOrCreate(Contact $contact, Instance $instance, array $attributes = []): array
    {
        if ($conversation = $this->active($contact, $instance)) {
            return [$conversation, false];
        }

        $key = "tenant:{$contact->tenant_id}:lock:conversation:{$contact->id}:{$instance->id}";

        return Cache::lock($key, 15)->block(15, function () use ($contact, $instance, $attributes) {
            if ($conversation = $this->active($contact, $instance)) {
                return [$conversation, false];
            }

            try {
                // Savepoint: the partial unique index is the last line of defence.
                $conversation = DB::transaction(fn () => Conversation::create([
                    'contact_id' => $contact->id,
                    'instance_id' => $instance->id,
                    'department_id' => $instance->department_id,
                    'status' => ConversationStatus::Pending,
                    'protocol' => $this->protocols->next(),
                    ...$attributes,
                ]));
            } catch (UniqueConstraintViolationException) {
                return [$this->active($contact, $instance) ?? throw new \RuntimeException('Conversation race could not be resolved.'), false];
            }

            return [$conversation, true];
        });
    }
}
