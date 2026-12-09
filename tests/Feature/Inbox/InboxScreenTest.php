<?php

use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Filament\App\Pages\Inbox;
use App\Jobs\MarkConversationRead;
use App\Jobs\SendMessage;
use App\Livewire\Inbox\ContactPanel;
use App\Livewire\Inbox\ConversationList;
use App\Livewire\Inbox\ConversationThread;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\Setting;
use App\Models\Tenant;
use App\Services\Conversations\ConversationStarter;
use App\Services\Conversations\ConversationStartException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->tenant = Tenant::factory()->create();
    [$this->sales, $this->support] = asTenant($this->tenant, fn () => [
        Department::factory()->create(['name' => 'Vendas']),
        Department::factory()->create(['name' => 'Suporte']),
    ]);
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->sales->id], fn ($f) => $f->connected('5511900000000'));
    $this->agent = makeUser($this->tenant, UserRole::Agent, ['name' => 'Carla']);
    $this->colleague = makeUser($this->tenant, UserRole::Agent, ['name' => 'Diego']);
    $this->supportAgent = makeUser($this->tenant, UserRole::Agent);
    $this->supervisor = makeUser($this->tenant, UserRole::Supervisor);

    asTenant($this->tenant, function () {
        $this->agent->departments()->attach($this->sales->id);
        $this->colleague->departments()->attach($this->sales->id);
        $this->supportAgent->departments()->attach($this->support->id);
        $this->supervisor->departments()->attach($this->sales->id);

        $this->contact = Contact::factory()->create(['jid' => '5511912345678@s.whatsapp.net', 'phone' => '5511912345678', 'push_name' => 'Maria']);
        $this->waiting = Conversation::factory()->create(['contact_id' => $this->contact->id, 'instance_id' => $this->instance->id, 'unread_count' => 2]);
        foreach (['3EB0IN1', '3EB0IN2'] as $id) {
            Message::factory()->create([
                'conversation_id' => $this->waiting->id,
                'wa_message_id' => $id,
                'raw_payload' => ['key' => ['remoteJid' => '5511912345678@s.whatsapp.net', 'fromMe' => false, 'id' => $id]],
            ]);
        }
    });
});

test('the chat page renders for every role', function (string $role) {
    $this->actingAs($this->{$role});

    $this->get(Inbox::getUrl())->assertOk()->assertSee('Nova conversa');
    Livewire::test(Inbox::class)->assertOk();
})->with(['agent', 'supervisor']);

test('an open conversation switches the page to the full-height chat layout', function () {
    Queue::fake();
    $this->actingAs($this->agent);

    $this->get(Inbox::getUrl())->assertOk()->assertSee('cw-inbox-closed')->assertDontSee('cw-inbox-open');

    // Below the widest screens the contact panel is a drawer, opened from the chat header.
    $this->get(Inbox::getUrl(['c' => $this->waiting->id]))->assertOk()
        ->assertSee('cw-inbox-open')
        ->assertSee('inbox-contact-panel');
});

test('the connection filter only appears when there is a connection to choose', function () {
    $this->actingAs($this->agent);
    Livewire::test(ConversationList::class)->assertDontSee('Todas as conexões');

    makeInstance($this->tenant, [], fn ($f) => $f->connected('5511900000009'));
    Livewire::test(ConversationList::class)->assertSee('Todas as conexões');
});

test('the queue tab lists waiting conversations of the user departments only', function () {
    $this->actingAs($this->agent);
    Livewire::test(ConversationList::class)
        ->call('setTab', 'queue')
        ->assertSee('Maria')
        ->assertViewHas('counts', ['mine' => 0, 'queue' => 1]);

    $this->actingAs($this->supportAgent);
    Livewire::test(ConversationList::class)
        ->call('setTab', 'queue')
        ->assertDontSee('Maria')
        ->assertViewHas('counts', ['mine' => 0, 'queue' => 0]);
});

test('search finds by name, phone digits and protocol', function (string $term, bool $found) {
    $this->actingAs($this->supervisor);

    Livewire::test(ConversationList::class)
        ->call('setTab', 'queue')
        ->set('search', $term === 'protocol' ? $this->waiting->protocol : $term)
        ->{$found ? 'assertSee' : 'assertDontSee'}('Maria');
})->with([
    'name' => ['mar', true],
    'phone' => ['912345678', true],
    'protocol' => ['protocol', true],
    'nothing' => ['zzz', false],
]);

