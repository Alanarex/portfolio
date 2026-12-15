# Portfolio — project analysis

_Date: 2026-12-15 · Code analysed: `e2565d2` (origin/main, v3.0.0) · Read-only review: architecture, security, frontend/SEO/a11y, tests/CI/ops, plus tooling runs._

> Note: your local `release/v3.0.0/main` checkout (`114e4e3`) is ~260 files ahead of the analysed commit. Most findings still apply there (its `composer.lock` still pins `laravel/framework` 13.40.0), but re-check line numbers.

## Verdict

A well-built project. Module boundaries mostly hold, writes are transactional and audited, auth and uploads are carefully designed, CSP is strict and nonce-based, and the test suite asserts real security behaviour. There are **no critical security issues**.

The real risks are **operational**: no database backups, out-of-date dependencies with known advisories, and a test config that can wipe the dev database. There are also a handful of **small, user-visible bugs**.

## Tooling results

| Check | Result |
|---|---|
| PHPStan (level 6) | ✅ 0 errors, no baseline |
| PHPUnit (host, SQLite in-memory) | 152 / 155 pass. The 3 media-upload failures are environmental: the host PHP has no GD extension, while the Docker image installs it. |
| ESLint (`resources/js`) | ✅ passes. `.vue` files are not linted. |
| `npm audit --omit=dev` | ✅ 0 vulnerabilities |
| `composer audit` | ❌ **38 advisories in 5 packages**: `laravel/framework` 13.40.0 (1 high, ~25 medium), `guzzlehttp/guzzle`, `league/commonmark`, `nesbot/carbon`, `laravel/pint` |

## Top priorities (all verified in code)

| # | Severity | Issue | Where | Fix |
|---|---|---|---|---|
| 1 | High | **No Postgres backups.** Data lives only in the `postgres_data` volume. Deploys run `migrate --force`, and rollback does not undo migrations. | `compose.prod.yaml`, `scripts/deploy.sh` | Scheduled `pg_dump -Fc` copied off-host, a dump before each migrate, and a tested restore. |
| 2 | High | **Vulnerable dependencies.** Laravel 13.40.0 is affected by several advisories, including X-Forwarded-Prefix URL injection into password-reset links and mass-assignment guard bypass. | `composer.lock` | `composer update laravel/framework guzzlehttp/guzzle league/commonmark nesbot/carbon laravel/pint` (Laravel ≥ 13.46). |
| 3 | High | **Tests can wipe the dev database.** The `phpunit.xml` env entries lack `force="true"`, and the dev container sets `DB_CONNECTION=pgsql`, so `RefreshDatabase` hits real Postgres. | `phpunit.xml:24-27`, `compose.yaml:17` | Add `force="true"` to the DB env entries, plus a guard in `tests/TestCase.php`. |
| 4 | Medium (bug) | **Logout returns a 500.** There is no route named `portfolio`. The session is already destroyed, so only the redirect fails. | `app/Http/Controllers/Auth/AuthenticatedSessionController.php:94` | `route('portfolio.x-default')`, and assert the response in `AuthSecurityTest`. |
| 5 | Medium (bug) | **Raw translation key shown on the 3D loader.** "portfolio.three_d.loading" appears in both languages and in the progressbar's accessible name. | `resources/views/portfolio/home.blade.php:269,271`, `lang/*/portfolio.php` | Add `three_d.loading` to both lang files, plus a test that all `__()` keys resolve. |
| 6 | Medium (bug) | **Sessions panel is empty in production.** It needs `SESSION_DRIVER=database`; production uses `redis`. | `app/Core/Security/AdminSessions.php:19`, `compose.prod.yaml:20` | Switch the driver to `database`, or implement listing for Redis, or hide the panel. |
| 7 | Medium (bug) | **A failed GitHub scrape wipes the contribution calendar.** If the tooltip markup changes, the method returns `[]` without throwing, and the stored calendar is overwritten. | `Modules/GitHubActivity/Application/SyncContributionCalendars.php:110-119` | Throw when `$days` is empty or much smaller than `$dates`. |
| 8 | Medium | **Public activity matches repos by name only.** Activity on `someorg/portfolio` would match your `me/portfolio` project and be shown publicly. | `Modules/Portfolio/Http/Controllers/PublicPortfolioController.php:81,95` | Compare the full `owner/name`, and move the logic into a service. |
| 9 | Medium | **Manual deploy bypasses CI.** `workflow_dispatch` deploys any ref without the Quality gate. | `.github/workflows/deploy.yml:13,24,33` | Restrict to `refs/heads/main`, and protect the `production` environment. |
| 10 | Medium | **Production image is writable by PHP.** `COPY --chown=www-data` gives the runtime user write access to the code. | `docker/php/Dockerfile:68` | Copy as root, and chown only `storage` and `bootstrap/cache`. |

