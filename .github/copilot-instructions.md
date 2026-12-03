# Copilot Agent Instructions for Teams Module

## Repository Overview

**Teams** is an Omeka S module that enables global administrators to organize work by controlling resource visibility and user permissions through teams and roles. Users see only resources relevant to their team and role assignments.

### Core Functionality
- **Team-based Organization**: Users, sites, and resources (items, media, assets, item sets, resource templates) are organized into teams
- **Team Roles**: Additive/subtractive permission overlays on top of core Omeka S roles, allowing fine-grained control within teams
- **Visibility Control**: Users only see resources associated with their current team
- **Global Admin Controls**: Global toggles for site creation and user management permissions
- **Soft Delete**: Resources shared across teams move to 'Trash' rather than being permanently deleted
- **Safe to Disable**: Module can be turned off without breaking the Omeka installation

## Technical Details

### Repository Type
Omeka S Module (PHP-based)

### Languages and Frameworks
- **PHP**: Primary language for Omeka S modules
- **Laminas Framework** (formerly Zend): Routing, forms, dependency injection
- **Doctrine ORM**: Database entity management and queries
- **HTML/PHTML**: View rendering and templates
- **JavaScript**: Asset interactions (limited use)

### Repository Structure

#### Root Directory
```
.
├── Module.php              # Main module class and event handlers
├── README.md               # User-facing documentation
├── LICENSE                 # Apache 2.0 license
├── config/                 # Configuration files
│   ├── module.config.php   # Routes, navigation, services, ACL
│   └── module.ini          # Module metadata
├── src/                    # Source code
│   ├── Api/                # API adapters
│   ├── Controller/         # Request handlers
│   ├── Entity/             # Doctrine entities
│   ├── Form/               # Laminas form definitions
│   ├── Job/                # Background jobs
│   ├── Mvc/                # MVC customizations
│   ├── Service/            # Service factories
│   └── View/               # View helpers
├── view/                   # Template files
│   ├── teams/              # Team-specific views
│   └── common/             # Shared templates
├── asset/                  # CSS, JavaScript, images
├── data/                   # SQL migrations and data files
├── test/                   # PHPUnit suite (TeamsTest namespace)
│   ├── bootstrap.php       # Reinstalls Omeka + Teams in omeka_test each run
│   └── TeamsTest/          # Unit/, Db/, Http/ suites + base classes
├── bin/                    # Docker-backed dev commands (check, test, cs, stan, lint)
└── docker/                 # Omeka S + MySQL stack used by bin/ and CI
```

#### Key Files
- **Main Configuration**: `config/module.config.php` - Routes, navigation, services, ACL resources
- **Forms**: `src/Form/ConfigForm.php`, `src/Form/Element/RoleSelect.php`, etc.
- **Entities**: `src/Entity/Team.php`, `src/Entity/TeamUser.php`, `src/Entity/TeamResource.php`, etc.
- **API Adapters**: `src/Api/Adapter/TeamAdapter.php` and related adapters
- **Controllers**: `src/Controller/UpdateController.php`, `src/Controller/AddController.php`, etc.
- **Views**: `view/teams/index/resources.phtml`, `view/teams/partial/team-form-no-id.phtml`, etc.

## Code Quality and Standards

### Coding Standards
**Always seek improvement over existing code.** Follow these principles:

