<?php

use App\Enums\ConversationStatus;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\UserRole;
use App\Jobs\SendMessage;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\Setting;
use App\Models\Tenant;
use App\Services\Outbound\OutboundMessageException;
use App\Services\Outbound\OutboundMessenger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * What Evolution's /message/send* returns (the stored WAMessage), see docs/evolution-notes.md.
 *
 * @return array<string, mixed>
 */
function sentResponse(string $id = '3EB0SENT000000000001', string $text = 'Olá! Em que posso ajudar?'): array
{
    return [
        'key' => ['remoteJid' => '5511912345678@s.whatsapp.net', 'fromMe' => true, 'id' => $id],
        'pushName' => '',
        'status' => 'PENDING',
        'message' => ['conversation' => $text],
        'messageType' => 'conversation',
        'messageTimestamp' => 1796688000,
        'instanceId' => '4d99ce76-8b2b-47c4-8d73-769f180d7d5b',
        'source' => 'unknown',
    ];
}

function messenger(): OutboundMessenger
{
    return app(OutboundMessenger::class);
}

beforeEach(function () {
    Storage::fake('local');
    $this->tenant = Tenant::factory()->create();
    $this->dept = asTenant($this->tenant, fn () => Department::factory()->create());
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->dept->id, 'label' => 'Comercial'], fn ($f) => $f->connected('5511900000000'));
    $this->agent = makeUser($this->tenant, UserRole::Agent, ['name' => 'Carla']);
    $this->other = makeUser($this->tenant, UserRole::Agent);

    asTenant($this->tenant, function () {
        $this->agent->departments()->attach($this->dept->id);
        $this->other->departments()->attach($this->dept->id);
        $this->contact = Contact::factory()->create(['jid' => '5511912345678@s.whatsapp.net', 'phone' => '5511912345678']);
        $this->conversation = Conversation::factory()->open($this->agent->id)->create([
            'contact_id' => $this->contact->id,
            'instance_id' => $this->instance->id,
            'unread_count' => 3,
            'first_response_at' => null,
        ]);
    });

    $this->actingAs($this->agent);
});

test('a text appears at once as pending and the job sends it', function () {
    Queue::fake([SendMessage::class]);

    $message = messenger()->sendText($this->conversation, $this->agent, '  Olá! Em que posso ajudar?  ');

    expect($message->status)->toBe(MessageStatus::Pending)
        ->and($message->body)->toBe('Olá! Em que posso ajudar?')
        ->and($message->user_id)->toBe($this->agent->id)
        ->and($message->wa_message_id)->toBeNull();

    $conversation = $this->conversation->fresh();
    expect($conversation->unread_count)->toBe(0)
        ->and($conversation->first_response_at)->not->toBeNull()
        ->and($conversation->last_message_preview)->toBe('Olá! Em que posso ajudar?');

    Queue::assertPushedOn('messages', SendMessage::class, fn ($job) => $job->messageId === $message->id && $job->tenantId === $this->tenant->id);
});

test('the job records the WhatsApp id and marks it sent', function () {
    fakeEvolution(['evolution.test/message/sendText/*' => Http::response(sentResponse(), 201)]);

    $message = messenger()->sendText($this->conversation, $this->agent, 'Olá! Em que posso ajudar?');

    expect($message->fresh()->wa_message_id)->toBe('3EB0SENT000000000001')
        ->and($message->fresh()->status)->toBe(MessageStatus::Sent);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/message/sendText/'.$this->instance->evolution_name)
        && $r['number'] === '5511912345678@s.whatsapp.net'
        && $r['text'] === 'Olá! Em que posso ajudar?'
        && $r->header('apikey') === [$this->instance->token]);
});

test('the echo after the response never duplicates the message', function () {
    fakeEvolution(['evolution.test/message/sendText/*' => Http::response(sentResponse(), 201)]);

    messenger()->sendText($this->conversation, $this->agent, 'Olá! Em que posso ajudar?');
    receive($this->instance, 'send.message.text');
    receive($this->instance, 'messages.update.delivered');

    $messages = asTenant($this->tenant, fn () => Message::all());
    expect($messages)->toHaveCount(1)
        ->and($messages->first()->user_id)->toBe($this->agent->id)
        ->and($messages->first()->status)->toBe(MessageStatus::Delivered);
});

