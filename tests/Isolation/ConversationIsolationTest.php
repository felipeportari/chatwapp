<?php

use App\Enums\UserRole;
use App\Events\ConversationUpdated;
use App\Events\MessageUpdated;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Conversations\ConversationVisibility;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Runs the registered channel callbacks the way /broadcasting/auth does.
 * (Tests use the null broadcaster, which never authorizes anything itself.)
 */
function channelAllows(User $user, string $channel): bool
{
    $broadcaster = new class extends Broadcaster
    {
        public function auth($request)
        {
            return $this->verifyUserCanAccessChannel($request, $request->input('channel_name'));
        }

        public function validAuthenticationResponse($request, $result)
        {
            return $result;
        }

        public function broadcast(array $channels, $event, array $payload = []) {}
    };

    foreach (Broadcast::driver()->getChannels() as $pattern => $callback) {
        $broadcaster->channel($pattern, $callback, ['guards' => ['web']]);
    }

    test()->actingAs($user, 'web');
    $request = Request::create('/broadcasting/auth', 'POST', ['channel_name' => $channel]);
    $request->setUserResolver(fn () => $user);

    try {
        return (bool) $broadcaster->auth($request);
    } catch (AccessDeniedHttpException) {
        return false;
    }
}

beforeEach(function () {
    Storage::fake('local');

    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();

    [$this->deptA1, $this->deptA2] = asTenant($this->tenantA, fn () => [
        Department::factory()->create(['name' => 'Vendas']),
        Department::factory()->create(['name' => 'Suporte']),
    ]);

    $this->adminA = makeUser($this->tenantA, UserRole::Admin);
    $this->agentA = makeUser($this->tenantA, UserRole::Agent);
    $this->agentA2 = makeUser($this->tenantA, UserRole::Agent);
    $this->supervisorA = makeUser($this->tenantA, UserRole::Supervisor);
    $this->adminB = makeUser($this->tenantB, UserRole::Admin);

    asTenant($this->tenantA, function () {
        $this->agentA->departments()->attach($this->deptA1->id);
        $this->agentA2->departments()->attach($this->deptA2->id);
        $this->supervisorA->departments()->attach($this->deptA1->id);
    });

    $instance = makeInstance($this->tenantA, ['department_id' => $this->deptA1->id]);

    // Waiting queue of Vendas, and one assigned to agentA2 in Suporte.
    [$this->pendingA, $this->assignedA] = asTenant($this->tenantA, fn () => [
        Conversation::factory()->create(['instance_id' => $instance->id, 'department_id' => $this->deptA1->id]),
        Conversation::factory()->open($this->agentA2->id)->create(['instance_id' => $instance->id, 'department_id' => $this->deptA2->id]),
    ]);

    $this->path = "tenants/{$this->tenantA->id}/media/2026/12/photo.jpg";
    Storage::disk('local')->put($this->path, 'JPEGDATA');

    $this->mediaA = asTenant($this->tenantA, fn () => Message::factory()->withMedia($this->path)->create(['conversation_id' => $this->assignedA->id]));
});

test('another company cannot load a message file: the id does not exist for it', function () {
    $this->actingAs($this->adminB)->get(route('media.show', $this->mediaA->id))->assertNotFound();
});

test('inside the company, media follows conversation visibility', function () {
    $this->actingAs($this->agentA)->get(route('media.show', $this->mediaA->id))->assertForbidden();
    $this->actingAs($this->supervisorA)->get(route('media.show', $this->mediaA->id))->assertForbidden();

    $this->actingAs($this->agentA2)->get(route('media.show', $this->mediaA->id))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($this->adminA)->get(route('media.show', $this->mediaA->id))->assertOk();
});

test('media is never served from a path outside the message tenant folder', function () {
    $foreign = "tenants/{$this->tenantB->id}/media/2026/12/secret.jpg";
    Storage::disk('local')->put($foreign, 'SECRET');
    asTenant($this->tenantA, fn () => $this->mediaA->forceFill(['media_path' => $foreign])->save());

    $this->actingAs($this->adminA)->get(route('media.show', $this->mediaA->id))->assertNotFound();
});

test('media requires a company user session', function () {
    $this->get(route('media.show', $this->mediaA->id))->assertRedirect();
});

