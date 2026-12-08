<?php

use App\Enums\ConversationStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Instance;
use App\Models\Message;
use App\Models\PlatformAdmin;
use App\Models\QuickReply;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CrossTenant;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoTenantsSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Http::preventStrayRequests());

test('the demo seed creates the platform admin and two complete companies', function () {
    $this->seed(DatabaseSeeder::class);

    expect(PlatformAdmin::query()->where('email', 'admin@chatwapp.local')->exists())->toBeTrue();

    $acme = Tenant::query()->where('name', 'Acme Materiais de Construção')->sole();
    $bella = Tenant::query()->where('name', 'Bella Clínica Odontológica')->sole();

    asTenant($acme, function () {
        expect(User::query()->count())->toBe(4)
            ->and(Tag::query()->count())->toBe(3)
            ->and(QuickReply::query()->count())->toBe(4)
            ->and(Conversation::query()->where('status', ConversationStatus::Pending)->count())->toBe(2)
            ->and(Conversation::query()->where('status', ConversationStatus::Open)->count())->toBe(2)
            ->and(Conversation::query()->where('status', ConversationStatus::Closed)->count())->toBe(2)
            ->and(Instance::query()->sole()->last_error)->toBe(DemoTenantsSeeder::DEMO_CONNECTION_NOTE);
    });

    asTenant($bella, fn () => expect(Conversation::query()->count())->toBe(3)
        ->and(Contact::query()->whereHas('tags')->count())->toBe(3));
});

test('demo data stays inside each company and keeps report invariants', function () {
    $this->seed(DatabaseSeeder::class);

    CrossTenant::run(function () {
        foreach (Conversation::query()->with(['contact', 'instance', 'department', 'user'])->get() as $conversation) {
            expect($conversation->contact->tenant_id)->toBe($conversation->tenant_id)
                ->and($conversation->instance->tenant_id)->toBe($conversation->tenant_id)
                ->and($conversation->department->tenant_id)->toBe($conversation->tenant_id);

            if ($conversation->user) {
                expect($conversation->user->tenant_id)->toBe($conversation->tenant_id);
            }

            if ($conversation->first_response_at) {
                expect($conversation->first_response_at->gte($conversation->created_at))->toBeTrue();
            }
        }

        $messages = Message::query()->with('conversation')->get();
        expect($messages)->not->toBeEmpty();
        $messages->each(fn (Message $message) => expect($message->tenant_id)->toBe($message->conversation->tenant_id));

        // Protocols are numbered per company.
        expect(Conversation::query()->pluck('protocol')->unique()->count())->toBeLessThan(Conversation::query()->count());
    });
});

test('seeding again adds nothing', function () {
    $this->seed(DatabaseSeeder::class);
    $counts = fn () => CrossTenant::run(fn () => [Tenant::query()->count(), User::query()->count(), Conversation::query()->count(), Message::query()->count(), Tag::query()->count(), QuickReply::query()->count()]);
    $before = $counts();

    $this->seed(DatabaseSeeder::class);

    expect($counts())->toBe($before);
});

test('the demo seed refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    // Called directly: in production `db:seed` would first ask for confirmation.
    (new DatabaseSeeder)->setContainer(app())->__invoke();

    expect(Tenant::query()->count())->toBe(0)
        ->and(PlatformAdmin::query()->count())->toBe(0);
});

test('platform admins are created from the console with an asked password', function () {
    $this->artisan('platform:create-admin', ['--name' => 'Operação', '--email' => 'ops@chatwapp.test'])
        ->expectsQuestion('Senha (mínimo 12 caracteres)', 'uma-senha-bem-longa')
        ->expectsQuestion('Confirme a senha', 'uma-senha-bem-longa')
        ->assertSuccessful();

    $admin = PlatformAdmin::query()->where('email', 'ops@chatwapp.test')->sole();
    expect(Hash::check('uma-senha-bem-longa', $admin->password))->toBeTrue();
});

test('the admin command refuses weak, mismatched or repeated credentials', function (string $password, string $confirmation) {
    PlatformAdmin::factory()->create(['email' => 'taken@chatwapp.test']);

    $this->artisan('platform:create-admin', ['--name' => 'Outra', '--email' => 'new@chatwapp.test'])
        ->expectsQuestion('Senha (mínimo 12 caracteres)', $password)
        ->expectsQuestion('Confirme a senha', $confirmation)
        ->assertFailed();

    $this->artisan('platform:create-admin', ['--name' => 'Outra', '--email' => 'taken@chatwapp.test'])
        ->expectsQuestion('Senha (mínimo 12 caracteres)', 'uma-senha-bem-longa')
        ->expectsQuestion('Confirme a senha', 'uma-senha-bem-longa')
        ->assertFailed();

    expect(PlatformAdmin::query()->count())->toBe(1);
})->with([
    'short' => ['curta', 'curta'],
    'mismatch' => ['uma-senha-bem-longa', 'outra-senha-bem-longa'],
]);
