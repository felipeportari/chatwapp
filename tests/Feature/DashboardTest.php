<?php

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\UserRole;
use App\Filament\Admin\Widgets\MessagesPerDay;
use App\Filament\Admin\Widgets\PlatformStats;
use App\Filament\Admin\Widgets\TenantUsage;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Widgets\AgentVolume;
use App\Filament\App\Widgets\AttendanceStats;
use App\Filament\App\Widgets\ConnectionsStatus;
use App\Filament\App\Widgets\DepartmentVolume;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Department;
use App\Models\Message;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Tenancy\CrossTenant;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->travelTo(CarbonImmutable::parse('2026-12-07 15:00', 'America/Sao_Paulo'));

    $this->tenant = Tenant::factory()->create(['timezone' => 'America/Sao_Paulo']);
    [$this->sales, $this->support] = asTenant($this->tenant, fn () => [
        Department::factory()->create(['name' => 'Vendas']),
        Department::factory()->create(['name' => 'Suporte']),
    ]);
    $this->instance = makeInstance($this->tenant, ['department_id' => $this->sales->id, 'label' => 'Loja'], fn ($f) => $f->connected('5511900000000'));
    $this->admin = makeUser($this->tenant, UserRole::Admin);
    $this->carla = makeUser($this->tenant, UserRole::Agent, ['name' => 'Carla']);
    $this->diego = makeUser($this->tenant, UserRole::Agent, ['name' => 'Diego']);
    asTenant($this->tenant, function () {
        $this->carla->departments()->attach($this->sales->id);
        $this->diego->departments()->attach($this->sales->id);
    });

    $make = function (array $attributes) {
        $contact = Contact::factory()->create();

        return Conversation::factory()->create(['contact_id' => $contact->id, 'instance_id' => $this->instance->id, ...$attributes]);
    };

    asTenant($this->tenant, function () use ($make) {
        $now = now();
        // Waiting in each department.
        $make(['created_at' => $now->copy()->subMinutes(5)]);
        $make(['department_id' => $this->support->id, 'created_at' => $now->copy()->subMinutes(5)]);
        // Carla: one open (answered in 60 s), one closed today (answered in 180 s).
        $make(['status' => ConversationStatus::Open, 'user_id' => $this->carla->id, 'created_at' => $now->copy()->subHour(), 'first_response_at' => $now->copy()->subHour()->addSeconds(60)]);
        $make(['status' => ConversationStatus::Closed, 'user_id' => $this->carla->id, 'created_at' => $now->copy()->subHours(2), 'first_response_at' => $now->copy()->subHours(2)->addSeconds(180), 'closed_at' => $now->copy()->subMinutes(30)]);
        // Diego: started by him (excluded from the first response average), closed yesterday.
        $started = $make(['status' => ConversationStatus::Closed, 'user_id' => $this->diego->id, 'created_at' => $now->copy()->subDay(), 'first_response_at' => $now->copy()->subDay()->addSecond(), 'closed_at' => $now->copy()->subDay()->addHour()]);
        ConversationEvent::query()->create(['conversation_id' => $started->id, 'user_id' => $this->diego->id, 'type' => ConversationEventType::Started]);

        $carlaOpen = Conversation::query()->where('status', 'open')->first();
        Message::factory()->count(3)->create(['conversation_id' => $carlaOpen->id, 'direction' => MessageDirection::Out, 'user_id' => $this->carla->id, 'sent_at' => $now]);
    });
});

test('the company dashboard shows the attendance numbers for the period', function () {
    $this->actingAs($this->admin);

    $this->get(Dashboard::getUrl())->assertOk();

    Livewire::test(AttendanceStats::class, ['pageFilters' => ['period' => 'today']])
        ->assertSeeInOrder(['Aguardando agora', '2', 'Em atendimento', '1', 'Finalizados hoje', '1', 'Novos atendimentos', '4', '1ª resposta média', '2 min']);

    Livewire::test(AttendanceStats::class, ['pageFilters' => ['period' => '7d']])
        ->assertSeeInOrder(['Novos atendimentos', '5', '1ª resposta média', '2 min']); // Diego's started conversation is not averaged
});

