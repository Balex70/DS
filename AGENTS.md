# DropShipping Project Instructions

## Tech Stack & Architecture
- **Backend**: Laravel `^13`, PHP `^8.3`, Laravel Octane + FrankenPHP, Laravel Sanctum, Spatie Permission, OpenSearch PHP client.
- **Frontend**: Next.js `^16` (App Router), React `19`, TypeScript, Tailwind CSS, shadcn/ui, TanStack Query, next-intl.
- **Databases & Infrastructure**: PostgreSQL `15`, Redis (Cache/Queues), OpenSearch, Docker, Kubernetes (Helm / MicroK8s).

---

## Developer Commands & Task Runner (`Makefile`)

### Local Development (Docker)
- `make up` — Start Docker containers in the background.
- `make stop` — Stop Docker containers.
- `make restart` — Restart containers.
- `make sh-backend` — Open a bash shell in the backend container (`/app`).
- `make sh-frontend` — Open a shell in the frontend container.

### Backend Verification & Quality
- `make backend-test` — Run backend tests (`bin/artisan test`).
- `make testo` — Run a single test file (e.g. `tests/Feature/Services/ProductService/ProductEnrichmentTest.php`).
- `make phpcs` — Run PHP CodeSniffer (`./vendor/bin/phpcs`).
- `bin/artisan migrate` — Run database migrations.
- `make clear-cache` — Clear Laravel config, application cache, routes, and compiled views.

### Frontend Verification & Quality
- `make lint` — Run ESLint inside the frontend container (`npm run lint`).
- `make type-check` — Run TypeScript type checking (`npm run type-check`).
- `make check-release` — Runs `backend-test`, `lint`, `type-check`, and `phpcs`.

---

## Code & Framework Quirks
- **Next.js Version**: Uses Next.js App Router with breaking changes relative to older versions; heed deprecation notices and consult `node_modules/next/dist/docs/` if needed.
- **Backend Entrypoint**: FrankenPHP serves the Laravel app via Octane (`php artisan octane:frankenphp`). Keep service providers and container singletons stateless.
- **Localization**: Frontend utilizes `next-intl` routing and locale/currency parameters.

---

## AI Agent Safety and Development Rules

### Security
- Never read, print, or expose .env files, credentials, API keys, tokens, or private keys.
- Do not modify environment or deployment secrets.
- Do not send project secrets to external services.

### Development
- Inspect existing code before proposing or implementing changes.
- Follow existing project conventions and architecture.
- Use PHPUnit, not Pest.
- Do not introduce new dependencies without approval.
- Do not assume a feature or integration exists without verifying it.

### Git
- Check git status before making changes.
- Never discard or overwrite existing user changes.
- Never commit, push, reset, rebase, or force-push without explicit approval.

### Commands and Operations
- Ask before running database migrations, destructive commands, or deployment operations.
- Never execute production operations without explicit approval.
- Run relevant tests after code changes.
- Report which files were changed and which tests were executed.

## Workflow
- At the beginning of each task, inspect git status and git diff, including untracked files when relevant.
- Never overwrite existing uncommitted changes.
- Work on a dedicated branch for substantial changes.
- Run relevant tests.
- Show me the diff before committing.
- Commit only with my approval.