test('a new conversation in the queue is announced to whoever sees that queue', function () {
    $this->actingAs($this->agent);
    $list = Livewire::test(ConversationList::class);

    asTenant($this->tenant, fn () => Conversation::factory()->create([
        'contact_id' => Contact::factory()->create(['push_name' => 'João'])->id,
        'instance_id' => $this->instance->id,
        'last_message_preview' => 'Preciso de ajuda',
    ]));

    $list->call('checkQueue')->assertDispatched('inbox-new-conversation', title: 'Nova conversa na fila', body: 'João: Preciso de ajuda');
    $list->call('checkQueue')->assertNotDispatched('inbox-new-conversation');

    // A queue the user does not see is not announced.
    $this->actingAs($this->supportAgent);
    $other = Livewire::test(ConversationList::class);
    asTenant($this->tenant, fn () => Conversation::factory()->create(['instance_id' => $this->instance->id]));
    $other->call('checkQueue')->assertNotDispatched('inbox-new-conversation');
});

test('assuming takes the conversation, clears unread and sends read receipts', function () {
    fakeEvolution(['evolution.test/chat/markMessageAsRead/*' => Http::response(['message' => 'Read messages', 'read' => 'success'])]);
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])
        ->assertSee('Assumir')
        ->call('assume')
        ->assertHasNoErrors()
        ->assertSee('Digite uma mensagem');

    $fresh = asTenant($this->tenant, fn () => $this->waiting->fresh());
    expect($fresh->status)->toBe(ConversationStatus::Open)
        ->and($fresh->user_id)->toBe($this->agent->id)
        ->and($fresh->unread_count)->toBe(0);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/chat/markMessageAsRead/')
        && collect($r['readMessages'])->pluck('id')->sort()->values()->all() === ['3EB0IN1', '3EB0IN2']
        && $r['readMessages'][0]['fromMe'] === false);
});

test('read receipts are not sent when the company turned them off', function () {
    fakeEvolution();
    asTenant($this->tenant, fn () => Setting::current()->update(['mark_as_read' => false]));
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])->call('assume');

    expect(asTenant($this->tenant, fn () => $this->waiting->fresh()->unread_count))->toBe(0);
    Http::assertNothingSent();
});

test('looking at a conversation someone else handles does not mark it as read', function () {
    fakeEvolution();
    asTenant($this->tenant, fn () => $this->waiting->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->colleague->id])->save());
    $this->actingAs($this->supervisor);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])
        ->assertSee('Em atendimento por Diego')
        ->assertDontSee('Digite uma mensagem');

    expect(asTenant($this->tenant, fn () => $this->waiting->fresh()->unread_count))->toBe(2);
    Http::assertNothingSent();
});

test('only one agent wins when two assume at the same time', function () {
    fakeEvolution(['evolution.test/chat/markMessageAsRead/*' => Http::response([])]);
    $this->actingAs($this->colleague);
    $late = Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id]);

    $this->actingAs($this->agent);
    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])->call('assume');

    $this->actingAs($this->colleague);
    $late->call('assume')->assertNotified('Outro atendente já assumiu esta conversa.');

    expect(asTenant($this->tenant, fn () => $this->waiting->fresh()->user_id))->toBe($this->agent->id);
});

test('an agent from another department cannot assume or open the conversation', function () {
    $this->actingAs($this->supportAgent);

    expect($this->supportAgent->can('assume', $this->waiting))->toBeFalse();
    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])->assertForbidden();
});

test('the composer sends text and replies through the thread', function () {
    Queue::fake([SendMessage::class, MarkConversationRead::class]);
    asTenant($this->tenant, fn () => $this->waiting->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());
    $quoted = asTenant($this->tenant, fn () => Message::where('wa_message_id', '3EB0IN2')->sole());
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])
        ->call('replyTo', $quoted->id)
        ->assertSet('replyToId', $quoted->id)
        ->set('body', 'Claro, já verifico.')
        ->call('send')
        ->assertSet('body', '')
        ->assertSet('replyToId', null)
        ->assertDispatched('inbox-thread-sent')
        ->assertSee('Claro, já verifico.');

    $sent = asTenant($this->tenant, fn () => Message::where('direction', 'out')->sole());
    expect($sent->quoted_message_id)->toBe($quoted->id)
        ->and($sent->user_id)->toBe($this->agent->id);
});

