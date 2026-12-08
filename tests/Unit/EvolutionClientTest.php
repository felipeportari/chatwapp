<?php

use App\Models\Tenant;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\Exceptions\EvolutionConnectionException;
use App\Services\Evolution\Exceptions\EvolutionLicenseRequiredException;
use App\Services\Evolution\Exceptions\EvolutionRequestException;
use App\Services\Evolution\Exceptions\EvolutionUnauthorizedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->instance = makeInstance($this->tenant);
    $this->client = app(EvolutionClient::class);
});

test('instance management uses the global key, everything else the instance token', function () {
    fakeEvolution();

    $this->client->createInstance('cw-x', 'tok');
    $this->client->connectionState($this->instance);
    $this->client->deleteInstance('cw-x');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/instance/create')
        && $r->header('apikey') === ['global-test-key']
        && $r['instanceName'] === 'cw-x' && $r['token'] === 'tok' && $r['groupsIgnore'] === true
        && $r['integration'] === 'WHATSAPP-BAILEYS');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/instance/connectionState/'.$this->instance->evolution_name)
        && $r->header('apikey') === [$this->instance->token]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/instance/delete/cw-x') && $r->header('apikey') === ['global-test-key']);
});

test('webhook registration uses a single url, no base64 and the subscribed events', function () {
    fakeEvolution();

    $this->client->setWebhook($this->instance, 'http://app.test/webhooks/evolution/abc');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/webhook/set/')
        && $r['webhook']['url'] === 'http://app.test/webhooks/evolution/abc'
        && $r['webhook']['byEvents'] === false
        && $r['webhook']['base64'] === false
        && $r['webhook']['events'] === config('evolution.webhook_events'));
});

test('errors map to dedicated exceptions', function () {
    Http::fake([
        'evolution.test/instance/connectionState/*' => Http::response(['status' => 401, 'error' => 'Unauthorized'], 401),
        'evolution.test/instance/restart/*' => Http::response('{"status":503,"error":"LICENSE_REQUIRED"}', 503),
        'evolution.test/message/sendText/*' => Http::response(['response' => ['message' => ['bad']]], 400),
    ]);

    expect(fn () => $this->client->connectionState($this->instance))->toThrow(EvolutionUnauthorizedException::class);
    expect(fn () => $this->client->restart($this->instance))->toThrow(EvolutionLicenseRequiredException::class);
    expect(fn () => $this->client->sendText($this->instance, '5511', 'oi'))->toThrow(EvolutionRequestException::class, 'bad');
});

test('connection failures become EvolutionConnectionException and sends are not retried', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        throw new ConnectionException('timeout');
    });

    expect(fn () => $this->client->sendText($this->instance, '5511', 'oi'))->toThrow(EvolutionConnectionException::class);
    expect($calls)->toBe(1);
});

test('idempotent calls are retried on server errors', function () {
    Http::fakeSequence('evolution.test/*')
        ->push('oops', 502)
        ->push(['instance' => ['state' => 'open']]);

    expect($this->client->connectionState($this->instance))->toBe('open');
});

test('deleting a missing instance and logging out a disconnected one are not errors', function () {
    Http::fake([
        'evolution.test/instance/delete/*' => Http::response(['status' => 404], 404),
        'evolution.test/instance/logout/*' => Http::response(['response' => ['message' => ['not connected']]], 400),
    ]);

    $this->client->deleteInstance('cw-gone');
    $this->client->logout($this->instance);

    expect(true)->toBeTrue();
});

test('exception messages never contain the instance token', function () {
    Http::fake(['evolution.test/*' => Http::response(['token' => $this->instance->token, 'message' => 'x'], 500)]);

    try {
        $this->client->connectionState($this->instance);
    } catch (EvolutionRequestException $e) {
        expect($e->getMessage())->not->toContain($this->instance->token)
            ->and(json_encode($e->response))->not->toContain($this->instance->token);
    }
});

test('whatsappNumbers answers are normalized to a fixed shape', function () {
    fakeEvolution(['evolution.test/chat/whatsappNumbers/*' => Http::response([
        ['exists' => true, 'jid' => '5511987654321@s.whatsapp.net', 'number' => '1187654321', 'name' => 'Ana', 'lid' => 'lid'],
        ['exists' => 'yes', 'jid' => 123],
        'garbage',
    ])]);

    expect($this->client->whatsappNumbers($this->instance, ['1187654321', 'x', 'y']))->toBe([
        ['jid' => '5511987654321@s.whatsapp.net', 'exists' => true, 'number' => '1187654321', 'name' => 'Ana', 'lid' => 'lid'],
        ['jid' => null, 'exists' => false, 'number' => null, 'name' => null, 'lid' => null],
        ['jid' => null, 'exists' => false, 'number' => null, 'name' => null, 'lid' => null],
    ]);
});
