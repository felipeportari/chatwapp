<?php

use App\Enums\ConversationStatus;
use App\Enums\UserRole;
use App\Filament\App\Pages\Settings;
use App\Filament\App\Resources\Contacts\Pages\ManageContacts;
use App\Filament\App\Resources\Departments\Pages\ManageDepartments;
use App\Filament\App\Resources\QuickReplies\Pages\ManageQuickReplies;
use App\Filament\App\Resources\Tags\Pages\ManageTags;
use App\Jobs\SendMessage;
use App\Livewire\Inbox\ContactPanel;
use App\Livewire\Inbox\ConversationList;
use App\Livewire\Inbox\ConversationThread;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Instance;
use App\Models\QuickReply;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Tenant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Queue::fake([SendMessage::class]);

    $this->tenant = Tenant::factory()->create();
    $this->department = asTenant($this->tenant, fn () => Department::factory()->create(['name' => 'Vendas']));
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->department->id], fn ($f) => $f->connected('5511900000000'));
    $this->admin = makeUser($this->tenant, UserRole::Admin, ['name' => 'Ana']);
    $this->supervisor = makeUser($this->tenant, UserRole::Supervisor);
    $this->agent = makeUser($this->tenant, UserRole::Agent, ['name' => 'Carla']);
    asTenant($this->tenant, fn () => $this->agent->departments()->attach($this->department->id));

    asTenant($this->tenant, function () {
        $this->contact = Contact::factory()->create(['name' => 'Maria', 'phone' => '5511912345678', 'jid' => '5511912345678@s.whatsapp.net']);
        $this->conversation = Conversation::factory()->open($this->agent->id)->create(['contact_id' => $this->contact->id, 'instance_id' => $this->instance->id]);
    });
});

test('admins and supervisors manage quick replies; agents only use them', function () {
    $this->actingAs($this->supervisor);

    Livewire::test(ManageQuickReplies::class)
        ->callAction('create', ['shortcut' => '/Boas-Vindas', 'body' => 'Olá, {{nome}}!'])
        ->assertHasNoFormErrors();

    expect(asTenant($this->tenant, fn () => QuickReply::query()->sole()->shortcut))->toBe('boas-vindas');

    Livewire::test(ManageQuickReplies::class)
        ->callAction('create', ['shortcut' => 'BOAS-VINDAS', 'body' => 'Outra'])
        ->assertHasFormErrors(['shortcut']);

    Livewire::test(ManageQuickReplies::class)
        ->callAction('create', ['shortcut' => 'com espaço', 'body' => 'x'])
        ->assertHasFormErrors(['shortcut']);

    $this->actingAs($this->agent);
    $this->get(ManageQuickReplies::getUrl())->assertForbidden();
});

test('the composer offers quick replies with the variables filled in', function () {
    asTenant($this->tenant, fn () => QuickReply::query()->create(['shortcut' => 'ola', 'body' => 'Olá, {{nome}}! Sou {{atendente}} ({{protocolo}}).']));
    $this->actingAs($this->agent);

    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->assertViewHas('quickReplies', [['shortcut' => 'ola', 'body' => "Olá, Maria! Sou Carla ({$this->conversation->protocol})."]]);

    // Someone who cannot write in the conversation gets none.
    $this->actingAs($this->admin);
    Livewire::test(ConversationThread::class, ['conversationId' => $this->conversation->id])
        ->assertViewHas('quickReplies', []);
});

test('tags are managed by admins and supervisors and applied to contacts in the chat screen', function () {
    $this->actingAs($this->admin);

    Livewire::test(ManageTags::class)
        ->callAction('create', ['name' => 'VIP', 'color' => 'warning'])
        ->assertHasNoFormErrors()
        ->callAction('create', ['name' => 'VIP', 'color' => 'gray'])
        ->assertHasFormErrors(['name']);

    $vip = asTenant($this->tenant, fn () => Tag::query()->sole());

    $this->actingAs($this->agent);
    $this->get(ManageTags::getUrl())->assertForbidden();

    Livewire::test(ContactPanel::class, ['conversationId' => $this->conversation->id])
        ->set('tagIds', [$vip->id])
        ->call('saveContact')
        ->assertHasNoErrors();

    expect(asTenant($this->tenant, fn () => $this->contact->tags()->pluck('tags.id')->all()))->toBe([$vip->id]);

    Livewire::test(ContactPanel::class, ['conversationId' => $this->conversation->id])
        ->assertSet('tagIds', [$vip->id])
        ->set('tagIds', [])
        ->call('saveContact');

    expect(asTenant($this->tenant, fn () => $this->contact->tags()->count()))->toBe(0);
});

test('the conversation list filters by tag', function () {
    [$vip, $other] = asTenant($this->tenant, function () {
        $vip = Tag::query()->create(['name' => 'VIP']);
        $this->contact->tags()->attach($vip->id);
        $otherContact = Contact::factory()->create(['name' => 'Pedro Sem Etiqueta']);
        $other = Conversation::factory()->open($this->agent->id)->create(['contact_id' => $otherContact->id, 'instance_id' => $this->instance->id]);

        return [$vip, $other];
    });

    $this->actingAs($this->agent);

    Livewire::test(ConversationList::class)
        ->assertSee('Pedro Sem Etiqueta')
        ->set('tagId', $vip->id)
        ->assertSee('Maria')
        ->assertDontSee('Pedro Sem Etiqueta');
});

