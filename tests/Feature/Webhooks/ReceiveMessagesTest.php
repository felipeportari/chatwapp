<?php

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Jobs\DownloadMessageMedia;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Instance;
use App\Models\Message;
use App\Models\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->tenant = Tenant::factory()->create();
    $this->dept = asTenant($this->tenant, fn () => Department::factory()->create(['name' => 'Recepção']));
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->dept->id], fn ($f) => $f->connected());
    fakeEvolution(); // media downloads are faked per test
});

function inTenant(Closure $callback): mixed
{
    return asTenant(test()->tenant, $callback);
}

test('a text message creates the contact, a pending conversation in the default department and the message', function () {
    receive($this->instance, 'messages.upsert.text');

    inTenant(function () {
        $contact = Contact::sole();
        expect($contact->jid)->toBe('5511912345678@s.whatsapp.net')
            ->and($contact->phone)->toBe('5511912345678')
            ->and($contact->push_name)->toBe('Maria Cliente');

        $conversation = Conversation::sole();
        expect($conversation->status)->toBe(ConversationStatus::Pending)
            ->and($conversation->department_id)->toBe($this->dept->id)
            ->and($conversation->instance_id)->toBe($this->instance->id)
            ->and($conversation->protocol)->toBe(now()->year.'000001')
            ->and($conversation->unread_count)->toBe(1)
            ->and($conversation->last_message_preview)->toBe('Olá, gostaria de um orçamento')
            ->and($conversation->last_message_at->timestamp)->toBe(1796688000);

        $message = Message::sole();
        expect($message->direction)->toBe(MessageDirection::In)
            ->and($message->type)->toBe(MessageType::Text)
            ->and($message->body)->toBe('Olá, gostaria de um orçamento')
            ->and($message->wa_message_id)->toBe('3EB0C431C26A1916E6A1')
            ->and($message->user_id)->toBeNull()
            ->and($message->raw_payload['key']['id'])->toBe('3EB0C431C26A1916E6A1');
    });
});

test('the same webhook twice never duplicates the message or the counters', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.upsert.text');

    inTenant(function () {
        expect(Message::count())->toBe(1)
            ->and(Conversation::sole()->unread_count)->toBe(1)
            ->and(Contact::count())->toBe(1);
    });
});

test('following messages go to the same conversation; quoted replies are linked', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.upsert.quoted');

    inTenant(function () {
        expect(Conversation::count())->toBe(1)
            ->and(Conversation::sole()->unread_count)->toBe(2);

        $reply = Message::where('wa_message_id', '3EB0QUOTED000000001')->sole();
        expect($reply->quoted_message_id)->toBe(Message::where('wa_message_id', '3EB0C431C26A1916E6A1')->value('id'))
            ->and($reply->quoted_wa_message_id)->toBe('3EB0C431C26A1916E6A1');
    });
});

test('every supported type is stored; unknown types show as unsupported and never disappear', function (string $fixture, MessageType $type, ?string $body, array $metadata) {
    Queue::fake([DownloadMessageMedia::class]);

    receive($this->instance, $fixture);

    inTenant(function () use ($type, $body, $metadata) {
        $message = Message::sole();
        expect($message->type)->toBe($type)
            ->and($message->body)->toBe($body);

        foreach ($metadata as $key => $value) {
            expect(data_get($message->metadata, $key))->toBe($value);
        }

        expect($message->media_status)->toBe($type->hasMedia() ? Message::MEDIA_PENDING : null);
    });

    $type->hasMedia()
        ? Queue::assertPushed(DownloadMessageMedia::class)
        : Queue::assertNotPushed(DownloadMessageMedia::class);
})->with([
    'image' => ['messages.upsert.image', MessageType::Image, 'Foto do produto', []],
    'video' => ['messages.upsert.video', MessageType::Video, null, ['seconds' => 12]],
    'audio' => ['messages.upsert.audio', MessageType::Audio, null, ['seconds' => 7, 'ptt' => true]],
    'document' => ['messages.upsert.document', MessageType::Document, 'Segue o PDF', []],
    'sticker' => ['messages.upsert.sticker', MessageType::Sticker, null, []],
    'location' => ['messages.upsert.location', MessageType::Location, 'Av. Paulista São Paulo - SP', ['latitude' => -23.5613, 'longitude' => -46.6565]],
    'contact' => ['messages.upsert.contact', MessageType::Contact, 'João Silva', ['contacts.0.phones.0' => '+55 11 95555-4444']],
    'unsupported' => ['messages.upsert.unsupported', MessageType::Unsupported, null, ['original_type' => 'pollCreationMessageV3']],
]);

