<?php

use App\Auth\CrossTenantUserProvider;
use App\Http\Middleware\AllowPlatformCrossTenantAccess;
use App\Jobs\TenantJob;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\CrossTenant;
use Symfony\Component\Finder\Finder;

/*
 * Platform-level models are the only ones allowed without BelongsToTenant.
 */
const PLATFORM_MODELS = [Tenant::class, PlatformAdmin::class];

arch('every business model uses BelongsToTenant')
    ->expect('App\Models')
    ->classes()
    ->toUseTrait(BelongsToTenant::class)
    ->ignoring(PLATFORM_MODELS);

arch('the cross-tenant bypass is only used by the allowed entry points')
    ->expect(CrossTenant::class)
    ->toOnlyBeUsedIn([
        'App\Tenancy',
        CrossTenantUserProvider::class,
        AllowPlatformCrossTenantAccess::class,
        'App\Jobs\Platform',
        'App\Console\Commands\Platform',
        'App\Services\Evolution\WebhookInstanceResolver',
    ]);

arch('queued tenant jobs extend TenantJob')
    ->expect('App\Jobs')
    ->classes()
    ->toExtend(TenantJob::class)
    ->ignoring(['App\Jobs\Platform', 'App\Jobs\Middleware', TenantJob::class]);

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

test('forbidden tenancy shortcuts do not appear in application code', function () {
    $forbidden = [
        'withoutGlobalScope',          // covers withoutGlobalScopes() too
        'DB::table(',
        'DB::select(',
        'DB::insert(',
        'DB::update(',
        'DB::delete(',
        'DB::statement(',
        'DB::unprepared(',
        'Model::unguard',
    ];

    $offenders = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/app')->name('*.php') as $file) {
        $contents = $file->getContents();

        foreach ($forbidden as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname().' uses '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});
