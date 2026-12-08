# ChatWapp: notes for coding agents

Multi-tenant WhatsApp customer service. Laravel 13, Filament 5 (Livewire 4), PostgreSQL, Redis, Reverb,
Pest, Pint, Larastan. WhatsApp goes through Evolution API v2.3.8 in Docker. See `README.md` to run it.

Read `docs/decisions.md` before changing models, tenancy, permissions or the attendance flow, and
`docs/evolution-notes.md` before touching the Evolution integration. Record small decisions there (pt-BR).

## Rules that are not negotiable

- **Isolation first.** A leak between companies is the worst possible defect. When convenience and isolation
  conflict, choose isolation.
  - Every business model uses `App\Tenancy\BelongsToTenant` (arch test). Tables carry `tenant_id` and composite
    foreign keys `(tenant_id, x_id)`.
  - No `withoutGlobalScope(s)`, `DB::table` or raw `DB::` writes in `app/` (arch test). Use `scopedUnique` /
    `scopedExists` in validation.
  - Crossing tenants only through `App\Tenancy\CrossTenant`, and only from the callers listed in
    `tests/Arch/TenancyTest.php`.
  - Jobs extend `App\Jobs\TenantJob` (they carry and restore the tenant). Policies check `tenant_id`.
  - Cache keys, broadcast channels, media paths and protocols are per tenant.
  - Every feature adds cases to `tests/Isolation`.
- **Evolution.** `App\Services\Evolution\EvolutionClient` is the only HTTP point. The global key only creates,
  lists and deletes instances; everything else uses the encrypted per-instance token. Instance names are opaque
  (`cw-{ulid}`); the webhook token alone resolves instance and tenant. The image stays on `v2.3.8`: from 2.4.0
  on it requires a license and answers `503 LICENSE_REQUIRED`. If that happens, stop and tell the user.
- **The user pairs numbers.** Reading the QR code is up to the user. When a paired number or a real payload is
  needed, stop and ask.
- **No new packages without a justification.** Laravel Boost is deliberately not installed.
- **Before starting any container,** list containers and ports in use and pick free ports.
- Code, tables and commits in English; UI and docs in pt-BR. Dates are stored in UTC.

## Commands

```bash
php artisan test --parallel        # needs the compose Postgres (database chatwapp_testing)
vendor/bin/pint
vendor/bin/phpstan analyse --memory-limit=1G
npm run build                      # after changing Tailwind classes in Blade views
php artisan filament:assets        # after changing resources/js/filament (public/js/app is gitignored)
```

## Gotchas

- `Livewire::test()` skips persistent middleware. Platform widgets tested that way need `CrossTenant::run`;
  `tests/Isolation/PlatformLivewireTest.php` shows how to go through the real update endpoint (decision 76).
- In custom Livewire views, `{{ $this->someAction }}` renders hidden actions as disabled buttons: wrap them in
  `@if ($action->isVisible())`.
- Filament `TimePicker` for wall-clock times needs `->timezone('UTC')`; fields hidden by `visible()` are not
  dehydrated, so merge stored values when saving.
- Tests block unfaked HTTP (`Tests\TestCase`); fake Evolution with `fakeEvolution()` from `tests/Pest.php` and
  the payloads in `tests/Fixtures/evolution`.
