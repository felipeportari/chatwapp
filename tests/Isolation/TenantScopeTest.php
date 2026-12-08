<?php

use App\Enums\UserRole;
use App\Jobs\TenantJob;
use App\Models\Department;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\CrossTenant;
use App\Tenancy\MissingTenantContextException;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantMismatchException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;

beforeEach(function () {
    $this->tenantA = Tenant::factory()->create(['name' => 'Empresa A']);
    $this->tenantB = Tenant::factory()->create(['name' => 'Empresa B']);
    $this->userA = makeUser($this->tenantA, UserRole::Admin);
    $this->userB = makeUser($this->tenantB, UserRole::Admin);
    $this->deptA = asTenant($this->tenantA, fn () => Department::factory()->create());
    $this->deptB = asTenant($this->tenantB, fn () => Department::factory()->create());
});

test('every model whose table has tenant_id uses BelongsToTenant', function () {
    $missing = [];

    foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php') as $file) {
        $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        $table = (new $class)->getTable();

        if (Schema::hasColumn($table, 'tenant_id') && ! in_array(BelongsToTenant::class, class_uses_recursive($class), true)) {
            $missing[] = $class;
        }
    }

    expect($missing)->toBe([]);
});

test('queries without tenant context throw instead of returning everything', function () {
    expect(fn () => Department::query()->get())->toThrow(MissingTenantContextException::class);
    expect(fn () => User::query()->count())->toThrow(MissingTenantContextException::class);
});

test('a tenant only sees its own rows', function () {
    asTenant($this->tenantB, function () {
        expect(Department::pluck('id')->all())->toBe([$this->deptB->id]);
        expect(Department::find($this->deptA->id))->toBeNull();
        expect(User::pluck('id')->all())->toBe([$this->userB->id]);
    });
});

test('the authenticated user defines the tenant when nothing explicit is set', function () {
    $this->actingAs($this->userB);

    expect(Department::pluck('id')->all())->toBe([$this->deptB->id]);
});

test('records are created in the current tenant and cannot target another', function () {
    $dept = asTenant($this->tenantB, fn () => Department::create(['name' => 'Novo']));
    expect($dept->tenant_id)->toBe($this->tenantB->id);

    expect(fn () => asTenant($this->tenantB, function () {
        $d = new Department(['name' => 'Invasor']);
        $d->tenant_id = $this->tenantA->id;
        $d->save();
    }))->toThrow(TenantMismatchException::class);
});

test('tenant_id is immutable', function () {
    expect(fn () => asTenant($this->tenantA, function () {
        $d = Department::find($this->deptA->id);
        $d->tenant_id = $this->tenantB->id;
        $d->save();
    }))->toThrow(TenantMismatchException::class);
});

test('composite foreign keys reject linking records of different tenants', function () {
    // Attach a department of B to a user of A at the database level.
    expect(fn () => asTenant($this->tenantA, fn () => $this->userA->departments()->attach($this->deptB->id)))
        ->toThrow(QueryException::class);
});

test('acting as a tenant disables a surrounding cross-tenant bypass', function () {
    CrossTenant::run(function () {
        expect(Department::count())->toBe(2);

        asTenant($this->tenantA, fn () => expect(Department::count())->toBe(1));

        expect(Department::count())->toBe(2);
    });

    expect(app(TenantContext::class)->isCrossTenant())->toBeFalse();
});

class RecordTenantJob extends TenantJob
{
    public static array $seen = [];

    public function __construct(int $tenantId, public bool $explode = false)
    {
        parent::__construct($tenantId);
    }

    public function handle(TenantContext $context): void
    {
        static::$seen[] = [$context->id(), Department::pluck('id')->all()];

        if ($this->explode) {
            throw new RuntimeException('boom');
        }
    }
}

test('tenant context never leaks from one job to the next', function () {
    RecordTenantJob::$seen = [];

    RecordTenantJob::dispatch($this->tenantA->id);
    expect(app(TenantContext::class)->id())->toBeNull();

    try {
        RecordTenantJob::dispatch($this->tenantA->id, true);
    } catch (RuntimeException) {
    }
    expect(app(TenantContext::class)->id())->toBeNull();

    RecordTenantJob::dispatch($this->tenantB->id);

    expect(RecordTenantJob::$seen)->toBe([
        [$this->tenantA->id, [$this->deptA->id]],
        [$this->tenantA->id, [$this->deptA->id]],
        [$this->tenantB->id, [$this->deptB->id]],
    ]);
});
