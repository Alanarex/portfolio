# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

Laravel 13 / PHP 8.3+ app behind alaakhalil.dev: a bilingual (fr/en) public portfolio rendered server-side with Blade, plus a single-administrator CMS dashboard built with Vue 3 + Inertia (TypeScript). Data is PostgreSQL 17 + Redis 7.4 in dev/prod. The local stack runs in Docker Compose (`compose.yaml`): site on http://localhost:8080, Mailpit on http://localhost:8025.

## Commands

```bash
# First-time local setup (see README for the full sequence)
docker compose up -d --build
docker compose exec app php artisan migrate --seed
docker compose exec app npm run build
docker compose exec app php artisan admin:provision   # creates the single admin account

# Backend tests: run on the HOST, not in the container (see warning below)
vendor/bin/phpunit
vendor/bin/phpunit tests/Feature/PostsTest.php
vendor/bin/phpunit --filter test_method_name
php artisan test                                       # same suites, via artisan

# Quality gates (all run in CI)
vendor/bin/pint --test       # PHP style (drop --test to fix)
composer analyse             # PHPStan/Larastan level 6 over app, Modules, database
npm run lint                 # ESLint (resources/js, tests/Browser, configs)
npm run stylelint            # resources/css
npm run build                # Vite; also the TypeScript/Vue compile check

# Browser tests (Playwright): need a running app seeded with test data
php artisan db:seed --class="Tests\\Browser\\Support\\PublicPortfolioSeeder"
php artisan serve --host=127.0.0.1 --port=8000
npm run test:e2e                                       # or: npx playwright test tests/Browser/contact-form.spec.ts
```

**Never run PHPUnit inside the `app` container.** The compose env vars (`DB_CONNECTION=pgsql`, `CACHE_STORE=redis`) override `phpunit.xml`'s non-forced sqlite `:memory:` settings, so `RefreshDatabase` wipes the dev Postgres database. On the host, tests use in-memory sqlite. If you must run in the container, pass `-e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: -e CACHE_STORE=array`. A few image-upload tests fail on hosts without the GD extension; that is a known environment limit. CI runs the suite against real Postgres + Redis, and also checks that every migration rolls back (`migrate` → `migrate:rollback` → `migrate`), so write a working `down()`.

## Architecture

### Modules

Domain code lives in `Modules/<Name>/` (PSR-4 `Modules\`), not in `app/`. `app/` holds only cross-cutting concerns: authentication, admin account and sessions, security (login throttle/journal, security headers, CSP), health checks, Sentry scrubbing, and artisan commands (`admin:provision`, admin password reset, health).

Each module's service provider is registered **manually** in `bootstrap/providers.php`, and its routes are `require`d **manually** from `routes/web.php`. A new module needs both. Providers load their own migrations (`loadMigrationsFrom`), register policies with `Gate::policy`, and bind contracts to implementations.

A module typically contains these layers:

- `Contracts/`: interfaces other modules depend on (e.g. `PublicProjectReader`, `AuditRecorder`, `MediaStorage`).
- `Infrastructure/`: implementations (`DatabasePublic*Reader`, storage, `*Cache`).
- `Application/`: write use cases (`SaveProject`, `ReorderProjects`, …) with an `execute()` method. They run in a DB transaction, record an audit event through `ActivityLog`'s `AuditRecorder` (actor + request id + changed fields), and invalidate the module cache.
- `Data/`: readonly DTOs returned by public readers.
- `Http/Controllers/Admin/` (Inertia, under `/dashboard`, `auth` + `admin` middleware) and public controllers.
- `Models/` with separate `*Translation` models for localized fields. Enums carry statuses like `PublicationStatus`.

**Cross-module rule:** modules talk to each other only through `Contracts` + `Data`. In particular, the public site (`Modules/Portfolio`'s `PublicPortfolioController`) reads published content only through each module's `Public*Reader`. It never queries another module's models.

### Public read caching

Public readers wrap queries in `Cache::remember` with keys from a per-module `*Cache` class (e.g. `ProjectsCache::key($locale, $scope)`). Invalidation bumps a version counter (`*Cache::invalidate()`) and does not delete keys. Any write path that changes public output must call the module's `invalidate()`, or the site will serve stale content for up to the TTL.

### Localization and routing

Public routes are prefixed with `{locale}` (`fr|en`). `/` and unprefixed paths redirect via `LocaleRedirectController`, using the `PreferredLocale` cookie first, then `Accept-Language`, with bots sent to `/fr`. These redirect routes deliberately skip `HandleInertiaRequests` so the `Vary` header is kept. The locale cookie is excluded from encryption because client JS reads and writes it. UI strings live in `lang/{fr,en}/*.php`, and content translations live in DB `*_translations` tables. Code comments are in either French or English.

### Frontend

Vite has two separate entry pairs (`vite.config.js`):

- **Public:** `resources/js/public.ts` + `resources/css/public.css`. Plain TS enhancements over Blade views in `resources/views/portfolio/`. Pages must stay usable without JS/WebGL. The Three.js scene (`resources/js/room-scene/`) is optional and lazy-loaded. Its config comes from the `Portfolio3D` module (scene manifest endpoint, editable from the dashboard).
- **Dashboard:** `resources/js/admin.ts` + `resources/css/admin.css` (Tailwind 4). Inertia pages live in `resources/js/Pages/Admin/<Module>/`, with the `@admin` alias pointing at `resources/js`.

### Other moving parts

- Scheduler (`routes/console.php`): `portfolio:sync-github` runs hourly and stores GitHub activity and contribution-calendar snapshots in the DB. Pages read only those snapshots, never the live API. The `queue` container works the `mail,default` queues (contact form mail).
- `/health` is registered outside the web middleware group on purpose, so it can answer 503 when Redis or the DB is down. `scripts/deploy.sh` relies on it to roll back a release. Migrations are never rolled back by the deploy.
- Contact email and phone are obfuscated (`App\Support\ContactObfuscator`) and must not appear in plain HTML.
- Deployment: `compose.prod.yaml` (Caddy → Nginx → php-fpm). `.github/workflows/deploy.yml` deploys over SSH after the Quality workflow passes on `main`.