## Architecture and tech debt

**How it fits together**
- Each module registers its own provider and routes, and binds `Contracts\*Reader` interfaces to DB implementations.
- Public pages go through `PublicPortfolioController`, which injects 11 readers, builds DTOs, and caches them for 5 minutes per locale.
- Admin pages are Inertia controllers that call `Save*` services. Those services use transactions, record audits, and invalidate caches after commit.

**Findings**
- **Medium. Core reaches into module models.** `app/Http/Controllers/DashboardHomeController.php` imports models from 4 modules directly. It also filters Career and Skills with the Projects `PublicationStatus` enum, and "draft" is counted differently for each content type.
- **Medium. Calendars from old usernames are still counted.** The contribution reader has no username filter, so a calendar for an old username keeps inflating totals (`DatabasePublicContributionReader.php:19`).
- **Medium. Locales are hard-coded about 39 times** (`['fr','en']` / `'fr|en'`) even though a `locales` table exists.
  - Only the settings reader respects `locales.status`, and that query runs uncached on every call.
  - Fix: make one `SupportedLocales` service the single source of truth.
- **Medium-low. Posts doesn't follow the module pattern.** It has no `Save*` service, no audit records and no reader cache.
- **Low.**
  - The 383-line public controller calls `projects->all()` 3× in `show()`.
  - There are two cache-invalidation styles.
  - Change detection serializes whole tables (`SaveCareerContent`, `SaveSkillsContent`).
  - `PublicationStatus` is defined 3 times.
  - There is no `Model::preventLazyLoading()`.
  - The sitemap has an N+1.
  - The sync command's exit codes are misleading.
  - `inspire` is still in the boilerplate.

## Security

**Confirmed working**
- **Admin access:** every dashboard route is behind `auth` + `admin`. A password change revokes other sessions through `auth_version`. There is no registration.
- **Login and password reset:** lockout is escalating and enumeration-safe. Reset links are signed, single-use and throttled.
- **Browser protections:** CSP is enforcing with nonces and no `unsafe-eval`. CSRF uses the framework default.
- **XSS:** none. No `v-html`, and every `{!! !!}` is escaped first.
- **Uploads:** checked with finfo plus GD decode, given UUID names, stored on a private disk, and served with `CSP: sandbox`.
- **Mass assignment and redirects:** mass assignment is guarded, and there are no open redirects.
- **SSRF:** none in the GitHub/GitLab sync.
- **Secrets and data:** no secrets are committed, and Sentry PII is off.

**Hardening (low)**
- `/health` is public and unthrottled, and each hit runs DB, cache and Redis checks. Limit it to internal callers in Caddy.
- The contact form relies on a honeypot plus IP rate limits only. Add a signed minimum fill time, or Turnstile.
- Lockout is per email+IP. Add a per-account counter or 2FA.
- Outside production, the host in reset links comes from the request. Always force `app.url`.
- Production containers have no `no-new-privileges`, `cap_drop` or `read_only`.
- The dev stack binds `0.0.0.0:8080` with `APP_DEBUG=true`. Bind to `127.0.0.1`.
- `legal.blade.php:23` prints the publisher email in clear. This is probably legally required, so use a dedicated address there.

## Frontend, SEO and accessibility

**Medium**
- **Heavy mobile download:** phones auto-download the 5.2 MB `amg-gt-roadster.glb` plus Three.js at idle. Only Save-Data opts out. Load on demand, and skip it under reduced motion.
- **Long splash screen:** a fixed 3.9 s full-screen overlay delays LCP and hides keyboard focus (WCAG 2.4.11). Drive it from `load` and make the page underneath `inert`.
- **Endless H1 animation:** the glitch repeats forever (WCAG 2.2.2). Cap it at about 5 s.
- **Faint input borders:** contact-form borders are 1.34:1 (light) and about 1.2:1 (dark), below the 3:1 required by WCAG 1.4.11.
- **hreflang:** an untranslated project points its `hreflang` to the other language's index. Emit it only when the translation exists, as the sitemap already does.
- **Admin form errors:** errors in the Projects and Scene editors aren't tied to their fields (no `aria-describedby`), and the summary shows raw paths like `translations.fr.title`.
- **No type checking for Vue:** there is no `tsconfig`, `vue-tsc` or `eslint-plugin-vue`. A strict check finds one TS error at `three-preview/index.ts:239`.

