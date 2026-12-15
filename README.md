# Portfolio

Source code of [alaakhalil.dev](https://alaakhalil.dev), a bilingual portfolio with its own content management dashboard.

## Features

**Public site**

- French and English, with automatic language detection and a remembered choice
- Light and dark themes, designed separately and responsive down to mobile
- Server-rendered pages, so the essential content works without JavaScript or WebGL
- Optional, lazy-loaded Three.js journey scene, with a layout that does not need 3D
- Project pages and case studies, skills map, GitHub and GitLab contribution grids
- Short posts and public GitHub activity, synced hourly
- Contact form with anti-bot protection; email and phone stay out of the HTML source
- SEO metadata and sitemap

**Dashboard**

- Single-administrator CMS built with Vue 3 and Inertia, with no public registration
- Content management, homepage section toggles, account panel with sessions and login history

**Security and operations**

- Login lockout, password reset, Content Security Policy and security headers
- CI with tests, static analysis, dependency audits, Semgrep and Trivy
- Docker production stack, SSH deployment, `/health` endpoint, optional Sentry error tracking

## Stack

| Area     | Tools                                                   |
| -------- | ------------------------------------------------------- |
| Backend  | PHP 8.3+, Laravel 13                                    |
| Frontend | Blade, Vue 3, Inertia, TypeScript, Three.js             |
| Styling  | CSS, Tailwind CSS 4                                     |
| Data     | PostgreSQL 17, Redis 7.4                                |
| Tooling  | Vite 8, PHPUnit, PHPStan, Pint, ESLint, Playwright      |
| Hosting  | Docker, Nginx, Caddy                                    |

## Project structure

```text
app/         Application core: authentication, security, console commands
Modules/     Domain modules: Career, Contact, GitHubActivity, Portfolio, Portfolio3D,
             Posts, Profile, Projects, Settings, Skills, ActivityLog
resources/   Blade views (public site), Vue pages (dashboard), scripts and styles
database/    Migrations, factories and seeders
docker/      PHP, Nginx and Caddy configuration
tests/       Feature, unit and browser tests
```

Each module owns its business rules and data. The public site only reads published content through each module's reader classes.

## Local development

Requirement: Docker with Compose.

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose up -d --force-recreate
docker compose exec app php artisan migrate --seed
docker compose exec app npm ci
docker compose exec app npm run build
docker compose exec app php artisan admin:provision
```

The site runs on <http://localhost:8080> and outgoing mail is caught by Mailpit on <http://localhost:8025>.

## Quality checks

```bash
composer check-platform-reqs   # the image tests are skipped without ext-gd
php artisan test
vendor/bin/pint --test
composer analyse
npm run lint
npm run stylelint
npm run build
npm run test:e2e
```

The PHP tests always run on in-memory SQLite (forced in `phpunit.xml`), so they are safe inside the dev container and
never touch the development database. CI runs them against PostgreSQL and Redis with `phpunit.ci.xml`.

The browser tests need a running application with test data. See [the CI workflow](.github/workflows/ci.yml) for the exact setup.

## Deployment

`compose.prod.yaml` defines the production stack. Start from `.env.production.example`. After the quality workflow passes on `main`, [the deploy workflow](.github/workflows/deploy.yml) connects to the server over SSH and runs `scripts/deploy.sh`, which builds, migrates, checks `/health` and restores the previous release if the check fails. Database migrations are not rolled back.

## Credits

3D car model: [Mercedes Amg GT roadster](https://sketchfab.com/3d-models/mercedes-amg-gt-roadster-30255e1d942a455e970e7c776998f695) by [RES1N](https://sketchfab.com/Resinnnn), licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/), compressed for the web.
