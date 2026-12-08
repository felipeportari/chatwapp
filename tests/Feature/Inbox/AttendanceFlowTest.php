<?php

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Jobs\MarkConversationRead;
use App\Jobs\SendMessage;
use App\Livewire\Inbox\ConversationList;
use App\Livewire\Inbox\ConversationThread;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Department;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Conversations\ConversationActionException;
use App\Services\Conversations\ConversationStarter;
use App\Services\Conversations\ConversationWorkflow;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Queue::fake([SendMessage::class, MarkConversationRead::class]);
    Http::preventStrayRequests();

    $this->tenant = Tenant::factory()->create();
    [$this->sales, $this->support] = asTenant($this->tenant, fn () => [
        Department::factory()->create(['name' => 'Vendas']),
        Department::factory()->create(['name' => 'Suporte']),
    ]);
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->sales->id], fn ($f) => $f->connected('5511900000000'));

    $this->admin = makeUser($this->tenant, UserRole::Admin, ['name' => 'Ana']);
    $this->supervisor = makeUser($this->tenant, UserRole::Supervisor, ['name' => 'Sara']);
    $this->agent = makeUser($this->tenant, UserRole::Agent, ['name' => 'Carla']);
    $this->colleague = makeUser($this->tenant, UserRole::Agent, ['name' => 'Diego']);
    $this->supportAgent = makeUser($this->tenant, UserRole::Agent, ['name' => 'Bruno']);

    asTenant($this->tenant, function () {
        $this->supervisor->departments()->attach($this->sales->id);
        $this->agent->departments()->attach($this->sales->id);
        $this->colleague->departments()->attach($this->sales->id);
        $this->supportAgent->departments()->attach($this->support->id);

        $this->contact = Contact::factory()->create(['jid' => '5511912345678@s.whatsapp.net', 'phone' => '5511912345678', 'push_name' => 'Maria']);
        $this->conversation = Conversation::factory()->create(['contact_id' => $this->contact->id, 'instance_id' => $this->instance->id]);
    });

    $this->workflow = app(ConversationWorkflow::class);
});

function eventsOf(Conversation $conversation): array
{
    return asTenant($conversation->tenant_id, fn () => ConversationEvent::query()
        ->where('conversation_id', $conversation->id)
        ->orderBy('id')
        ->pluck('type')
        ->map(fn (ConversationEventType $type) => $type->value)
        ->all());
}

test('the whole cycle is recorded: assume, transfer, close, reopen and notes', function () {
    $this->actingAs($this->agent);
    $this->workflow->assume($this->conversation, $this->agent);
    $this->workflow->addNote($this->conversation->fresh(), $this->agent, 'Cliente quer 2ª via do boleto');
    $this->workflow->transfer($this->conversation->fresh(), $this->agent, $this->support->id, $this->supportAgent->id, 'Boleto vencido');

    $this->actingAs($this->supportAgent);
    $this->workflow->close($this->conversation->fresh(), $this->supportAgent);
    $this->workflow->reopen($this->conversation->fresh(), $this->supportAgent);

    expect(eventsOf($this->conversation))->toBe(['assumed', 'note', 'transferred', 'closed', 'reopened']);

    $transfer = asTenant($this->tenant, fn () => ConversationEvent::query()->where('type', 'transferred')->first());
    expect($transfer->user_id)->toBe($this->agent->id)
        ->and($transfer->body)->toBe('Boleto vencido')
        ->and($transfer->data)->toMatchArray(['from_department' => 'Vendas', 'from_user' => 'Carla', 'to_department' => 'Suporte', 'to_user' => 'Bruno'])
        ->and($transfer->summary())->toBe('Carla transferiu para Suporte (Bruno)');

    $conversation = $this->conversation->fresh();
    expect($conversation->status)->toBe(ConversationStatus::Open)
        ->and($conversation->user_id)->toBe($this->supportAgent->id)
        ->and($conversation->closed_at)->toBeNull();
});

test('no attendance action sends anything to WhatsApp', function () {
    // Http::preventStrayRequests() is on: any HTTP call fails the test.
    $this->actingAs($this->agent);
    $this->workflow->assume($this->conversation, $this->agent);
    $this->workflow->addNote($this->conversation->fresh(), $this->agent, 'Interna');
    $this->workflow->transfer($this->conversation->fresh(), $this->agent, $this->sales->id, $this->colleague->id);

    $this->actingAs($this->colleague);
    $this->workflow->close($this->conversation->fresh(), $this->colleague);
    $this->workflow->reopen($this->conversation->fresh(), $this->colleague);

    Queue::assertNotPushed(SendMessage::class);
    expect(asTenant($this->tenant, fn () => Message::query()->count()))->toBe(0);
});

test('transferring to a department puts it back in that queue and the previous agent loses it', function () {
    $this->actingAs($this->agent);
    $this->workflow->assume($this->conversation, $this->agent);
    $this->workflow->transfer($this->conversation->fresh(), $this->agent, $this->support->id);

    $conversation = $this->conversation->fresh();
    expect($conversation->status)->toBe(ConversationStatus::Pending)
        ->and($conversation->user_id)->toBeNull()
        ->and($conversation->department_id)->toBe($this->support->id)
        ->and($this->agent->can('view', $conversation))->toBeFalse()
        ->and($this->agent->can('reply', $conversation))->toBeFalse();

    $this->actingAs($this->supportAgent);
    expect($this->supportAgent->can('assume', $conversation))->toBeTrue();
    Livewire::test(ConversationList::class)->set('tab', 'queue')->assertSee('Maria');
});

