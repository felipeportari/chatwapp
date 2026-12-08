<?php

use App\Enums\UserRole;
use App\Filament\App\Pages\Inbox;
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
use App\Tenancy\CrossTenant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Queue::fake([SendMessage::class]);

    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();
    $this->adminA = makeUser($this->tenantA, UserRole::Admin);
    $this->adminB = makeUser($this->tenantB, UserRole::Admin);

    $deptA = asTenant($this->tenantA, fn () => Department::factory()->create());
    $this->instanceA = makeInstance($this->tenantA, ['department_id' => $deptA->id], fn ($f) => $f->connected('5511900000001'));
    $this->instanceB = makeInstance($this->tenantB, [], fn ($f) => $f->connected('5511900000002'));

    asTenant($this->tenantA, function () {
        $contact = Contact::factory()->create(['push_name' => 'Cliente Secreto A', 'phone' => '5511977776666', 'jid' => '5511977776666@s.whatsapp.net']);
        $this->conversationA = Conversation::factory()->open($this->adminA->id)->create(['contact_id' => $contact->id, 'instance_id' => $this->instanceA->id]);
        $this->messageA = Message::factory()->create(['conversation_id' => $this->conversationA->id, 'body' => 'Dado sigiloso da empresa A', 'wa_message_id' => '3EB0SECRET']);
    });

    $this->actingAs($this->adminB);
});

test('company B cannot open company A conversation in any column', function () {
    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversationA->id])->assertNotFound();
    Livewire::test(ContactPanel::class, ['conversationId' => $this->conversationA->id])->assertNotFound();
});

test('a foreign conversation id in the URL or in the open event is dropped', function () {
    $this->get(Inbox::getUrl(['c' => $this->conversationA->id]))->assertOk()->assertDontSee('Cliente Secreto A');

    Livewire::withQueryParams(['c' => $this->conversationA->id])
        ->test(Inbox::class)
        ->assertSet('conversationId', null)
        ->dispatch('open-conversation', id: $this->conversationA->id)
        ->assertSet('conversationId', null);
});

test('company B list never shows company A conversations, whatever the search', function (string $tab, string $search) {
    Livewire::test(ConversationList::class)
        ->call('setTab', $tab)
        ->set('search', $search)
        ->assertDontSee('Cliente Secreto A')
        ->assertDontSee('Dado sigiloso');
})->with(['mine', 'queue', 'active', 'closed'])->with(['', 'Secreto', '977776666']);

test('company B filters cannot point at company A connections or departments', function () {
    Livewire::test(ConversationList::class)
        ->call('setTab', 'active')
        ->set('instanceId', $this->instanceA->id)
        ->assertDontSee('Cliente Secreto A')
        ->assertViewHas('instances', fn ($instances) => ! $instances->has($this->instanceA->id));
});

test('company B cannot quote, resend or send into company A records', function () {
    $contactB = asTenant($this->tenantB, fn () => Contact::factory()->create());
    $conversationB = asTenant($this->tenantB, fn () => Conversation::factory()->open($this->adminB->id)->create(['contact_id' => $contactB->id, 'instance_id' => $this->instanceB->id]));

    Livewire::test(ConversationThread::class, ['conversationId' => $conversationB->id])
        ->call('replyTo', $this->messageA->id)
        ->assertSet('replyToId', null)
        ->call('retry', $this->messageA->id)
        ->assertNotified('Esta mensagem não pode ser reenviada.')
        ->set('body', 'oi')
        ->call('send');

    $sent = asTenant($this->tenantB, fn () => Message::sole());
    expect($sent->quoted_message_id)->toBeNull()
        ->and($sent->conversation_id)->toBe($conversationB->id)
        ->and(asTenant($this->tenantA, fn () => Message::count()))->toBe(1);
});

test('new conversation cannot use another company connection', function () {
    fakeEvolution();

    Livewire::test(Inbox::class)
        ->callAction(TestAction::make('newConversation'), ['instance_id' => $this->instanceA->id, 'phone' => '11912345678'])
        ->assertHasActionErrors(['instance_id']);

    expect(CrossTenant::run(fn () => Conversation::count()))->toBe(1);
    Http::assertNothingSent();
});

test('settings are one row per company', function () {
    $a = asTenant($this->tenantA, fn () => tap(Setting::current())->update(['signature_enabled' => true]));
    $b = asTenant($this->tenantB, fn () => Setting::current());

    expect($a->id)->not->toBe($b->id)
        ->and($b->signature_enabled)->toBeFalse()
        ->and($b->tenant_id)->toBe($this->tenantB->id);
});
