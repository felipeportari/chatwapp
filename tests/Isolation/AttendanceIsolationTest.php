<?php

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Jobs\MarkConversationRead;
use App\Jobs\SendMessage;
use App\Livewire\Inbox\ConversationThread;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Department;
use App\Models\Tenant;
use App\Services\Conversations\ConversationWorkflow;
use App\Tenancy\CrossTenant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Queue::fake([SendMessage::class, MarkConversationRead::class]);

    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();
    $this->adminA = makeUser($this->tenantA, UserRole::Admin, ['name' => 'Admin A']);
    $this->adminB = makeUser($this->tenantB, UserRole::Admin, ['name' => 'Admin B']);

    $this->deptA = asTenant($this->tenantA, fn () => Department::factory()->create(['name' => 'Setor A']));
    $this->deptB = asTenant($this->tenantB, fn () => Department::factory()->create(['name' => 'Setor B']));
    $this->instanceA = makeInstance($this->tenantA, ['department_id' => $this->deptA->id], fn ($f) => $f->connected('5511900000001'));
    $this->instanceB = makeInstance($this->tenantB, ['department_id' => $this->deptB->id], fn ($f) => $f->connected('5511900000002'));

    $this->conversationA = asTenant($this->tenantA, function () {
        $contact = Contact::factory()->create(['phone' => '5511977776666', 'jid' => '5511977776666@s.whatsapp.net']);

        return Conversation::factory()->open($this->adminA->id)->create(['contact_id' => $contact->id, 'instance_id' => $this->instanceA->id]);
    });

    $this->conversationB = asTenant($this->tenantB, function () {
        // Same customer number in the other company.
        $contact = Contact::factory()->create(['phone' => '5511977776666', 'jid' => '5511977776666@s.whatsapp.net']);
        $conversation = Conversation::factory()->open($this->adminB->id)->create(['contact_id' => $contact->id, 'instance_id' => $this->instanceB->id]);
        app(ConversationWorkflow::class)->record($conversation, $this->adminB, ConversationEventType::Note, 'Segredo comercial da empresa B');

        return $conversation;
    });

    $this->workflow = app(ConversationWorkflow::class);
});

test('a conversation cannot be transferred to another company department or user', function () {
    $this->actingAs($this->adminA);

    expect(fn () => $this->workflow->transfer($this->conversationA, $this->adminA, $this->deptB->id))
        ->toThrow(ModelNotFoundException::class);

    expect(fn () => $this->workflow->transfer($this->conversationA, $this->adminA, $this->deptA->id, $this->adminB->id))
        ->toThrow(ModelNotFoundException::class);

    $conversation = asTenant($this->tenantA, fn () => $this->conversationA->fresh());
    expect($conversation->department_id)->toBe($this->deptA->id)
        ->and($conversation->user_id)->toBe($this->adminA->id)
        ->and(asTenant($this->tenantA, fn () => ConversationEvent::query()->count()))->toBe(0);
});

test('the transfer form refuses ids from another company', function () {
    $this->actingAs($this->adminA);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversationA->id])
        ->callAction(TestAction::make('transfer'), ['department_id' => $this->deptB->id])
        ->assertHasFormErrors(['department_id']);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversationA->id])
        ->callAction(TestAction::make('transfer'), ['department_id' => $this->deptA->id, 'user_id' => $this->adminB->id])
        ->assertHasFormErrors(['user_id']);

    expect(asTenant($this->tenantA, fn () => $this->conversationA->fresh()->user_id))->toBe($this->adminA->id);
});

test('the transfer form never lists another company departments or users', function () {
    $this->actingAs($this->adminA);
    asTenant($this->tenantB, fn () => $this->adminB->departments()->attach($this->deptB->id));

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversationA->id])
        ->mountAction(TestAction::make('transfer'))
        ->assertFormFieldExists('department_id', fn ($field) => array_keys($field->getOptions()) === [$this->deptA->id])
        ->fillForm(['department_id' => $this->deptA->id])
        ->assertFormFieldExists('user_id', fn ($field) => ! array_key_exists($this->adminB->id, $field->getOptions()));
});

test('company A cannot act on, or annotate, a company B conversation', function (string $method) {
    $this->actingAs($this->adminA);

    $call = match ($method) {
        'assume' => fn () => $this->workflow->assume($this->conversationB, $this->adminA),
        'transfer' => fn () => $this->workflow->transfer($this->conversationB, $this->adminA, $this->deptA->id),
        'close' => fn () => $this->workflow->close($this->conversationB, $this->adminA),
        'reopen' => fn () => $this->workflow->reopen($this->conversationB, $this->adminA),
        'note' => fn () => $this->workflow->addNote($this->conversationB, $this->adminA, 'Intrusão'),
    };

    expect($call)->toThrow(Exception::class);

    $conversation = asTenant($this->tenantB, fn () => $this->conversationB->fresh());
    expect($conversation->status)->toBe(ConversationStatus::Open)
        ->and($conversation->department_id)->toBe($this->deptB->id)
        ->and(asTenant($this->tenantB, fn () => ConversationEvent::query()->pluck('body')->all()))->toBe(['Segredo comercial da empresa B']);
})->with(['assume', 'transfer', 'close', 'reopen', 'note']);

test('notes and events of another company never show up', function () {
    $this->actingAs($this->adminA);

    expect(ConversationEvent::query()->count())->toBe(0)
        ->and(ConversationEvent::query()->find(CrossTenant::run(fn () => ConversationEvent::query()->value('id'))))->toBeNull();

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversationA->id])
        ->assertDontSee('Segredo comercial da empresa B');
});

test('an event can only point at a conversation of its own company', function () {
    $this->actingAs($this->adminA);

    expect(fn () => ConversationEvent::query()->create([
        'conversation_id' => $this->conversationB->id,
        'type' => ConversationEventType::Note,
        'body' => 'Forçando',
    ]))->toThrow(QueryException::class);

    expect(fn () => ConversationEvent::query()->create([
        'conversation_id' => $this->conversationA->id,
        'user_id' => $this->adminB->id,
        'type' => ConversationEventType::Note,
        'body' => 'Forçando autor',
    ]))->toThrow(QueryException::class);
});