test('conversations, messages and contacts of another company are invisible', function () {
    asTenant($this->tenantB, function () {
        expect(Conversation::count())->toBe(0)
            ->and(Message::count())->toBe(0)
            ->and(Contact::count())->toBe(0)
            ->and(Conversation::find($this->pendingA->id))->toBeNull();
    });

    expect($this->adminB->can('view', $this->pendingA))->toBeFalse()
        ->and($this->adminB->can('view', $this->mediaA))->toBeFalse();
});

test('visibility inside the company: admin all, supervisor departments, agent queue plus own', function () {
    $visible = fn (User $user) => asTenant($this->tenantA, fn () => app(ConversationVisibility::class)
        ->scope(Conversation::query(), $user)->orderBy('id')->pluck('id')->all());

    expect($visible($this->adminA))->toBe([$this->pendingA->id, $this->assignedA->id])
        ->and($visible($this->supervisorA))->toBe([$this->pendingA->id])
        ->and($visible($this->agentA))->toBe([$this->pendingA->id])
        ->and($visible($this->agentA2))->toBe([$this->assignedA->id]);

    foreach ([$this->adminA, $this->supervisorA, $this->agentA, $this->agentA2] as $user) {
        foreach ([$this->pendingA, $this->assignedA] as $conversation) {
            $can = asTenant($this->tenantA, fn () => $user->can('view', $conversation));
            expect($can)->toBe(in_array($conversation->id, $visible($user), true));
        }
    }
});

test('an agent stops seeing a queued conversation once another agent takes it', function () {
    asTenant($this->tenantA, fn () => $this->pendingA->forceFill(['status' => 'open', 'user_id' => $this->adminA->id])->save());

    expect(asTenant($this->tenantA, fn () => $this->agentA->can('view', $this->pendingA->fresh())))->toBeFalse();
});

test('company channels only authorize users of that company', function () {
    expect(channelAllows($this->adminA, "tenant.{$this->tenantA->id}"))->toBeTrue()
        ->and(channelAllows($this->adminB, "tenant.{$this->tenantA->id}"))->toBeFalse()
        ->and(channelAllows($this->adminB, "tenant.{$this->tenantB->id}"))->toBeTrue();
});

test('conversation channels check the company and the conversation visibility', function () {
    $a = $this->tenantA->id;
    $b = $this->tenantB->id;

    expect(channelAllows($this->adminA, "tenant.{$a}.conversation.{$this->assignedA->id}"))->toBeTrue()
        ->and(channelAllows($this->agentA2, "tenant.{$a}.conversation.{$this->assignedA->id}"))->toBeTrue()
        ->and(channelAllows($this->agentA, "tenant.{$a}.conversation.{$this->assignedA->id}"))->toBeFalse()
        // Another company, with its own tenant prefix or the victim's, gets nothing.
        ->and(channelAllows($this->adminB, "tenant.{$a}.conversation.{$this->assignedA->id}"))->toBeFalse()
        ->and(channelAllows($this->adminB, "tenant.{$b}.conversation.{$this->assignedA->id}"))->toBeFalse();
});

test('realtime events go to the tenant channel and carry identifiers only', function () {
    $conversation = ConversationUpdated::from($this->assignedA, 'message');
    $message = MessageUpdated::from($this->mediaA, 'created');

    expect(collect($conversation->broadcastOn())->map->name->all())->toBe(["private-tenant.{$this->tenantA->id}"])
        ->and(collect($message->broadcastOn())->map->name->all())->toBe(["private-tenant.{$this->tenantA->id}.conversation.{$this->assignedA->id}"]);

    $payload = json_encode([$conversation->broadcastWith(), $message->broadcastWith()]);
    expect($payload)->not->toContain((string) $this->mediaA->body)
        ->and($payload)->not->toContain((string) $this->assignedA->last_message_preview)
        ->and($payload)->not->toContain('tenants/');
});