test('volume per agent and per department', function () {
    $this->actingAs($this->admin);

    Livewire::test(AgentVolume::class, ['pageFilters' => ['period' => 'today']])
        ->assertViewHas('rows', [['Carla', 1, 3, 120.0]]);

    Livewire::test(AgentVolume::class, ['pageFilters' => ['period' => '7d']])
        ->assertViewHas('rows', [['Carla', 1, 3, 120.0], ['Diego', 1, 0, null]]);

    Livewire::test(DepartmentVolume::class, ['pageFilters' => ['period' => 'today']])
        ->assertViewHas('rows', [['Suporte', 1, 0, 1, null], ['Vendas', 3, 1, 1, 120.0]]);

    Livewire::test(ConnectionsStatus::class)->assertSee('Loja')->assertSee('Conectada');
});

test('a conversation opened at local midnight counts in one day only', function () {
    asTenant($this->tenant, fn () => Conversation::factory()->create([
        'contact_id' => Contact::factory()->create()->id,
        'instance_id' => $this->instance->id,
        'status' => ConversationStatus::Closed,
        'created_at' => CarbonImmutable::parse('2026-12-07 00:00:00', 'America/Sao_Paulo')->utc(),
        'closed_at' => CarbonImmutable::parse('2026-12-07 00:10:00', 'America/Sao_Paulo')->utc(),
    ]));

    $this->actingAs($this->admin);

    $newConversations = fn (string $period) => statValue(Livewire::test(AttendanceStats::class, ['pageFilters' => ['period' => $period]])->html(), 'Novos atendimentos');

    expect($newConversations('today'))->toBe('5')
        ->and($newConversations('yesterday'))->toBe('1'); // only Diego's, from 2026-12-06 15:00
});

test('agents see only their own numbers and no team reports', function () {
    $this->actingAs($this->diego);

    // Diego sees the Vendas queue (1 waiting) and his own conversations (none open, none closed today).
    Livewire::test(AttendanceStats::class, ['pageFilters' => ['period' => 'today']])
        ->assertSeeInOrder(['Aguardando agora', '1', 'Em atendimento', '0', 'Finalizados hoje', '0']);

    expect(AgentVolume::canView())->toBeFalse()
        ->and(DepartmentVolume::canView())->toBeFalse()
        ->and(ConnectionsStatus::canView())->toBeFalse();
});

test('the platform dashboard counts across companies without content', function () {
    Filament::setCurrentPanel('admin');
    $other = Tenant::factory()->create(['name' => 'Outra Empresa', 'status' => 'suspended']);
    makeInstance($other);

    $this->actingAs(PlatformAdmin::factory()->create(), 'platform');

    $this->get(Filament::getPanel('admin')->getUrl())->assertOk();

    // Over HTTP the platform panel middleware opens the cross-tenant context; here we do it the same way.
    CrossTenant::run(function () use ($other) {
        Livewire::test(PlatformStats::class)
            ->assertSeeInOrder(['Empresas ativas', '1', '1 suspensas', 'Conexões conectadas', '1', 'Mensagens hoje', '3']);

        Livewire::test(TenantUsage::class)
            ->assertCanSeeTableRecords([$this->tenant, $other])
            ->assertSee('3 / '.$this->tenant->max_users);

        Livewire::test(MessagesPerDay::class)->assertOk();
    });
});

function statValue(string $html, string $label): ?string
{
    $pattern = '/stat-label">\s*'.preg_quote($label, '/').'\s*<\/span>.*?stat-value">\s*(.*?)\s*<\/div>/s';

    return preg_match($pattern, $html, $match) ? $match[1] : null;
}
