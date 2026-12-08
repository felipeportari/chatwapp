<?php

namespace App\Services\Conversations;

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Events\ConversationUpdated;
use App\Models\Conversation;
use App\Models\Instance;
use App\Models\User;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\Exceptions\EvolutionException;
use App\Services\Inbound\ContactResolver;
use App\Support\Jid;
use Illuminate\Support\Facades\Log;

/**
 * "Nova conversa": starts a conversation with a typed phone number.
 *
 * The number is checked with /chat/whatsappNumbers and the JID returned by
 * WhatsApp is the contact identity (this fixes the Brazilian ninth digit).
 */
class ConversationStarter
{
    public function __construct(
        private readonly EvolutionClient $evolution,
        private readonly ContactResolver $contacts,
        private readonly ConversationRouter $router,
        private readonly ConversationWorkflow $workflow,
    ) {}

    /**
     * @return array{0: Conversation, 1: bool} the conversation and whether it is new
     */
    public function start(User $user, Instance $instance, string $phone): array
    {
        if (! $user->tenant->isActive()) {
            throw new ConversationStartException('A empresa está suspensa.');
        }

        if (! $instance->isConnected()) {
            throw new ConversationStartException('Esta conexão não está conectada.');
        }

        $digits = self::normalizePhone($phone);

        try {
            $result = $this->evolution->whatsappNumbers($instance, [$digits])[0] ?? null;
        } catch (EvolutionException $e) {
            Log::warning('whatsappNumbers failed', ['instance_id' => $instance->id, 'error' => $e->getMessage()]);

            throw new ConversationStartException('Não foi possível consultar o número agora. Tente novamente.');
        }

        $jid = Jid::normalize($result['jid'] ?? null);

        if (! $result || ! $result['exists'] || ! $jid || ! Jid::isPhone($jid)) {
            throw new ConversationStartException('Este número não tem WhatsApp.');
        }

        // The cached branch of the gateway may answer lid: "lid" (a marker, not a JID).
        $lid = Jid::isLid($result['lid']) ? $result['lid'] : null;

        $contact = $this->contacts->resolve($jid, $lid, $result['name']);

        [$conversation, $created] = $this->router->activeOrCreate($contact, $instance, [
            'status' => ConversationStatus::Open,
            'user_id' => $user->id,
        ]);

        if ($created) {
            $this->workflow->record($conversation, $user, ConversationEventType::Started);
            event(ConversationUpdated::from($conversation, 'created'));
        }

        return [$conversation, $created];
    }

    /**
     * Digits only. Without a leading "+", 10 or 11 digits are taken as a
     * Brazilian number (DDD + number) and get the 55 country code.
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (! str_starts_with(trim($phone), '+') && in_array(strlen($digits), [10, 11], true)) {
            $digits = '55'.$digits;
        }

        if (strlen($digits) < 10 || strlen($digits) > 15) {
            throw new ConversationStartException('Informe o número com DDD (e código do país, se não for do Brasil).');
        }

        return $digits;
    }
}