test('the same WhatsApp number in two companies gives two independent contacts and conversations', function () {
    Event::fake([ConversationUpdated::class, MessageUpdated::class]);
    fakeEvolution();
    $instanceB = makeInstance($this->tenantB, [], fn ($f) => $f->connected('5511900000001'));
    $instanceA2 = makeInstance($this->tenantA, [], fn ($f) => $f->connected('5511900000002'));

    receive($instanceA2, 'messages.upsert.pn-with-lid');
    receive($instanceB, 'messages.upsert.lid-only');
    receive($instanceB, 'messages.upsert.pn-with-lid');

    $contactA = asTenant($this->tenantA, fn () => Contact::where('jid', '5511912345678@s.whatsapp.net')->sole());
    $contactB = asTenant($this->tenantB, fn () => Contact::sole());

    expect($contactA->id)->not->toBe($contactB->id)
        ->and($contactA->tenant_id)->toBe($this->tenantA->id)
        ->and($contactB->lid)->toBe('128402937461234@lid')
        ->and(asTenant($this->tenantB, fn () => Message::count()))->toBe(2)
        ->and(asTenant($this->tenantA, fn () => Message::where('contact_id', $contactA->id)->count()))->toBe(1);

    // Every event is announced on the channel of the company that owns the record.
    Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->tenantId === $this->tenantB->id);
    foreach ([ConversationUpdated::class => 'conversationId', MessageUpdated::class => 'conversationId'] as $class => $key) {
        foreach (Event::dispatched($class) as [$event]) {
            expect(asTenant($event->tenantId, fn () => Conversation::find($event->{$key})))->not->toBeNull();
        }
    }
});

test('a lid learned from a status update stays in the company that received it', function () {
    Event::fake([ConversationUpdated::class, MessageUpdated::class]);
    fakeEvolution();
    $instanceA = makeInstance($this->tenantA, [], fn ($f) => $f->connected('5511900000002'));
    $instanceB = makeInstance($this->tenantB, [], fn ($f) => $f->connected('5511900000001'));

    // Company B already knows this person only by lid.
    receive($instanceB, 'messages.upsert.lid-only');

    // Company A talks to the same person by phone and learns the lid from a status update.
    receive($instanceA, 'messages.upsert.text');
    receive($instanceA, 'send.message.text');
    receive($instanceA, 'messages.update.delivered');

    $contactA = asTenant($this->tenantA, fn () => Contact::where('jid', '5511912345678@s.whatsapp.net')->sole());
    $contactB = asTenant($this->tenantB, fn () => Contact::sole());

    expect($contactA->lid)->toBe('128402937461234@lid')
        ->and($contactB->lid)->toBe('128402937461234@lid')
        ->and($contactB->jid)->toBeNull() // B's contact is not merged with, nor completed by, A's data
        ->and(asTenant($this->tenantB, fn () => Message::count()))->toBe(1)
        ->and(asTenant($this->tenantB, fn () => Contact::count()))->toBe(1)
        ->and(asTenant($this->tenantA, fn () => Contact::where('lid', '128402937461234@lid')->count()))->toBe(1);
});

test('the per-user notification channel only authorizes that user', function () {
    expect(channelAllows($this->adminA, "App.Models.User.{$this->adminA->id}"))->toBeTrue()
        ->and(channelAllows($this->adminB, "App.Models.User.{$this->adminA->id}"))->toBeFalse();
});

test('a name saved in one company phone never names the same number in another company', function () {
    Event::fake([ConversationUpdated::class, MessageUpdated::class]);
    fakeEvolution();
    $instanceA = makeInstance($this->tenantA, [], fn ($f) => $f->connected('5511900000002'));
    $instanceB = makeInstance($this->tenantB, [], fn ($f) => $f->connected('5511900000001'));

    // Both companies talk to the same person; only company B's phone has her saved.
    receive($instanceA, 'messages.upsert.text');
    receive($instanceB, 'messages.upsert.text');
    receive($instanceB, 'contacts.upsert');

    $contactA = asTenant($this->tenantA, fn () => Contact::where('jid', '5511912345678@s.whatsapp.net')->sole());
    $contactB = asTenant($this->tenantB, fn () => Contact::where('jid', '5511912345678@s.whatsapp.net')->sole());

    expect($contactB->phonebook_name)->toBe('Maria (agenda do celular)')
        ->and($contactA->phonebook_name)->toBeNull()
        ->and($contactA->display_name)->toBe('Maria Cliente');

    // Filling the name from stored events keeps each company's events to itself too.
    asTenant($this->tenantB, fn () => Contact::query()->update(['phonebook_name' => null]));
    (require database_path('migrations/2026_12_09_000300_backfill_contact_phonebook_names.php'))->up();

    expect(asTenant($this->tenantA, fn () => $contactA->fresh()->phonebook_name))->toBeNull()
        ->and(asTenant($this->tenantB, fn () => $contactB->fresh()->phonebook_name))->toBe('Maria (agenda do celular)');
});
