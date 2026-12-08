<?php

use App\Enums\UserRole;
use App\Filament\Admin\Widgets\TenantUsage;
use App\Filament\App\Pages\Inbox;
use App\Http\Middleware\ForbidCrossTenantAccess;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Tenancy\CrossTenant;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/*
 * Livewire re-runs a panel's persistent middleware on its own update endpoint,
 * before handling the component and outside of $next(). Livewire::test() skips
 * that endpoint, so these tests post to it the way the browser does.
 */

beforeEach(function () {
    Filament::setCurrentPanel('admin');

    $this->acme = Tenant::factory()->create(['name' => 'Acme']);
    $this->bella = Tenant::factory()->create(['name' => 'Bella']);
    $this->ana = makeUser($this->acme, UserRole::Admin);
    makeUser($this->bella, UserRole::Admin);
    makeUser($this->bella, UserRole::Agent);

    $this->actingAs(PlatformAdmin::factory()->create(), 'platform');
});

/**
 * The update payload that lazily loads a platform dashboard widget, as the browser sends it.
 *
 * @return array<string, mixed>
 */
function platformWidgetLoad(TestCase $test, string $widget): array
{
    $html = $test->get(Filament::getPanel('admin')->getUrl())->assertOk()->getContent();

    $found = preg_match(
        '/wire:snapshot="([^"]+)"[^>]*wire:name="'.preg_quote($widget, '/').'"[^>]*__lazyLoad\(&#039;([^&]+)&#039;\)/',
        $html,
        $match,
    );
    expect($found)->toBe(1, "lazy placeholder for {$widget} not found");

    return [
        'snapshot' => html_entity_decode($match[1], ENT_QUOTES),
        'updates' => [],
        'calls' => [['method' => '__lazyLoad', 'params' => [$match[2]], 'metadata' => []]],
    ];
}

/**
 * @param  list<array<string, mixed>>  $components
 */
function livewireUpdate(TestCase $test, array $components): TestResponse
{
    return $test->withHeaders(['X-Livewire' => 'true'])
        ->postJson(app('livewire')->getUpdateUri(), ['components' => $components]);
}

test('lazily loaded platform widgets count every company', function () {
    $html = livewireUpdate($this, [platformWidgetLoad($this, TenantUsage::class)])
        ->assertOk()
        ->json('components.0.effects.html');

    expect($html)->toContain('Bella')
        ->toContain('2 / '.$this->bella->max_users)
        ->toContain('1 / '.$this->acme->max_users);
});

test('a company session in the same browser does not narrow the platform numbers', function () {
    $this->actingAs($this->ana, 'web');

    $html = livewireUpdate($this, [platformWidgetLoad($this, TenantUsage::class)])
        ->assertOk()
        ->json('components.0.effects.html');

    expect($html)->toContain('2 / '.$this->bella->max_users);
});

test('company components in the same update request never inherit the platform crossing', function () {
    asTenant($this->bella, function () {
        $contact = Contact::factory()->create(['push_name' => 'Paciente Sigilosa Bella']);
        Conversation::factory()->create(['contact_id' => $contact->id, 'instance_id' => makeInstance($this->bella)->id]);
    });
    asTenant($this->acme, function () {
        $contact = Contact::factory()->create(['push_name' => 'Cliente Acme Aguardando']);
        Conversation::factory()->create(['contact_id' => $contact->id, 'instance_id' => makeInstance($this->acme)->id]);
    });

    $this->actingAs($this->ana, 'web');
    $widget = platformWidgetLoad($this, TenantUsage::class);

    Filament::setCurrentPanel('app');
    $inbox = $this->get(Inbox::getUrl())->assertOk()->getContent();
    $found = preg_match('/wire:snapshot="([^"]+)"[^>]*wire:name="([^"]*conversation-list[^"]*)"/i', $inbox, $match);
    expect($found)->toBe(1, 'conversation list snapshot not found');

    $list = [
        'snapshot' => html_entity_decode($match[1], ENT_QUOTES),
        'updates' => [],
        'calls' => [['method' => 'setTab', 'params' => ['queue'], 'metadata' => []]],
    ];

    // On its own, the company list stays inside the company.
    $alone = livewireUpdate($this, [$list])->assertOk()->json('components.0.effects.html');
    expect($alone)->toContain('Cliente Acme Aguardando')->not->toContain('Paciente Sigilosa Bella');

    // A hand-made request with the platform widget first, then the company list:
    // Filament refuses components of two panels in one request.
    livewireUpdate($this, [$widget, $list])
        ->assertNotFound()
        ->assertDontSee('Paciente Sigilosa Bella');
});

test('the company panel closes a crossing left open earlier in the request', function () {
    $context = app(TenantContext::class);
    CrossTenant::openForRestOfRequest();
    expect($context->isCrossTenant())->toBeTrue();

    $crossingInside = null;
    app(ForbidCrossTenantAccess::class)->handle(Request::create('/app'), function () use ($context, &$crossingInside) {
        $crossingInside = $context->isCrossTenant();

        return response('ok');
    });

    expect($crossingInside)->toBeFalse()
        // Runs first on every company page and again on each of its Livewire updates.
        ->and(Filament::getPanel('app')->getAuthMiddleware()[0])->toBe(ForbidCrossTenantAccess::class)
        ->and(Livewire::getPersistentMiddleware())->toContain(ForbidCrossTenantAccess::class);
});
