# ADR-0001: Organise the application as a modular monolith

**Status:** Accepted (records a decision already in place since v3.0.0)
**Date:** 2026-12-15
**Deciders:** Alaa Khalil (sole maintainer)

## Context

The portfolio is one Laravel 13 application that serves two audiences:

- a **public, bilingual site** (Blade, server-rendered, optional Three.js scene) that only ever reads *published* content;
- a **single-administrator dashboard** (Vue 3 + Inertia) that edits that content.

The content spans about a dozen distinct domains: profile and CV, career, skills, projects with case studies and private media, short posts, GitHub/GitLab activity synced hourly, the 3D scene configuration, site settings, the contact form and an audit log. Each has its own tables, translations, validation rules and publication states.

Forces at play:

- **One maintainer, one VPS.** Operational cost and cognitive load matter more than independent scaling. Traffic is low and spiky (portfolio visits), well within one PHP-FPM pool, one PostgreSQL and one Redis.
- **The public site must not depend on admin internals.** Draft content, admin-only fields and Eloquent models should never leak into public rendering, and public pages must stay fast (cached reads).
- **Long-lived codebase.** The site is rewritten rarely but extended often (new sections, new data sources). Adding a domain should not mean touching unrelated ones.
- **Security surface.** Fewer deployables, fewer network hops, fewer secrets.

## Decision

Keep a **single deployable Laravel application**, but split domain code into self-contained modules under `Modules/<Name>/`, each owning its models, migrations, policies, routes, admin controllers and application services.

Rules that make this a *modular* monolith rather than just folders:

1. **Each module owns its data.** Migrations live in `Modules/<Name>/Database/Migrations` and are loaded by the module's service provider. No foreign keys across module boundaries; references between modules use stable keys (e.g. `project_skills` stores a Skills-owned key, not an FK to `skills`).
2. **Modules talk through contracts, not models.** Cross-module access goes through interfaces in `Contracts/` returning immutable DTOs from `Data/`, bound in the module's provider (e.g. `PublicProjectReader` → `DatabasePublicProjectReader`, `AuditRecorder` → `DatabaseAuditRecorder`).
3. **The public site reads through `Public*Reader` contracts only.** The `Portfolio` module composes the public pages from `PublicProfileReader`, `PublicProjectReader`, `PublicSkillsReader`, `PublicPostsReader`, `PublicCareerReader`, `PublicSceneReader`, `PublicSettingsReader` and the GitHub activity readers. Readers return published, localised data only, and handle their own caching.
4. **Writes stay inside the owning module**, as application services in `Application/` (e.g. `SaveProject`, `ReorderProjects`), called by that module's admin controllers and authorised by its policies.
5. **Shared cross-cutting code lives in `app/`** (authentication, security headers/CSP, health, observability, locale handling), not in a module.
6. **Modules are registered explicitly** in `bootstrap/providers.php`, and their route files are required one by one from `routes/web.php`.

## Options considered

### Option A: Standard Laravel layout (everything in `app/`)

| Dimension | Assessment |
|-----------|------------|
| Complexity | Low |
| Cost | Lowest: no conventions to maintain |
| Scalability | Fine for traffic; poor for codebase growth |
| Team familiarity | Highest: default Laravel |

**Pros:** zero ceremony; every Laravel tutorial and package assumes it; fastest for a small site.
**Cons:** with 11 domains and 34 models, `app/Models` and `app/Http/Controllers` become flat lists with no visible boundaries; nothing stops a public Blade view from querying a draft-aware Eloquent model directly; removing or replacing a domain means hunting across the tree.

### Option B: Modular monolith (chosen)

| Dimension | Assessment |
|-----------|------------|
| Complexity | Medium: conventions, contracts and DTOs per module |
| Cost | Same infrastructure as A; modest extra code |
| Scalability | Same runtime as A; scales well with codebase growth |
| Team familiarity | Good: plain Laravel providers, no framework package |

**Pros:** clear ownership per domain; public/admin separation enforced by interfaces; a module can be added, replaced (e.g. swap `LocalMediaStorage`) or removed with a local change; contracts make public pages easy to test with fakes; still one deploy, one database, one transaction boundary.
**Cons:** more files per feature (contract, DTO, reader, provider binding); boundaries are conventions, not enforced by tooling (see Consequences); some duplication of mapping code between models and DTOs.