test('when the response is lost, the echo adopts the message instead of duplicating it', function () {
    fakeEvolution(['evolution.test/message/sendText/*' => fn () => throw new ConnectionException('timeout')]);

    $message = messenger()->sendText($this->conversation, $this->agent, 'Olá! Em que posso ajudar?');
    expect($message->fresh()->status)->toBe(MessageStatus::Failed)
        ->and($message->fresh()->error)->toContain('Tente reenviar');

    receive($this->instance, 'send.message.text');

    $messages = asTenant($this->tenant, fn () => Message::all());
    expect($messages)->toHaveCount(1)
        ->and($messages->first()->id)->toBe($message->id)
        ->and($messages->first()->wa_message_id)->toBe('3EB0SENT000000000001')
        ->and($messages->first()->status)->toBe(MessageStatus::Sent)
        ->and($messages->first()->error)->toBeNull();
});

test('a refused send is marked failed with a readable error and can be resent', function () {
    fakeEvolution(['evolution.test/message/sendText/*' => Http::sequence()
        ->push(['status' => 400, 'error' => 'Bad Request', 'response' => ['message' => [['jid' => '5511912345678@s.whatsapp.net', 'exists' => false, 'number' => '5511912345678']]]], 400)
        ->push(sentResponse(), 201)]);

    $message = messenger()->sendText($this->conversation, $this->agent, 'Olá! Em que posso ajudar?');
    expect($message->fresh()->status)->toBe(MessageStatus::Failed)
        ->and($message->fresh()->error)->toBe('Este número não tem WhatsApp.');

    messenger()->retry($message->fresh(), $this->agent);

    expect($message->fresh()->status)->toBe(MessageStatus::Sent)
        ->and($message->fresh()->wa_message_id)->toBe('3EB0SENT000000000001');
    Http::assertSentCount(2);
});

test('a message WhatsApp confirmed cannot be resent', function () {
    fakeEvolution(['evolution.test/message/sendText/*' => Http::response(sentResponse(), 201)]);
    $message = messenger()->sendText($this->conversation, $this->agent, 'Olá! Em que posso ajudar?');

    expect($this->agent->can('retry', $message->fresh()))->toBeFalse();
});

test('a reply quotes the original message key', function () {
    fakeEvolution(['evolution.test/message/sendText/*' => Http::response(sentResponse(), 201)]);
    $quoted = asTenant($this->tenant, fn () => Message::factory()->create([
        'conversation_id' => $this->conversation->id,
        'body' => 'Qual o prazo?',
        'wa_message_id' => '3EB0QUESTION0000001',
        'raw_payload' => ['key' => ['remoteJid' => '5511912345678@s.whatsapp.net', 'fromMe' => false, 'id' => '3EB0QUESTION0000001']],
    ]));

    $message = messenger()->sendText($this->conversation, $this->agent, 'Amanhã.', $quoted);

    expect($message->quoted_message_id)->toBe($quoted->id);
    Http::assertSent(fn (Request $r) => $r['quoted']['key']['id'] === '3EB0QUESTION0000001'
        && $r['quoted']['key']['fromMe'] === false
        && $r['quoted']['message']['conversation'] === 'Qual o prazo?');
});

