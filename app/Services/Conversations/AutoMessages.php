<?php

namespace App\Services\Conversations;

use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Outbound\OutboundMessenger;
use App\Support\BusinessHours;
use App\Support\MessageTemplate;

/**
 * Greeting, away and closing messages. Each goes at most once per conversation:
 * the matching *_sent_at column is claimed with a conditional UPDATE first, so
 * repeated webhooks or two workers never send it twice.
 */
class AutoMessages
{
    /** Older messages (history catching up after the phone was offline) get no automatic reply. */
    private const MAX_AGE_MINUTES = 10;

    public function __construct(private readonly OutboundMessenger $messenger) {}

    /**
     * After a customer message is stored. A new conversation gets the greeting
     * inside business hours; outside them, a waiting conversation gets the away message.
     */
    public function afterInbound(Conversation $conversation, Message $message, bool $created): void
    {
        if (! $message->sent_at || $message->sent_at->lt(now()->subMinutes(self::MAX_AGE_MINUTES))) {
            return;
        }

        $tenant = $this->activeTenant($conversation);

        if (! $tenant) {
            return;
        }

        $settings = Setting::current();
        $open = BusinessHours::isOpen($settings->business_hours, $tenant->timezone, now());

        if ($open && $created && $settings->greeting_enabled) {
            $this->send($conversation, 'greeting_sent_at', (string) $settings->greeting_message);
        } elseif (! $open && $settings->away_enabled && $conversation->status === ConversationStatus::Pending) {
            $this->send($conversation, 'away_sent_at', (string) $settings->away_message);
        }
    }

    /**
     * After an agent finishes the conversation.
     */
    public function afterClose(Conversation $conversation, User $closer): void
    {
        if (! $this->activeTenant($conversation)) {
            return;
        }

        $settings = Setting::current();

        if ($settings->closing_enabled) {
            $this->send($conversation, 'closing_sent_at', (string) $settings->closing_message, $closer);
        }
    }

    private function send(Conversation $conversation, string $column, string $template, ?User $agent = null): void
    {
        if (trim($template) === '' || $conversation->instance->trashed()) {
            return;
        }

        $claimed = Conversation::query()->whereKey($conversation->id)->whereNull($column)->update([$column => now()]);

        if ($claimed !== 1) {
            return;
        }

        $conversation->loadMissing('contact');
        $this->messenger->sendAutomated($conversation, MessageTemplate::render($template, $conversation, $agent));
    }

    private function activeTenant(Conversation $conversation): ?Tenant
    {
        $tenant = Tenant::query()->find($conversation->tenant_id);

        return $tenant?->isActive() ? $tenant : null;
    }
}