### Option C: Separate services (e.g. headless CMS API + public front end, or one service per domain)

| Dimension | Assessment |
|-----------|------------|
| Complexity | High: network contracts, auth between services, versioning |
| Cost | Higher: more containers, more deploys, more monitoring |
| Scalability | Independent scaling that this traffic does not need |
| Team familiarity | Lower operational familiarity for a solo maintainer |

**Pros:** hard boundaries; independent deploys; could reuse the content API elsewhere.
**Cons:** distributed-system costs (latency, partial failure, data consistency, auth between services) with no matching benefit at this scale; more attack surface; more to keep patched on one VPS.

### Option D: Laravel module package (e.g. nwidart/laravel-modules)

Considered as a way to implement B. Rejected in favour of hand-written providers: the package adds generators, its own config and autoloading conventions, and an upgrade dependency on each Laravel major, for features (enable/disable modules at runtime, per-module assets) this project does not use. A `module.json` per module is kept as lightweight documentation only.

## Trade-off analysis

The real choice is between A and B; C solves problems (independent scaling, multiple teams, polyglot services) this project does not have, and pays for it in operations.

B costs roughly one interface, one DTO and one binding per cross-module read. In exchange it buys the property that matters most here: **the public site can only see what a module chooses to publish**. That makes draft leaks structurally unlikely, keeps the public pages cacheable behind each reader, and lets the dashboard evolve its models without touching public templates. Because everything still runs in one process against one database, there is no distributed-systems tax, and B can later evolve towards C for a single module (e.g. extracting GitHub activity sync) by reimplementing its contract over HTTP.

## Consequences

**Easier**

- Adding a domain: create `Modules/<Name>`, register its provider and routes, expose a `Public*Reader` if the public site needs it.
- Testing public pages: bind fake readers instead of seeding every table.
- Replacing infrastructure behind a contract (media storage, analytics via `NullPublicAnalytics`, audit storage).
- Reasoning about security: admin writes are confined to each module's `Application/` services and policies.

**Harder**

- More boilerplate per feature; mapping between Eloquent models and DTOs must be kept in sync.
- No database-level referential integrity across modules; orphaned cross-module keys must be handled in code (e.g. a deleted skill still referenced by `project_skills`).
- Cross-module reporting needs a contract per question rather than a quick join.

**To revisit**

- **Known boundary exceptions.** `tests/Unit/Architecture/ModuleBoundariesTest.php` enforces the rule and allow-lists two existing violations: `app/Http/Controllers/DashboardHomeController.php` reads `Project`, `Post`, `Experience`, `Skill` and `AuditEvent` models from five modules to build dashboard counters, and `resources/views/portfolio/home.blade.php` injects `Modules\Profile\Infrastructure\PublishedPortrait` for the hero photo.
- **Module registration is manual** in two places (`bootstrap/providers.php` and `routes/web.php`), and a new module's routes can shadow another's `{locale}` routes if registered carelessly. Fine at 11 modules; reconsider (e.g. providers loading their own routes) if it becomes error-prone.
- **Shared kernel growth.** If `app/` starts accumulating domain logic, move it into a module.

## Action items

1. [x] Add an architecture test that fails when code outside a module references anything but its `Contracts`, `Data` and `Enums` namespaces: `tests/Unit/Architecture/ModuleBoundariesTest.php` (scans `app/`, `Modules/`, `routes/`, `resources/views/`; `database/` is exempt for seeders and factories). The allow-list may only shrink, and a second test fails when an entry goes stale.
2. [ ] Replace the direct model access in `DashboardHomeController` with a small `DashboardStats`-style contract per module (or one aggregated reader), then remove it from the test's allow-list.
2b. [ ] Expose the hero portrait URL through `PublicProfileReader` (or a new Profile contract) instead of injecting `PublishedPortrait` in `home.blade.php`, then remove it from the allow-list.
3. [ ] Document the module template (folders, provider responsibilities, route registration) in the README or `docs/`.
4. [ ] Decide how orphaned cross-module references are cleaned up (event on delete, or tolerant readers) and record it as a follow-up ADR if it needs one.