test('the thread shows earlier conversations of the contact to whoever handles it now', function () {
    asTenant($this->tenant, function () {
        $old = Conversation::factory()->closed()->create(['contact_id' => $this->contact->id, 'instance_id' => $this->instance->id, 'user_id' => $this->colleague->id, 'department_id' => $this->support->id]);
        Message::factory()->create(['conversation_id' => $old->id, 'body' => 'Pedido antigo 4471']);
        $this->old = $old;
    });

    $this->actingAs($this->agent);
    Livewire::test(ConversationThread::class, ['conversationId' => $this->waiting->id])
        ->assertSee('Pedido antigo 4471')
        ->assertSee('Atendimento '.$this->old->protocol);

    // Once nothing of the contact is in the agent's hands, the old one is out of reach.
    asTenant($this->tenant, fn () => $this->waiting->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->colleague->id])->save());
    expect($this->agent->can('view', asTenant($this->tenant, fn () => Message::where('body', 'Pedido antigo 4471')->sole())))->toBeFalse();
});

test('the contact panel saves name and notes', function () {
    $this->actingAs($this->agent);

    Livewire::test(ContactPanel::class, ['conversationId' => $this->waiting->id])
        ->assertSee($this->waiting->protocol)
        ->set('name', 'Maria Souza')
        ->set('notes', 'Prefere contato à tarde.')
        ->call('saveContact')
        ->assertHasNoErrors();

    $contact = asTenant($this->tenant, fn () => $this->contact->fresh());
    expect($contact->name)->toBe('Maria Souza')->and($contact->notes)->toBe('Prefere contato à tarde.');
});

test('new conversation uses the JID returned by WhatsApp, not the typed number', function () {
    fakeEvolution(['evolution.test/chat/whatsappNumbers/*' => Http::response([
        ['exists' => true, 'jid' => '5511987654321@s.whatsapp.net', 'number' => '1187654321'],
    ])]);
    $this->actingAs($this->agent);

    Livewire::test(Inbox::class)
        ->callAction(TestAction::make('newConversation'), ['instance_id' => $this->instance->id, 'phone' => '(11) 8765-4321'])
        ->assertHasNoActionErrors();

    Http::assertSent(fn (Request $r) => $r['numbers'] === ['551187654321']);

    $contact = asTenant($this->tenant, fn () => Contact::where('jid', '5511987654321@s.whatsapp.net')->sole());
    $conversation = asTenant($this->tenant, fn () => Conversation::where('contact_id', $contact->id)->sole());

    expect($contact->phone)->toBe('5511987654321')
        ->and($conversation->status)->toBe(ConversationStatus::Open)
        ->and($conversation->user_id)->toBe($this->agent->id)
        ->and($conversation->department_id)->toBe($this->sales->id);
});

test('new conversation refuses numbers without WhatsApp and reuses an active conversation', function () {
    fakeEvolution(['evolution.test/chat/whatsappNumbers/*' => Http::sequence()
        ->push([['exists' => false, 'jid' => '5511900001111@s.whatsapp.net', 'number' => '11900001111']])
        ->push([['exists' => true, 'jid' => '5511912345678@s.whatsapp.net', 'number' => '11912345678']])]);
    $starter = app(ConversationStarter::class);

    expect(fn () => $starter->start($this->agent, $this->instance, '11900001111'))
        ->toThrow(ConversationStartException::class, 'Este número não tem WhatsApp.');

    $this->actingAs($this->agent);
    [$conversation, $created] = $starter->start($this->agent, $this->instance, '11912345678');

    expect($created)->toBeFalse()
        ->and($conversation->id)->toBe($this->waiting->id)
        ->and(asTenant($this->tenant, fn () => Contact::count()))->toBe(1);
});

test('typed numbers are normalized', function (string $typed, ?string $expected) {
    if ($expected === null) {
        expect(fn () => ConversationStarter::normalizePhone($typed))->toThrow(ConversationStartException::class);

        return;
    }

    expect(ConversationStarter::normalizePhone($typed))->toBe($expected);
})->with([
    ['(11) 91234-5678', '5511912345678'],
    ['+55 11 91234-5678', '5511912345678'],
    ['1132345678', '551132345678'],
    ['+1 415 555 2671', '14155552671'],
    ['1234', null],
]);