1. **Refactor and Clean**: Remove code smells, improve structure, prefer clean idiomatic Omeka S code—even if not strictly required for the task
2. **Upstream Omeka S is canonical**: The upstream Omeka S implementation and coding style are the canonical reference for how this module should be written. Emulate best practices from:
   - Main Omeka S repository: [omeka/omeka-s](https://github.com/omeka/omeka-s)
   - Official Omeka S modules: [omeka-s-modules](https://github.com/omeka-s-modules/)
   - Official Omeka S themes: [omeka-s-themes](https://github.com/omeka-s-themes/)
3. **Treat Existing Local Code as Suspect**: Code already in this repository is not a reference for best practices and must not be copied just because it is the existing pattern. Much of it predates the effort to align with upstream conventions (for example, reaching for `Doctrine\ORM\EntityManager` directly in view helpers and services instead of going through the Omeka API, as `SitePermissionManager` now does). When existing code conflicts with upstream Omeka S patterns, the existing code is wrong and should be corrected, not emulated.
4. **Follow the Boy Scout Rule**: Leave code better than you found it

### PHP Standards
- Follow PSR-12 coding standards where applicable
- Use proper type hints and return types
- Document complex logic with inline comments only where strictly needed; comments must describe the current code, never reference previous versions or prior fixes
- Class and method docblocks follow Python/Google style: a single summary sentence, followed by an optional blank line and longer description, `Args:`/`Returns:`/`Throws:` sections where appropriate, and `@param`/`@return` PHPDoc tags for type information
- Prefer dependency injection over global state
- Use Omeka S service manager patterns

### Laminas/Zend Patterns
- Forms should extend `Laminas\Form\Form` or appropriate Omeka S base classes
- Use form fieldsets for reusable form components
- Controllers extend `Laminas\Mvc\Controller\AbstractActionController`
- Use view helpers for reusable view logic

### Doctrine Best Practices
- Entities should be in `src/Entity/` namespace
- Use annotations for ORM mapping
- Prefer DQL or QueryBuilder over native SQL
- Follow repository pattern where appropriate

## Build, Validation, and Testing

All PHP tooling runs inside the Docker stack in `docker/`; the host needs only
Docker. Never install PHP tools on the host or add dev dependencies to
`composer.json`: tests run on Omeka S's own dev toolchain (PHPUnit 9,
laminas-test, php-cs-fixer), as upstream modules do.

### The acceptance gate — always run before finishing

```bash
bin/check     # lint + architecture rules + coding standards + PHPStan + full PHPUnit suite; must exit 0
```

Individual steps:

```bash
bin/lint                    # php -l on every module PHP file
bin/arch                    # no new entity-manager use outside src/Api/Adapter (allow-list: .arch-allowlist)
bin/coverage --diff <base>  # coverage report, plus coverage of the lines changed since <base>
bin/cs                      # php-cs-fixer dry run (Omeka S core's rule set)
bin/cs --fix                # apply coding standards
bin/stan                    # PHPStan level 5 against PHP 8.1, with baseline
bin/test                    # all suites; e.g. --testsuite unit|db|http, --filter Name
bin/exec <cmd>              # run a command in the Omeka container (cwd: Omeka root)
```

Each checkout (including each git worktree) gets its own Compose project and
database, so parallel checkouts don't collide. Every `bin/test` run wipes and
reinstalls the `omeka_test` database.

### Rules for the gate
- Never weaken the gate to make it pass: don't add entries to
  `phpstan-baseline.neon` or `.arch-allowlist` for new code, don't skip or delete tests, don't
  loosen `phpunit.xml.dist` or `.php-cs-fixer.dist.php`. When you fix a
  baselined error, regenerate with `bin/stan --generate-baseline`.
- Support PHP 8.1: no PHP 8.2+ features (e.g. constants in traits, readonly
  classes, DNF types).
- No `addCsrf()` calls — Omeka S adds CSRF to all forms automatically.

### Test suite layout (mirrors Omeka S core's `application/test`)

| Suite | Base class | Use for |
|---|---|---|
| `test/TeamsTest/Unit` | `Omeka\Test\TestCase` | Pure logic with mocked collaborators (services, diffing, ACL rules) |
| `test/TeamsTest/Db` | `TeamsTest\DbTestCase` | Real application + database: API adapters, event listeners, sync; one rolled-back transaction per test |
| `test/TeamsTest/Http` | `TeamsTest\HttpControllerTestCase` | Full MVC dispatch: controllers, injected admin UI, ACL denials |

Both DB and HTTP bases start each test logged in as the global admin and share
the `TeamsTest\Fixtures` helpers (`createUser`, `createTeam`, `createTeamRole`,
`addUserToTeam`, `createSite`, `login`, `clearEntityManager`, ...). Prefer
driving behaviour through `$this->api()` (the Omeka API manager), as real
requests do. Name tests after behaviour (`testRemovingSiteFromTeamRevokesSitePermission`).

### Refactoring rule: characterise first
Before moving or rewriting behaviour, make sure tests pin the current
behaviour through the public API (or HTTP). A refactor must not change
behaviour; if a characterisation test reveals a bug, record it rather than
silently fixing it in the same change.

## Architecture and Design

### Critical Design Constraint
**The module must be safely turn-offable**: Users should be able to disable the Teams module without breaking their Omeka S installation. This means:
- Synchronize relationships with core Omeka features where they exist (e.g., item-site relationships, user default sites)
- Avoid hard dependencies that would cause errors when module is disabled
- Gracefully degrade functionality

### Target Architecture (refactor in progress on `refactor/v5`)

The module is being refactored from a 2,700-line `Module.php` toward a
"thin shell, service core" design. New and moved code must follow it:

- **`Module.php`**: lifecycle (install/upgrade/uninstall), config form,
  `onBootstrap` (ACL via `AclRuleManager`), and `attachListeners()`.
  Render-only hooks (echo a partial, add a tab; at most ~5 lines, no entity
  manager, no API calls, no branching on data) may stay inline.
- **`src/Listener/`**: any handler that makes decisions (branches on data,
  writes, checks permissions) lives in a listener class grouped by concern.
  Listeners only translate the event and call services. Wire them lazily so
  they are instantiated only when their event fires.
- **`src/Service/`**: domain logic with constructor-injected dependencies:
  `TeamContext`, `TeamVisibilityQuery`, `TeamMembershipService`,
  `TeamUserService`, `TeamPermissionChecker`, `CoreProjectionSync`,
  `AclRuleManager`.
- **Persistence**: inside `api.hydrate.*` listeners, persist related entities
  via the adapter's entity manager and never flush (core's write commits them
  atomically). Everywhere else (controllers, jobs, `api.execute.post`), write
  through `Omeka\ApiManager`. The entity manager is otherwise used only in
  API adapters.
- **Teams is canonical for team-derived core state** (`item_site`,
  `site_permission`, `default_item_sites`). `CoreProjectionSync` is the single
  writer of those core tables, triggered from the Teams API adapters, so core
  tables are always valid if Teams is turned off.
- **Visibility** is a workspace scope (decluttering), not a security
  boundary; enforcement lives in `TeamVisibilityQuery`. Do not change
  visibility semantics during the refactor.
- **Request keys** are being normalised to `o-module-teams:*`; legacy keys
  (`team`, `add_team`, `remove_team`, ...) stay accepted with a deprecation
  warning for one major version.
- **Optional integrations** (e.g. the Collecting module) are attached only if
  that module is active.

### Key Architectural Patterns

#### MVC Structure
- **Models**: Doctrine entities in `src/Entity/`
- **Views**: PHTML templates in `view/teams/`
- **Controllers**: Action controllers in `src/Controller/`

#### Routing
Configured in `config/module.config.php` using Laminas routing:
- Literal routes for fixed URLs
- Segment routes for parameterized URLs

#### Forms
- Form classes in `src/Form/`
- Form elements in `src/Form/Element/`
- Form factories in `src/Service/Form/`
- Fieldsets for reusable form components

#### API Layer
- Custom API adapters extend Omeka S adapter classes
- Located in `src/Api/Adapter/`
- Provide CRUD operations for team entities

#### Event System
- Module hooks into Omeka S events via `Module.php`
- Event handlers modify behavior (filtering queries, checking permissions, etc.)

### Database Entities
- `Team`: Core team entity
- `TeamUser`: User-team-role relationships
- `TeamResource`: Resource-team relationships
- `TeamSite`: Site-team relationships
- `TeamRole`: Custom role definitions
- `TeamResourceTemplate`, `TeamAsset`: Additional resource type mappings

## Known Issues and TODOs

### TODO Items in Codebase
The codebase contains numerous TODO markers indicating areas for improvement. **Copilot agents should flag, document, and prioritize remediation** of these issues:

#### Controller Refactoring Needed
- `src/Controller/UpdateController.php`: Multiple TODOs for refactoring form handling, simplifying data retrieval, and cleaning up view data
- `src/Controller/AddController.php`: Form creation and asset handling need improvement

#### API Improvements
- `src/Api/Adapter/TeamAdapter.php`: Should use Doctrine native queries instead of custom query building; sorting needs implementation
- `src/Api/Adapter/AbstractTeamEntityAdapter.php`: Missing method implementations

#### Entity Completion
- `src/Entity/TeamResource.php`: Missing `getResourceName()` implementation

#### General Patterns
- PHPStan baseline (`phpstan-baseline.neon`) lists known defects, e.g. adapter batch methods missing return statements and an undefined `buildQueryMultipleValuesItself()` call in `QueryBuilderTrait`
- Many `//TODO (refactor)` comments indicate code that works but needs structural improvement
- Multiple `//TODO (emulate)` comments mark patterns that should be copied elsewhere
- Look for opportunities to consolidate duplicated code

### Code Quality Flags
When working in this codebase, watch for and address:
- Repeated patterns that could be extracted into reusable methods
- Complex controller actions that could be simplified by moving logic to services
- Missing error handling
- Unclear variable names or magic values
- Opportunities to use Omeka S/Laminas built-in features instead of custom code

## Agent Best Practices

### Trust This Document
**This onboarding document is your primary reference.** Only search or explore the codebase when:
- This document is incomplete or unclear on a specific topic
- You need specific implementation details not covered here
- You're looking for existing patterns to emulate

### Boy Scout Rule
**Always leave the repository better than you found it:**
- Fix code smells when you encounter them
- Improve naming and structure
- Add missing documentation
- Consolidate duplicated code
- Document your improvements in commit messages

### Recommend Improvements
When working on tasks, consider recommending:
- Additional characterisation or regression tests
- Documentation improvements
- Refactoring opportunities

### Respect the Omeka S Ecosystem
- This module operates within Omeka S and must respect its conventions
- Changes should be compatible with Omeka S upgrade paths
- Follow Omeka S security best practices
- Respect Omeka S event system and service manager patterns

## Living Document

**This is a living document** that should be maintained collaboratively. As the repository evolves:
- Update this file to reflect new patterns and practices
- Add new sections as the architecture changes
- Remove outdated information
- Keep examples current

### Meta Notes
If a file named `meta-notes-on-building-coding-agent-instructions.txt` exists in this repository, **ignore it**. That file is for internal documentation purposes and not relevant to code development tasks.

## Quick Reference

### Common Tasks

#### Adding a New Entity
1. Create entity class in `src/Entity/`
2. Add Doctrine annotations for ORM mapping
3. Create API adapter in `src/Api/Adapter/`
4. Register adapter in `config/module.config.php`
5. Update database schema in `data/` if needed

#### Adding a New Form
1. Create form class in `src/Form/`
2. Create form factory in `src/Service/Form/`
3. Register factory in `config/module.config.php` service manager
4. Use form in controller action
5. Create view template in `view/teams/`

#### Adding a New Route
1. Add route configuration to `config/module.config.php`
2. Create controller action method
3. Create view template
4. Update navigation if needed (in `module.config.php`)

### Useful Omeka S Resources
- [Omeka S Developer Documentation](https://omeka.org/s/docs/developer/)
- [Omeka S GitHub Repository](https://github.com/omeka/omeka-s)
- [Laminas Documentation](https://docs.laminas.dev/)
- [Doctrine ORM Documentation](https://www.doctrine-project.org/projects/orm.html)

---

**Remember**: Code quality matters. Take pride in making this codebase better with each change.