test('media fields are taken from the payload', function () {
    Queue::fake([DownloadMessageMedia::class]);
    receive($this->instance, 'messages.upsert.document');

    $message = inTenant(fn () => Message::sole());
    expect($message->media_mime)->toBe('application/pdf')
        ->and($message->media_name)->toBe('orcamento.pdf')
        ->and($message->media_size)->toBe(20480);
});

test('media is downloaded through Evolution into the tenant folder on the private disk', function () {
    fakeEvolution(['evolution.test/chat/getBase64FromMediaMessage/*' => Http::response([
        'mediaType' => 'audioMessage', 'fileName' => 'x.ogg', 'mimetype' => 'audio/ogg', 'base64' => base64_encode('OggS-fake-audio'),
    ])]);

    receive($this->instance, 'messages.upsert.audio');

    $message = inTenant(fn () => Message::sole());
    expect($message->media_status)->toBe(Message::MEDIA_READY)
        ->and($message->media_path)->toStartWith("tenants/{$this->tenant->id}/media/")
        ->and($message->media_path)->toEndWith('.ogg')
        ->and($message->media_size)->toBe(strlen('OggS-fake-audio'));
    Storage::disk('local')->assertExists($message->media_path);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/chat/getBase64FromMediaMessage/'.$this->instance->evolution_name)
        && $r['message']['key']['id'] === '3EB0AUDIO00000000001'
        && isset($r['message']['message']['audioMessage']['mediaKey'])
        && $r->header('apikey') === [$this->instance->token]);
});

test('a media download that keeps failing is marked as failed', function () {
    Queue::fake([DownloadMessageMedia::class]);
    receive($this->instance, 'messages.upsert.image');
    $message = inTenant(fn () => Message::sole());

    (new DownloadMessageMedia($this->tenant->id, $message->id))->failed(new RuntimeException('gone'));

    expect(inTenant(fn () => $message->fresh()->media_status))->toBe(Message::MEDIA_FAILED);
});

test('groups, status broadcasts and newsletters are ignored', function (string $fixture) {
    receive($this->instance, $fixture);

    inTenant(fn () => expect([Contact::count(), Conversation::count(), Message::count()])->toBe([0, 0, 0]));
})->with(['messages.upsert.group', 'messages.upsert.status-broadcast', 'messages.upsert.newsletter']);

test('@lid: a lid replaced by the phone jid creates the contact by phone', function () {
    receive($this->instance, 'messages.upsert.lid-replaced');

    $contact = inTenant(fn () => Contact::sole());
    expect($contact->jid)->toBe('5511912345678@s.whatsapp.net');
});

test('@lid: phone with lid alternative keeps both identifiers on the same contact', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.upsert.pn-with-lid');

    inTenant(function () {
        $contact = Contact::sole();
        expect($contact->jid)->toBe('5511912345678@s.whatsapp.net')
            ->and($contact->lid)->toBe('128402937461234@lid')
            ->and(Message::count())->toBe(2)
            ->and(Conversation::count())->toBe(1);
    });
});

test('@lid: a lid-only contact is merged when the phone identity appears, never duplicated', function () {
    receive($this->instance, 'messages.upsert.text');      // contact by phone
    receive($this->instance, 'messages.upsert.lid-only');  // unknown lid: separate contact for now

    inTenant(fn () => expect(Contact::count())->toBe(2));

    receive($this->instance, 'messages.upsert.pn-with-lid'); // reveals lid <-> phone

    inTenant(function () {
        $contact = Contact::sole();
        expect($contact->jid)->toBe('5511912345678@s.whatsapp.net')
            ->and($contact->lid)->toBe('128402937461234@lid')
            ->and(Message::where('contact_id', '!=', $contact->id)->count())->toBe(0)
            ->and(Conversation::count())->toBe(1)
            ->and(Message::count())->toBe(3)
            ->and(Conversation::sole()->unread_count)->toBe(3);
    });
});

