# Docker development and test environment

All PHP tooling for this module (lint, coding standards, static analysis,
tests) runs inside this stack, so the host needs only Docker. The `bin/`
scripts at the repository root wrap it.

## What it provisions

- Omeka S `v4.2.1` (override with `OMEKA_VERSION`), installed **with its dev
  dependencies**: PHPUnit 9, laminas-test, and php-cs-fixer, exactly as
  upstream Omeka S and its modules use them
- PHP 8.3 CLI (override with `PHP_VERSION`, e.g. `8.1`) with pcov and PHPStan
- MySQL 8 with two databases: `omeka` (manual use) and `omeka_test` (wiped
  and reinstalled by every PHPUnit run)
- This module bind-mounted at `modules/Teams`, installed and active

The image is tagged `teams-omeka:<omeka>-php<php>` and shared by every
checkout; each checkout (e.g. each git worktree) gets its own Compose
project and database, named from its path, so several can run at once.

## Everyday commands

```bash
bin/up            # build if needed, start, install Omeka + Teams
bin/check         # the acceptance gate: lint + cs + stan + test
bin/test          # PHPUnit; e.g. bin/test --testsuite unit, bin/test --filter Foo
bin/cs [--fix]    # coding standards (Omeka's php-cs-fixer rules)
bin/stan          # PHPStan
bin/lint          # php -l on every module PHP file
bin/exec <cmd>    # run a command in the Omeka container (cwd: Omeka root)
bin/down          # stop and delete this checkout's stack and database
```

Every command starts the stack first if needed.

## Browsing the admin UI

The base Compose file publishes no host ports. To browse, add the ports
override (defaults: 8080 for HTTP, 3307 for MySQL; override with
`TEAMS_HTTP_PORT` / `TEAMS_DB_PORT`):

```bash
docker compose -f docker/docker-compose.yml -f docker/compose.ports.yml up -d
```

then open <http://localhost:8080/admin>. Test-only credentials:

- Email: `admin@example.com`
- Password: `TeamsTestPass123!`

## Tests

The suite (`phpunit.xml.dist`, `test/`) follows Omeka S core's layout and
tiers:

- `test/TeamsTest/Unit` — pure unit tests (`Omeka\Test\TestCase`)
- `test/TeamsTest/Db` — against the real application and database
  (`TeamsTest\DbTestCase`; one transaction per test, rolled back)
- `test/TeamsTest/Http` — full MVC dispatch (`TeamsTest\HttpControllerTestCase`)

`test/bootstrap.php` drops `omeka_test`, installs a fresh Omeka S schema, and
installs Teams on every run.

## Notes

- The database volume predates `omeka_test` if it was created before that
  database was added; run `bin/down` once to recreate it.
- The credentials above are intentionally fake and for local/CI use only.
