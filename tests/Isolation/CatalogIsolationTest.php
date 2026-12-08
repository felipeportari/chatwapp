<?php

use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Filament\App\Pages\Settings;
use App\Filament\App\Resources\Contacts\Pages\ManageContacts;
use App\Filament\App\Resources\QuickReplies\Pages\ManageQuickReplies;
use App\Filament\App\Resources\Tags\Pages\ManageTags;
use App\Filament\App\Widgets\AgentVolume;
use App\Filament\App\Widgets\AttendanceStats;
use App\Filament\App\Widgets\ConnectionsStatus;
use App\Filament\App\Widgets\DepartmentVolume;
use App\Jobs\SendMessage;
use App\Livewire\Inbox\ContactPanel;
use App\Livewire\Inbox\ConversationList;
use App\Livewire\Inbox\ConversationThread;
use App\Models\Contact;
use App\Models\ContactTag;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\QuickReply;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Tenant;
use App\Services\Conversations\ConversationWorkflow;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Queue::fake([SendMessage::class]);

    $this->tenantA = Tenant::factory()->create(['timezone' => 'America/Sao_Paulo']);
    $this->tenantB = Tenant::factory()->create(['timezone' => 'America/Manaus']);
    $this->adminA = makeUser($this->tenantA, UserRole::Admin, ['name' => 'Admin A']);
    $this->adminB = makeUser($this->tenantB, UserRole::Admin, ['name' => 'Admin B']);

    $deptA = asTenant($this->tenantA, fn () => Department::factory()->create(['name' => 'Setor A']));
    $deptB = asTenant($this->tenantB, fn () => Department::factory()->create(['name' => 'Setor B Secreto']));
    $this->instanceA = makeInstance($this->tenantA, ['department_id' => $deptA->id, 'label' => 'Conexão A'], fn ($f) => $f->connected('5511900000001'));
    $this->instanceB = makeInstance($this->tenantB, ['department_id' => $deptB->id, 'label' => 'Conexão B Secreta'], fn ($f) => $f->connected('5511900000002'));

    [$this->contactA, $this->conversationA] = asTenant($this->tenantA, function () {
        $contact = Contact::factory()->create(['name' => 'Cliente A', 'phone' => '5511977776666']);

        return [$contact, Conversation::factory()->open($this->adminA->id)->create(['contact_id' => $contact->id, 'instance_id' => $this->instanceA->id])];
    });

    [$this->contactB, $this->tagB] = asTenant($this->tenantB, function () {
        // Same customer number and same names in the other company.
        $contact = Contact::factory()->create(['name' => 'Cliente B Secreto', 'phone' => '5511977776666']);
        Conversation::factory()->create(['contact_id' => $contact->id, 'instance_id' => $this->instanceB->id]);
        Conversation::factory()->closed()->count(2)->create(['contact_id' => $contact->id, 'instance_id' => $this->instanceB->id]);
        $tag = Tag::query()->create(['name' => 'Etiqueta B Secreta', 'color' => 'danger']);
        $contact->tags()->attach($tag->id);
        QuickReply::query()->create(['shortcut' => 'ola', 'body' => 'Resposta secreta da empresa B']);

        return [$contact, $tag];
    });

    $this->actingAs($this->adminA);
});

test('quick replies of another company are never offered nor listed, and shortcuts are per company', function () {
    asTenant($this->tenantA, fn () => QuickReply::query()->create(['shortcut' => 'ola', 'body' => 'Resposta da A']));

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversationA->id])
        ->assertViewHas('quickReplies', [['shortcut' => 'ola', 'body' => 'Resposta da A']]);

    Livewire::test(ManageQuickReplies::class)
        ->assertSee('Resposta da A')
        ->assertDontSee('Resposta secreta da empresa B');
});