test('transferring straight to an agent hands the conversation over', function () {
    $this->actingAs($this->agent);
    $this->workflow->assume($this->conversation, $this->agent);
    $this->workflow->transfer($this->conversation->fresh(), $this->agent, $this->sales->id, $this->colleague->id);

    $conversation = $this->conversation->fresh();
    expect($conversation->status)->toBe(ConversationStatus::Open)
        ->and($conversation->user_id)->toBe($this->colleague->id)
        ->and($this->colleague->can('reply', $conversation))->toBeTrue()
        ->and($this->agent->can('view', $conversation))->toBeFalse();
});

test('a transfer must make sense', function (string $case) {
    $this->actingAs($this->agent);
    $this->workflow->assume($this->conversation, $this->agent);
    $conversation = $this->conversation->fresh();

    [$department, $target, $message] = match ($case) {
        'agent outside the department' => [$this->support->id, $this->colleague->id, 'Este atendente não faz parte do setor escolhido.'],
        'same agent' => [$this->sales->id, $this->agent->id, 'A conversa já está nesse destino.'],
    };

    expect(fn () => $this->workflow->transfer($conversation, $this->agent, $department, $target))
        ->toThrow(ConversationActionException::class, $message);

    expect(eventsOf($this->conversation))->toBe(['assumed']);
})->with(['agent outside the department', 'same agent']);

test('a waiting conversation cannot be sent to the queue it is already in', function () {
    $this->actingAs($this->supervisor);

    expect(fn () => $this->workflow->transfer($this->conversation, $this->supervisor, $this->sales->id))
        ->toThrow(ConversationActionException::class, 'A conversa já está nesse destino.');
});

test('an admin outside the department can receive a transfer', function () {
    $this->actingAs($this->agent);
    $this->workflow->assume($this->conversation, $this->agent);
    $this->workflow->transfer($this->conversation->fresh(), $this->agent, $this->support->id, $this->admin->id);

    expect($this->conversation->fresh()->user_id)->toBe($this->admin->id);
});

test('closing ends the conversation and blocks replies', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id, 'unread_count' => 3])->save());
    $this->actingAs($this->agent);

    $this->workflow->close($this->conversation->fresh(), $this->agent);

    $conversation = $this->conversation->fresh();
    expect($conversation->status)->toBe(ConversationStatus::Closed)
        ->and($conversation->closed_at)->not->toBeNull()
        ->and($conversation->unread_count)->toBe(0)
        ->and($this->agent->can('reply', $conversation))->toBeFalse()
        ->and($this->agent->can('close', $conversation))->toBeFalse();

    expect(fn () => $this->workflow->close($conversation, $this->agent))->toThrow(AuthorizationException::class);
});

test('reopening is refused while the contact has another conversation in progress', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Closed, 'closed_at' => now(), 'user_id' => $this->agent->id])->save());
    $newer = asTenant($this->tenant, fn () => Conversation::factory()->create(['contact_id' => $this->contact->id, 'instance_id' => $this->instance->id]));
    $this->actingAs($this->agent);

    expect(fn () => $this->workflow->reopen($this->conversation->fresh(), $this->agent))
        ->toThrow(ConversationActionException::class, "protocolo {$newer->protocol}");

    expect($this->conversation->fresh()->status)->toBe(ConversationStatus::Closed);
});

test('a conversation of a deleted connection cannot be reopened', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Closed, 'closed_at' => now(), 'user_id' => $this->agent->id])->save());
    asTenant($this->tenant, fn () => $this->instance->delete());
    $this->actingAs($this->agent);

    expect(fn () => $this->workflow->reopen($this->conversation->fresh(), $this->agent))
        ->toThrow(ConversationActionException::class, 'A conexão deste atendimento foi excluída.');
});

test('notes need text and someone who can see the conversation', function () {
    $this->actingAs($this->agent);

    expect(fn () => $this->workflow->addNote($this->conversation, $this->agent, '   '))
        ->toThrow(ConversationActionException::class, 'Escreva a nota.');

    $this->actingAs($this->supportAgent);
    expect(fn () => $this->workflow->addNote($this->conversation, $this->supportAgent, 'Bisbilhotando'))
        ->toThrow(AuthorizationException::class);

    expect(eventsOf($this->conversation))->toBe([]);
});

