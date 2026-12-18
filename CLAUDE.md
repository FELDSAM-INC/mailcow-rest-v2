# mailcow REST API v2

@AGENTS.md

Contract-first REST API for mailcow-dockerized. Laravel 13 (PHP 8.3+), MariaDB (upstream mailcow
schema), Redis. Base path `/api/v2`. The Vue web app lives in a separate repo
(`../mailcowui-ng`) and consumes this API's released contract.

**Read first**: `.specify/memory/constitution.md`. Its non-negotiables:
- The OpenAPI spec in `api/` is the source of truth.
- Upstream mailcow tables are never migrated.
- Every upstream write goes through `app/Services/` and reproduces the legacy side effects.
- Lists return `{data, meta}`, errors are RFC 9457 problem+json, and write codes are 201/200/204.
- Tests come first and run on MariaDB with the real schema.

**Legacy reference**: `source_code/` (untracked symlink to a mailcow-dockerized checkout). Business
logic is in `source_code/data/web/inc/functions.*.inc.php` and the schema in
`source_code/data/web/inc/init_db.inc.php`. `docs/legacy-inventory.md` summarises the parity
surface. Never modify `source_code/`.

**Roadmap**: `docs/roadmap.md`.

**Development** (decided in `specs/001-auth-sessions-api-keys/plan.md` and `research.md`):
- Everything runs in the Docker dev stack (`compose.yaml`: php-fpm 8.5, nginx, MariaDB 10.11, Redis
  7.4.11). The host PHP is too old. Before a push, run the tests of what you changed
  (`docker compose run --rm app vendor/bin/phpunit <path>` after
  `tests/bin/prepare-database.sh restv2_test`), then `vendor/bin/pint --test` and
  `vendor/bin/phpstan analyse`. The whole suite (`composer test`, about half an hour) is CI's job,
  on every supported schema and in parallel parts; run it locally only for a change that reaches
  everything, and never two runs at once on the same database (constitution, "Short feedback
  loops"). Timing tests (`#[Group('performance')]`) are left out of `composer test`; run
  `composer test:performance` on an otherwise idle machine.
- Tests load `tests/fixtures/schema/<release>.sql`, which `scripts/schema/generate-fixture.sh`
  generates from upstream's own `init_db_schema()`. Never use `RefreshDatabase`, `migrate:fresh` or
  `db:wipe`: they drop mailcow's tables.
- API-owned tables use the prefix `restv2_` (including `restv2_migrations`), and API-owned Redis
  keys use `restv2:`. Problem types are `/api/v2/problems/<name>`, documented in
  `docs/problems.md`.
- Lint the contract with `npx --yes @redocly/cli@2.64.1 lint api/openapi.yaml`.
- A change to `.github/workflows/` is covered by tests that pin the jobs and what publishing
  depends on: run `node --test scripts/security/*.test.mjs scripts/ci/*.test.mjs
  scripts/contract/*.test.mjs` before pushing it. A new schema fixture makes CI's Contract job run
  `scripts/legacy/check-handoff-assumptions.sh <release>` against that upstream tag; run it too.
- The compose project is `restv2`; nginx serves `http://127.0.0.1:18080/api/v2/` and MariaDB and
  Redis publish no host ports. Every test request and response is validated against
  `build/contract/openapi.json` (`tests/TestCase.php`); test-only routes go under `/api/v2/__testing/`.
- `tests/feature-registry.json` lists the implemented features, their operations and problem types,
  and `pendingOperations`. The coverage check and `RoutesMatchContractTest` use it: remove operations
  from `pendingOperations` when they land, and add a feature when its implementation starts.