test('@lid: status updates teach the contact its lid, so a later lid-only message is not a new contact', function () {
    receive($this->instance, 'messages.upsert.text');      // contact by phone
    receive($this->instance, 'send.message.text');         // our reply
    receive($this->instance, 'messages.update.delivered'); // real status updates name the chat by @lid

    inTenant(fn () => expect(Contact::sole()->lid)->toBe('128402937461234@lid'));

    receive($this->instance, 'messages.upsert.lid-only');

    inTenant(function () {
        expect(Contact::count())->toBe(1)
            ->and(Conversation::count())->toBe(1)
            ->and(Message::where('direction', 'in')->count())->toBe(2);
    });
});

test('a message typed on the phone enters the conversation as outgoing without agent', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.upsert.fromme');

    inTenant(function () {
        $message = Message::where('wa_message_id', '3EB0FROMME0000000001')->sole();
        expect($message->direction)->toBe(MessageDirection::Out)
            ->and($message->user_id)->toBeNull()
            ->and($message->status)->toBe(MessageStatus::Sent);

        $conversation = Conversation::sole();
        expect($conversation->unread_count)->toBe(0)
            ->and($conversation->first_response_at)->not->toBeNull()
            ->and(Contact::sole()->push_name)->toBe('Maria Cliente'); // "Você" is never stored as the contact name
    });
});

test('the send.message echo adopts our pending message instead of duplicating it', function () {
    receive($this->instance, 'messages.upsert.text');

    // Our send job created this and has not stored the WhatsApp id yet (race).
    $pending = inTenant(fn () => Message::create([
        'conversation_id' => Conversation::sole()->id,
        'contact_id' => Contact::sole()->id,
        'instance_id' => $this->instance->id,
        'direction' => MessageDirection::Out,
        'type' => MessageType::Text,
        'body' => 'Olá! Em que posso ajudar?',
        'status' => MessageStatus::Pending,
    ]));

    receive($this->instance, 'send.message.text');
    receive($this->instance, 'send.message.text');

    inTenant(function () use ($pending) {
        expect(Message::where('direction', 'out')->count())->toBe(1);
        $fresh = $pending->fresh();
        expect($fresh->wa_message_id)->toBe('3EB0SENT000000000001')
            ->and($fresh->status)->toBe(MessageStatus::Sent);
    });
});

test('status goes forward only, whatever the order of the webhooks', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'send.message.text');

    $status = fn () => inTenant(fn () => Message::where('wa_message_id', '3EB0SENT000000000001')->sole()->status);

    receive($this->instance, 'messages.update.read');
    expect($status())->toBe(MessageStatus::Read);

    receive($this->instance, 'messages.update.delivered'); // late delivery receipt
    expect($status())->toBe(MessageStatus::Read);

    receive($this->instance, 'send.message.text');          // late echo
    expect($status())->toBe(MessageStatus::Read);
});

test('a status update that arrives before the message is applied when the message appears', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.update.delivered');  // message unknown yet

    receive($this->instance, 'send.message.text');

    expect(inTenant(fn () => Message::where('wa_message_id', '3EB0SENT000000000001')->sole()->status))->toBe(MessageStatus::Delivered);
});

test('a reaction attaches to the conversation of its target without counting as unread', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.upsert.reaction');

    inTenant(function () {
        $reaction = Message::where('type', 'reaction')->sole();
        expect($reaction->body)->toBe('👍')
            ->and($reaction->quoted_message_id)->toBe(Message::where('wa_message_id', '3EB0C431C26A1916E6A1')->value('id'))
            ->and(Conversation::sole()->unread_count)->toBe(1);
    });
});

test('a message after the conversation was closed opens a new one with a new protocol', function () {
    receive($this->instance, 'messages.upsert.text');
    inTenant(fn () => Conversation::sole()->update(['status' => ConversationStatus::Closed, 'closed_at' => now()]));

    receive($this->instance, 'messages.upsert.quoted');

    inTenant(function () {
        expect(Conversation::count())->toBe(2)
            ->and(Conversation::orderBy('id')->pluck('protocol')->all())->toBe([now()->year.'000001', now()->year.'000002'])
            ->and(Conversation::where('status', 'pending')->count())->toBe(1);
    });
});