test('tags of another company are not listed, offered or attachable', function () {
    Livewire::test(ManageTags::class)->assertDontSee('Etiqueta B Secreta');

    Livewire::test(ContactPanel::class, ['conversationId' => $this->conversationA->id])
        ->assertDontSee('Etiqueta B Secreta')
        ->set('tagIds', [$this->tagB->id])
        ->call('saveContact')
        ->assertHasNoErrors();

    expect(asTenant($this->tenantA, fn () => $this->contactA->tags()->count()))->toBe(0);

    // The relationship query goes through the tenant scope: the foreign id is dropped on save.
    Livewire::test(ManageContacts::class)
        ->callAction(TestAction::make('edit')->table($this->contactA), ['tags' => [$this->tagB->id]]);

    expect(asTenant($this->tenantA, fn () => $this->contactA->tags()->count()))->toBe(0);
});

test('the database refuses a tag link across companies', function () {
    expect(fn () => ContactTag::query()->create(['contact_id' => $this->contactA->id, 'tag_id' => $this->tagB->id]))
        ->toThrow(QueryException::class);
});

test('filtering the list by another company tag shows nothing', function () {
    Livewire::test(ConversationList::class)
        ->assertSee('Cliente A')
        ->set('tagId', $this->tagB->id)
        ->assertDontSee('Cliente A')
        ->assertDontSee('Cliente B Secreto');
});

test('the address book lists only the company contacts', function () {
    Livewire::test(ManageContacts::class)
        ->assertCanSeeTableRecords([$this->contactA])
        ->assertCanNotSeeTableRecords([$this->contactB])
        ->searchTable('77776666')
        ->assertCanSeeTableRecords([$this->contactA])
        ->assertCanNotSeeTableRecords([$this->contactB]);
});

test('dashboard numbers never include another company', function () {
    Livewire::test(AttendanceStats::class, ['pageFilters' => ['period' => 'today']])
        ->assertSeeInOrder(['Aguardando agora', '0', 'Em atendimento', '1', 'Finalizados hoje', '0', 'Novos atendimentos', '1']);

    Livewire::test(DepartmentVolume::class, ['pageFilters' => ['period' => 'today']])
        ->assertViewHas('rows', [['Setor A', 1, 0, 0, null]])
        ->assertDontSee('Setor B Secreto');

    Livewire::test(AgentVolume::class, ['pageFilters' => ['period' => 'today']])->assertDontSee('Admin B');

    Livewire::test(ConnectionsStatus::class)
        ->assertSee('Conexão A')
        ->assertDontSee('Conexão B Secreta');
});

test('saving settings touches only the own company', function () {
    asTenant($this->tenantB, fn () => Setting::current()->forceFill(['greeting_enabled' => true, 'greeting_message' => 'B'])->save());

    Livewire::test(Settings::class)
        ->fillForm(['timezone' => 'America/Recife', 'greeting_enabled' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->tenantA->fresh()->timezone)->toBe('America/Recife')
        ->and($this->tenantB->fresh()->timezone)->toBe('America/Manaus')
        ->and(asTenant($this->tenantB, fn () => Setting::current()->greeting_enabled))->toBeTrue();
});

test('automatic messages use the settings and data of the conversation company', function () {
    asTenant($this->tenantB, fn () => Setting::current()->forceFill(['closing_enabled' => true, 'closing_message' => 'Mensagem da B para {{nome}}'])->save());
    asTenant($this->tenantA, fn () => Setting::current()->forceFill(['closing_enabled' => true, 'closing_message' => 'Tchau {{nome}}, de {{atendente}}'])->save());

    app(ConversationWorkflow::class)->close($this->conversationA, $this->adminA);

    $sent = asTenant($this->tenantA, fn () => Message::query()->where('automated', true)->pluck('body')->all());
    expect($sent)->toBe(['Tchau Cliente A, de Admin A'])
        ->and(asTenant($this->tenantB, fn () => Message::query()->where('automated', true)->count()))->toBe(0)
        ->and(asTenant($this->tenantA, fn () => $this->conversationA->fresh()->status))->toBe(ConversationStatus::Closed);
});