**Low**
- **Images:**
  - Images have no `srcset`, so 1200 px covers load into small cards.
  - Media is cached for only 1 h.
  - `/assets/*` gets no `expires` header.
- **Fonts:**
  - Orbitron is used as the body font, in 4 static weights, with nothing preloaded.
  - `space-grotesk` is installed but unused.
- **Bundle:**
  - The terminal and skill map are imported statically on every page.
- **SEO:**
  - The sitemap has no `x-default` or `lastmod`.
  - `og:image` is 640×800 but used with `summary_large_image`.
  - `robots.txt` disallows `/dashboard`, which hides its `noindex`.
- **Contact form:**
  - It overuses `role="alert"`.
  - After a server redirect, focus doesn't move to the errors or success message.
- **Controls:**
  - The language switch's accessible name doesn't match its visible text (WCAG 2.5.3).
  - The theme toggle mixes `aria-label` and `aria-pressed` changes.

**Done well**
- **3D fallbacks:**
  - WebGL detection.
  - An HTML fallback for the hotspots.
  - Reduced motion is respected throughout.
- **SEO and markup basics:**
  - Per-locale canonicals.
  - JSON-LD.
  - A skip link.
  - An accessible mobile dialog.
- **Contrast and i18n:**
  - Theme tokens pass AA.
  - FR and EN have full key parity apart from the one missing key above.

## Tests, CI and operations

**Coverage**
- Coverage is strong for auth, contact, publishing in every content module, GitHub sync, settings toggles and SEO. There are 150+ feature tests that assert real invariants.
- Playwright covers a11y (axe), mobile and the 3D scene.

**Gaps**
- There are no unit tests, and ActivityLog has no test of its own.
- The queued mail is never rendered through a real worker.
- `deploy.sh` is only syntax-checked.
- Coverage `<source>` excludes `Modules/`.

**Medium**
- **Downtime on deploy:** deploys aren't zero-downtime. Containers are recreated and migrations run while old code serves traffic.
- **Unpinned CI tools:** `trivy:latest` and `semgrep:latest` run with the Docker socket mounted, and actions aren't pinned by SHA.
- **No log limits:** there is no log rotation, and no memory limits except on adminer.
- **Few healthchecks:** only `app` has one. A stuck queue worker, which also sends the contact mail, goes unnoticed.

**Low**
- **Scan scope:**
  - Semgrep reports only ERROR severity.
  - Trivy config scanning skips the compose files.
  - `npm audit` fails only on critical findings.
- **Image updates:**
  - Dependabot only watches `/docker/php`, and the compose images aren't pinned by digest.
- **PHPStan:**
  - It could move up from level 6, and `tests/` isn't analysed.

**Done well**
- Migrations are tested up, down and up again against real Postgres 17 in CI.
- Deploys check the SSH host key, run one at a time, check `/health` and roll back automatically.
- Only Caddy is exposed in production, and Redis is protected by a password and persisted with AOF.

## Suggested order of work

1. **Today:**
   - Backups (#1).
   - The `force="true"` change in `phpunit.xml` (#3).
   - `composer update` (#2).
2. **Quick bug fixes, about an hour:**
   - Logout (#4).
   - The missing translation key (#5).
   - The empty-scrape guard (#7).
   - Repo matching by owner (#8).
3. **Hardening:**
   - Restrict deploys to `main` (#9).
   - Dockerfile ownership (#10).
   - Sessions driver (#6).
   - Throttle `/health`.
4. **Quality:**
   - `vue-tsc` and `eslint-plugin-vue`.
   - Mobile GLB loading.
   - Splash screen and animation (a11y).
   - Input contrast.
   - hreflang.
5. **Tech debt:**
   - A single source of truth for locales.
   - Align Posts with the module pattern.
   - Remove the Dashboard controller's direct use of module models.
