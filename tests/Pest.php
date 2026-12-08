<?php

use App\Enums\UserRole;
use App\Models\Instance;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Isolation', 'Unit');

/**
 * Run a callback as the given tenant (explicit context), like jobs do.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function asTenant(Tenant|int $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant instanceof Tenant ? $tenant->id : $tenant, $callback);
}

function makeUser(Tenant $tenant, UserRole $role = UserRole::Agent, array $attributes = []): User
{
    return asTenant($tenant, fn () => User::factory()->create(['role' => $role, ...$attributes]));
}

/**
 * Loads tests/Fixtures/evolution/{name}.json with {{instance}} and {{token}} filled in.
 *
 * @param  array<string, mixed>  $replace  dot-notation overrides
 * @return array<string, mixed>
 */
function evolutionFixture(string $name, Instance $instance, array $replace = []): array
{
    $json = file_get_contents(__DIR__."/Fixtures/evolution/{$name}.json");
    $json = str_replace(['{{instance}}', '{{token}}'], [$instance->evolution_name, $instance->webhook_token], $json);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    foreach ($replace as $key => $value) {
        data_set($payload, $key, $value);
    }

    return $payload;
}

function makeInstance(Tenant $tenant, array $attributes = [], ?Closure $factory = null): Instance
{
    return asTenant($tenant, function () use ($attributes, $factory) {
        $f = Instance::factory();

        return ($factory ? $factory($f) : $f)->create($attributes);
    });
}

/**
 * Fake Evolution with sensible defaults; extra stubs take precedence.
 *
 * @param  array<string, mixed>  $stubs
 */
function fakeEvolution(array $stubs = []): void
{
    Http::preventStrayRequests();
    // Same keys in $stubs override the defaults below.
    Http::fake(array_merge([
        'evolution.test/instance/create' => Http::response(['instance' => ['status' => 'close'], 'hash' => 'x']),
        'evolution.test/webhook/set/*' => Http::response(['enabled' => true]),
        'evolution.test/settings/set/*' => Http::response(['groupsIgnore' => true]),
        'evolution.test/instance/connect/*' => Http::response(['pairingCode' => null, 'code' => '2@abc', 'base64' => 'data:image/png;base64,QR', 'count' => 1]),
        'evolution.test/instance/connectionState/*' => Http::response(['instance' => ['state' => 'close']]),
        'evolution.test/instance/logout/*' => Http::response(['status' => 'SUCCESS']),
        'evolution.test/instance/delete/*' => Http::response(['status' => 'SUCCESS']),
        'evolution.test/instance/restart/*' => Http::response(['instance' => ['state' => 'connecting']]),
    ], $stubs));
}

function postWebhook(Instance $instance, array $payload, ?string $token = null): TestResponse
{
    return test()->postJson('/webhooks/evolution/'.($token ?? $instance->webhook_token), $payload);
}

/**
 * Posts a fixture for the instance (processed synchronously in tests).
 *
 * @param  array<string, mixed>  $replace
 */
function receive(Instance $instance, string $fixture, array $replace = []): TestResponse
{
    return postWebhook($instance, evolutionFixture($fixture, $instance, $replace))->assertOk();
}