test('files go as image, video, document or WhatsApp audio', function (string $name, string $bytes, MessageType $type, string $endpoint, array $expected) {
    fakeEvolution([
        "evolution.test/message/{$endpoint}/*" => Http::response(sentResponse('3EB0FILE'), 201),
        'evolution.test/message/sendText/*' => Http::response(sentResponse('3EB0CAPTION'), 201),
    ]);

    [$message] = messenger()->sendFile($this->conversation, $this->agent, UploadedFile::fake()->createWithContent($name, $bytes), 'Segue', null);

    expect($message->type)->toBe($type)
        ->and($message->media_status)->toBe(Message::MEDIA_READY)
        ->and($message->media_path)->toStartWith("tenants/{$this->tenant->id}/media/")
        ->and($message->fresh()->status)->toBe(MessageStatus::Sent);
    Storage::disk('local')->assertExists($message->media_path);

    Http::assertSent(function (Request $r) use ($endpoint, $expected, $bytes) {
        if (! str_contains($r->url(), "/message/{$endpoint}/")) {
            return false;
        }

        foreach ($expected as $key => $value) {
            if ($r[$key] !== $value) {
                return false;
            }
        }

        return $r[$endpoint === 'sendWhatsAppAudio' ? 'audio' : 'media'] === base64_encode($bytes);
    });
})->with([
    'image' => ['foto.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00".str_repeat("\x00", 64), MessageType::Image, 'sendMedia', ['mediatype' => 'image', 'mimetype' => 'image/jpeg', 'caption' => 'Segue']],
    'video' => ['video.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 32), MessageType::Video, 'sendMedia', ['mediatype' => 'video', 'mimetype' => 'video/mp4']],
    'document' => ['orcamento.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n", MessageType::Document, 'sendMedia', ['mediatype' => 'document', 'fileName' => 'orcamento.pdf', 'mimetype' => 'application/pdf']],
    'audio' => ['audio.mp3', "ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00", 10), MessageType::Audio, 'sendWhatsAppAudio', ['number' => '5511912345678@s.whatsapp.net']],
]);

test('a caption sent with an audio goes as a separate text', function () {
    Queue::fake([SendMessage::class]);

    $sent = messenger()->sendFile($this->conversation, $this->agent, UploadedFile::fake()->createWithContent('a.mp3', "ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00", 10)), 'Ouça', null);

    expect($sent)->toHaveCount(2)
        ->and($sent[0]->type)->toBe(MessageType::Audio)
        ->and($sent[0]->body)->toBeNull()
        ->and($sent[1]->body)->toBe('Ouça');
});

test('only the agent holding an open conversation can write', function (string $case, string $error) {
    Queue::fake([SendMessage::class]);

    match ($case) {
        'other' => asTenant($this->tenant, fn () => $this->conversation->forceFill(['user_id' => $this->other->id])->save()),
        'pending' => asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Pending, 'user_id' => null])->save()),
        'closed' => asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Closed, 'closed_at' => now()])->save()),
        'suspended' => $this->tenant->update(['status' => 'suspended']) && $this->agent->unsetRelation('tenant'),
    };

    expect(fn () => messenger()->sendText($this->conversation->fresh(), $this->agent, 'Oi'))
        ->toThrow(OutboundMessageException::class, $error);

    expect(asTenant($this->tenant, fn () => Message::count()))->toBe(0);
})->with([
    'held by another agent' => ['other', 'Assuma o atendimento para responder.'],
    'still waiting' => ['pending', 'Assuma o atendimento para responder.'],
    'closed' => ['closed', 'Este atendimento foi finalizado.'],
    'company suspended' => ['suspended', 'A empresa está suspensa.'],
]);

test('a message queued before the company was suspended is not sent', function () {
    Queue::fake([SendMessage::class]);
    fakeEvolution();
    $message = messenger()->sendText($this->conversation, $this->agent, 'Oi');
    $this->tenant->update(['status' => 'suspended']);

    app()->call([new SendMessage($this->tenant->id, $message->id), 'handle']);

    expect(asTenant($this->tenant, fn () => $message->fresh()))
        ->status->toBe(MessageStatus::Failed)
        ->error->toContain('suspensa');
    Http::assertNothingSent();
});

test('a disconnected connection fails the message without calling Evolution', function () {
    fakeEvolution();
    asTenant($this->tenant, fn () => $this->instance->forceFill(['status' => 'disconnected'])->save());

    $message = messenger()->sendText($this->conversation, $this->agent, 'Oi');

    expect($message->fresh()->status)->toBe(MessageStatus::Failed)
        ->and($message->fresh()->error)->toBe('A conexão "Comercial" não está conectada.');
    Http::assertNothingSent();
});

test('the agent signature is added when the company enables it', function () {
    Queue::fake([SendMessage::class]);
    asTenant($this->tenant, fn () => Setting::current()->update(['signature_enabled' => true]));

    $message = messenger()->sendText($this->conversation, $this->agent, 'Bom dia');

    expect($message->body)->toBe("*Carla:*\nBom dia");
});