test('every user sees the address book, edits contacts and opens a conversation they may read', function () {
    $vip = asTenant($this->tenant, fn () => Tag::query()->create(['name' => 'VIP']));
    $this->actingAs($this->agent);

    Livewire::test(ManageContacts::class)
        ->assertCanSeeTableRecords([$this->contact])
        ->searchTable('91234-5678')
        ->assertCanSeeTableRecords([$this->contact])
        ->assertActionVisible(TestAction::make('open')->table($this->contact))
        ->callAction(TestAction::make('edit')->table($this->contact), ['name' => 'Maria Souza', 'notes' => 'Cliente antiga', 'tags' => [$vip->id]])
        ->assertHasNoFormErrors();

    $contact = asTenant($this->tenant, fn () => $this->contact->fresh('tags'));
    expect($contact->name)->toBe('Maria Souza')
        ->and($contact->notes)->toBe('Cliente antiga')
        ->and($contact->tags->pluck('id')->all())->toBe([$vip->id]);

    // A contact whose conversation the agent may not read: listed, but no way into the chat.
    $stranger = asTenant($this->tenant, function () {
        $contact = Contact::factory()->create(['name' => 'Cliente de Outro Setor']);
        $otherDepartment = Department::factory()->create();
        $otherInstance = Instance::factory()->create(['department_id' => $otherDepartment->id]);
        Conversation::factory()->create(['contact_id' => $contact->id, 'instance_id' => $otherInstance->id]);

        return $contact;
    });

    Livewire::test(ManageContacts::class)
        ->assertCanSeeTableRecords([$stranger])
        ->assertActionHidden(TestAction::make('open')->table($stranger));
});

test('only admins change the company settings', function () {
    $this->actingAs($this->agent);
    $this->get(Settings::getUrl())->assertForbidden();

    $this->actingAs($this->admin);

    Livewire::test(Settings::class)
        ->assertSet('data.business_hours.days.1.from', '08:00')
        ->fillForm([
            'timezone' => 'America/Manaus',
            'signature_enabled' => true,
            'business_hours.enabled' => true,
            'business_hours.days.6.open' => true,
            'business_hours.days.6.from' => '09:00',
            'business_hours.days.6.to' => '13:00',
            'greeting_enabled' => true,
            'greeting_message' => 'Olá, {{nome}}!',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $settings = asTenant($this->tenant, fn () => Setting::current());
    expect($this->tenant->fresh()->timezone)->toBe('America/Manaus')
        ->and($settings->signature_enabled)->toBeTrue()
        ->and($settings->greeting_message)->toBe('Olá, {{nome}}!')
        ->and($settings->business_hours['enabled'])->toBeTrue()
        ->and($settings->business_hours['days']['6'])->toEqual(['open' => true, 'from' => '09:00', 'to' => '13:00'])
        ->and($settings->business_hours['days']['7']['open'])->toBeFalse();

    // Turning a message off keeps its text for later.
    Livewire::test(Settings::class)
        ->fillForm(['greeting_enabled' => false])
        ->call('save');

    $settings = asTenant($this->tenant, fn () => Setting::current());
    expect($settings->greeting_enabled)->toBeFalse()->and($settings->greeting_message)->toBe('Olá, {{nome}}!');
});

test('settings validate closing after opening and require the text of enabled messages', function () {
    $this->actingAs($this->admin);

    Livewire::test(Settings::class)
        ->fillForm([
            'business_hours.enabled' => true,
            'business_hours.days.1.from' => '18:00',
            'business_hours.days.1.to' => '08:00',
            'away_enabled' => true,
            'away_message' => '',
        ])
        ->call('save')
        ->assertHasFormErrors(['business_hours.days.1.to', 'away_message']);
});

test('a department in use cannot be deleted', function () {
    $empty = asTenant($this->tenant, fn () => Department::factory()->create(['name' => 'Vazio']));
    $this->actingAs($this->admin);

    Livewire::test(ManageDepartments::class)
        ->callAction(TestAction::make('delete')->table($this->department))
        ->assertNotified('Não foi possível excluir o setor');

    expect(asTenant($this->tenant, fn () => Department::query()->whereKey($this->department->id)->exists()))->toBeTrue();

    Livewire::test(ManageDepartments::class)
        ->callAction(TestAction::make('delete')->table($empty));

    expect(asTenant($this->tenant, fn () => Department::query()->whereKey($empty->id)->exists()))->toBeFalse();
});

test('a department whose conversations moved away but whose history remains is kept', function () {
    $other = asTenant($this->tenant, fn () => Department::factory()->create(['name' => 'Suporte']));
    asTenant($this->tenant, fn () => $this->conversation->forceFill(['department_id' => $other->id, 'status' => ConversationStatus::Closed])->save());
    $this->actingAs($this->admin);

    Livewire::test(ManageDepartments::class)
        ->callAction(TestAction::make('delete')->table($other))
        ->assertNotified('Não foi possível excluir o setor');
});