test('protocol numbering is separate per tenant', function () {
    $other = Tenant::factory()->create();
    $otherInstance = makeInstance($other, [], fn ($f) => $f->connected('5511900000000'));

    receive($this->instance, 'messages.upsert.text');
    receive($otherInstance, 'messages.upsert.text');

    expect(inTenant(fn () => Conversation::sole()->protocol))->toBe(now()->year.'000001')
        ->and(asTenant($other, fn () => Conversation::sole()->protocol))->toBe(now()->year.'000001');
});

test('revoked messages are flagged, not removed', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'messages.delete');

    $message = inTenant(fn () => Message::sole());
    expect($message->revoked_at)->not->toBeNull()
        ->and($message->body)->toBe('Olá, gostaria de um orçamento')
        ->and($message->preview())->toBe('🚫 Mensagem apagada');
});

test('contact events give known contacts the name saved in the phone and their photo', function () {
    // Pairing sends the phone's whole address book, groups included: none of it becomes a contact.
    receive($this->instance, 'contacts.upsert');
    receive($this->instance, 'contacts.update');
    inTenant(fn () => expect(Contact::count())->toBe(0));

    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'contacts.upsert');
    receive($this->instance, 'contacts.update');

    $contact = inTenant(fn () => Contact::sole());
    expect($contact->push_name)->toBe('Maria Cliente') // her own profile name, from the message
        ->and($contact->phonebook_name)->toBe('Maria (agenda do celular)')
        ->and($contact->display_name)->toBe('Maria (agenda do celular)')
        ->and($contact->avatar_url)->toBe('https://pps.whatsapp.net/v/t61.24694-24/avatar.jpg');

    // A name typed by the team still wins.
    inTenant(fn () => $contact->update(['name' => 'Maria Souza']));
    expect(inTenant(fn () => $contact->fresh()->display_name))->toBe('Maria Souza');
});

test('a contact event with the profile name or only digits is not taken as the saved name', function (string $pushName) {
    receive($this->instance, 'messages.upsert.text'); // profile name "Maria Cliente"
    receive($this->instance, 'contacts.update', ['data.0.pushName' => $pushName]);

    expect(inTenant(fn () => Contact::sole()->phonebook_name))->toBeNull();
})->with(['profile name' => 'Maria Cliente', 'same name, other case' => ' maria cliente ', 'digits' => '5511912345678', 'formatted number' => '+55 (11) 91234-5678']);

test('the saved name is only learned once the profile name is known', function () {
    // A contact we wrote to first has no profile name yet: an event name could be either.
    inTenant(fn () => Contact::factory()->create(['jid' => '5511912345678@s.whatsapp.net', 'phone' => '5511912345678', 'push_name' => null]));

    receive($this->instance, 'contacts.update');

    expect(inTenant(fn () => Contact::sole()->phonebook_name))->toBeNull();
});

test('stored contact events fill the saved name of existing contacts', function () {
    receive($this->instance, 'messages.upsert.text');
    receive($this->instance, 'contacts.upsert');
    inTenant(fn () => Contact::query()->update(['phonebook_name' => null])); // as before the column existed

    (require database_path('migrations/2026_12_09_000300_backfill_contact_phonebook_names.php'))->up();

    expect(inTenant(fn () => Contact::sole()->phonebook_name))->toBe('Maria (agenda do celular)');
});

test('a suspended company keeps receiving messages', function () {
    $this->tenant->update(['status' => 'suspended']);

    receive($this->instance, 'messages.upsert.text');

    expect(inTenant(fn () => Message::count()))->toBe(1);
});

test('webhooks of a deleted connection are ignored', function () {
    inTenant(fn () => Instance::find($this->instance->id)->delete());

    postWebhook($this->instance, evolutionFixture('messages.upsert.text', $this->instance))->assertOk();

    expect(inTenant(fn () => Message::count()))->toBe(0);
});