test('who may transfer, close and reopen', function (string $who, string $status, array $expected) {
    $holder = $this->agent;
    asTenant($this->tenant, fn () => $this->conversation->forceFill([
        'status' => ConversationStatus::from($status),
        'user_id' => $status === 'pending' ? null : $holder->id,
        'closed_at' => $status === 'closed' ? now() : null,
    ])->save());

    $user = $this->{$who};
    $this->actingAs($user);
    $conversation = $this->conversation->fresh();

    expect([
        'transfer' => $user->can('transfer', $conversation),
        'close' => $user->can('close', $conversation),
        'reopen' => $user->can('reopen', $conversation),
    ])->toBe($expected);
})->with([
    'holder, open' => ['agent', 'open', ['transfer' => true, 'close' => true, 'reopen' => false]],
    'holder, closed' => ['agent', 'closed', ['transfer' => false, 'close' => false, 'reopen' => true]],
    'agent of the queue, pending' => ['agent', 'pending', ['transfer' => true, 'close' => false, 'reopen' => false]],
    'colleague, open' => ['colleague', 'open', ['transfer' => false, 'close' => false, 'reopen' => false]],
    'colleague, closed' => ['colleague', 'closed', ['transfer' => false, 'close' => false, 'reopen' => false]],
    'other department, pending' => ['supportAgent', 'pending', ['transfer' => false, 'close' => false, 'reopen' => false]],
    'supervisor of the department, open' => ['supervisor', 'open', ['transfer' => true, 'close' => true, 'reopen' => false]],
    'supervisor of the department, closed' => ['supervisor', 'closed', ['transfer' => false, 'close' => false, 'reopen' => true]],
    'admin, pending' => ['admin', 'pending', ['transfer' => true, 'close' => true, 'reopen' => false]],
    'admin, closed' => ['admin', 'closed', ['transfer' => false, 'close' => false, 'reopen' => true]],
]);

test('a suspended company cannot change conversations', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());
    $this->tenant->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($this->agent);
    $agent = asTenant($this->tenant, fn () => User::query()->find($this->agent->id));
    $conversation = $this->conversation->fresh();

    expect($agent->can('transfer', $conversation))->toBeFalse()
        ->and($agent->can('close', $conversation))->toBeFalse()
        ->and($agent->can('addNote', $conversation))->toBeFalse()
        ->and($agent->can('view', $conversation))->toBeTrue();
});

test('the thread offers only the actions the user may take', function () {
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->assertActionVisible(TestAction::make('transfer'))
        ->assertActionVisible(TestAction::make('note'))
        ->assertActionHidden(TestAction::make('close'))
        ->assertActionHidden(TestAction::make('reopen'))
        ->assertSeeHtml("mountAction('transfer')")
        ->assertDontSeeHtml("mountAction('close')")
        ->assertDontSeeHtml("mountAction('reopen')");

    $this->actingAs($this->colleague);
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());

    // An open conversation of someone else is not even visible to a colleague.
    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])->assertForbidden();
});

test('the thread transfers, closes, reopens and adds notes', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());
    $this->actingAs($this->agent);

    $thread = Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->assertActionVisible(TestAction::make('close'))
        ->callAction(TestAction::make('note'), ['body' => 'Prefere contato à tarde'])
        ->assertSee('Prefere contato à tarde')
        ->assertSee('Nota interna')
        ->callAction(TestAction::make('close'))
        ->assertSee('Carla finalizou o atendimento')
        ->assertActionHidden(TestAction::make('close'))
        ->assertActionVisible(TestAction::make('reopen'))
        ->callAction(TestAction::make('reopen'))
        ->assertSee('Carla reabriu o atendimento')
        ->callAction(TestAction::make('transfer'), ['department_id' => $this->sales->id, 'user_id' => $this->colleague->id, 'note' => 'Assunto de entrega'])
        ->assertNotified('Atendimento transferido.');

    expect($this->conversation->fresh()->user_id)->toBe($this->colleague->id);
    expect(eventsOf($this->conversation))->toBe(['note', 'closed', 'reopened', 'transferred']);

    // Carla no longer sees it; the colleague sees the whole story, notes included.
    $thread->call('refreshThread')->assertSee('Esta conversa não está mais disponível para você.');

    $this->actingAs($this->colleague);
    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->assertSee('Carla transferiu para Vendas (Diego)')
        ->assertSee('Assunto de entrega')
        ->assertSee('Prefere contato à tarde');
});

test('the transfer form lists only members of the chosen department', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->mountAction(TestAction::make('transfer'))
        ->fillForm(['department_id' => $this->support->id])
        ->assertFormFieldExists('user_id', fn ($field) => array_keys($field->getOptions()) === [$this->supportAgent->id]);
});

test('a refused change keeps the modal open with a warning', function () {
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['status' => ConversationStatus::Open, 'user_id' => $this->agent->id])->save());
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->callAction(TestAction::make('transfer'), ['department_id' => $this->sales->id, 'user_id' => $this->agent->id])
        ->assertNotified('A conversa já está nesse destino.')
        ->assertActionMounted(TestAction::make('transfer'));
});

test('starting a conversation records who started it', function () {
    fakeEvolution([
        'evolution.test/chat/whatsappNumbers/*' => Http::response([['jid' => '5511955554444@s.whatsapp.net', 'exists' => true, 'number' => '5511955554444']]),
    ]);
    $this->actingAs($this->agent);

    [$conversation] = app(ConversationStarter::class)->start($this->agent, $this->instance, '11955554444');

    expect(eventsOf($conversation))->toBe(['started']);
});
