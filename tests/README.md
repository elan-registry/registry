# Test Suite Organization

Elan Registry uses a multi-tier test architecture for comprehensive quality assurance.

## Test Directory Structure

```text
tests/
├── unit/                      # Fast tests with mocks (< 1s)
│   ├── cars/                  # Car business logic
│   ├── security/              # Security validation
│   ├── users/                 # User management
│   └── api/                   # API response formatting
│
├── integration/               # Database tests with fixtures (< 5s)
│   ├── Reference/             # Reference data (CarModel)
│   ├── cars/services/         # Car service integration
│   ├── database/              # Database operations
│   ├── transfer/              # Car transfers
│   ├── workflow/              # Multi-step workflows
│   └── api/                   # API endpoints
│
├── Support/                   # Shared test doubles (e.g. FakeDatabase)
│
├── fixtures/                  # Upstream patch files that tests load (e.g. sendinblue/)
│
├── hooks/                     # Shell tests for scripts/ and git hooks
│   └── lib/harness.sh         # Shared pass/fail harness (sourced, not run)
│
├── playwright/                # Browser E2E tests
│   ├── e2e/                   # End-to-end workflows
│   ├── security/              # Security testing
│   ├── navigation/            # Navigation flows
│   └── ui/                    # UI consistency
│
├── bootstrap-unit.php         # Unit test bootstrap (mocks)
└── bootstrap-integration.php  # Integration test bootstrap (database)
```

## Test Categories

### Unit Tests (`tests/unit/`)

**Purpose**: Fast, isolated testing with mocks
**Speed**: < 1 second total
**Database**: None (uses mocks)
**Run**: `composer test:quick` or `composer test:unit`

**Characteristics:**

- Mock DB class for database operations
- No UserSpice framework loaded
- Ideal for TDD and rapid feedback

**Example test suites:**

- `CarRepositoryTest.php` - Car database repository methods (real class, mocked DB boundary)
- `CarValidatorTest.php` - Input validation (model-combination existence is proven in the integration tier — see `CarValidatorModelTest.php`)
- `FileUploadSecurityTest.php` - Upload security

**Mock/fake audit log:** as of 2026-08-10 (#1556), all 66 files in `tests/unit/`
have been individually confirmed to exercise real production code, not a
bootstrap mock/fake standing in for the subject under test.
Issues #1440, #1441, #1444, #1445, #1446, #1554, and #1566 fixed 14 files
found by name-based grepping; #1556 read the remaining 52 and found 8 more reimplementation/
tautology cases, now tracked as #1597–#1604 (targeted at v2.29.2). One
file (`RobotsTxtPolicyTest.php`) has a different honesty gap: it verifies
the repo's `robots.txt` rather than what's actually served, and its own
evaluator is a documented, deliberate simplification (first-matching-group
only, no tie-break) that isn't fully RFC 9309-compliant even against the
repo file alone. `tests/integration/RobotsTxtAsServedTest.php` (#1542)
covers the as-served case with a stricter evaluator instead, living in the
integration tier because it requires live network access. Before assuming a
new `tests/unit/` file is clean by default, check whether it predates this
audit.

### Integration Tests (`tests/integration/`)

**Purpose**: Real database operations and workflows
**Speed**: < 5 seconds total
**Database**: Required (auto-loads fixtures)
**Run**: `composer test:integration` or `composer test:medium`

**Characteristics:**

- Real CarModel class with car_models table
- Real DB class with MySQL connection
- UserSpice framework loaded
- Auto-loads reference data on first run

**Example test suites:**

- `CarModelTest.php` - CarModel reference data queries
- `CarValidatorModelTest.php` - Model validation with real database
- `FactoryRegistryLinkIntegrationTest.php` - Registry Link feature
- `database/` - schema and migration tests. `MigrationSandbox` and
  `MigrationSandboxTestCase` run a migration's `up()` and `down()` against a
  throwaway `elanregi_migtest_*` schema. `MigrationSandboxTest` tests the
  name guard that stops a sandbox run from dropping the shared schema. See
  [`database/migrations/README.md`, "Testing"](../database/migrations/README.md#testing).

`RobotsTxtAsServedTest.php` in this directory is the one exception to the
"database only" characterisation: it additionally performs a live outbound
HTTPS fetch of `https://test.elanregistry.org/robots.txt` (picked up by
`composer test:integration` and `composer test:full`, but not by
`composer test:medium`, which runs only `tests/integration/database`), and it
skips cleanly rather than failing when the network or that host is unreachable.

### Regression Tests (`tests/unit/regression/`)

**Purpose**: Pin specific bug fixes so they cannot silently regress
**Speed**: Fast (same as `tests/unit/`)
**Database**: Mock
**Run**: `composer test:regression`

Regression tests are ordinary unit tests — they load via the same
`tests/bootstrap-unit.php` mocks as the rest of `tests/unit/`, and live under
`tests/unit/regression/` rather than a separate top-level directory. What
distinguishes them is the `#[Group('regression')]` attribute, which
`composer test:regression` filters on (`--testsuite=Unit --group regression`
against `phpunit-unit.xml`).

To add a new one, copy an existing file in `tests/unit/regression/` as a
model — there is no template file anymore. Include these PHPDoc annotations
and the group attribute:

- `@issue {NUMBER}` — the GitHub issue number the test pins
- `@link https://github.com/elan-registry/registry/issues/{NUMBER}`
- `@category` — a short category (e.g. `security`, `regression`, `infrastructure`)
- `#[Group('regression')]` on the class, immediately above the class
  declaration

Name the file `Issue{NUMBER}RegressionTest.php` when it pins a single issue,
or a descriptive `{Name}RegressionTest.php` (e.g.
`EncodeAtOutputRegressionTest.php`) when it covers a cross-cutting concern
that doesn't map to one issue number. A regression test that needs a real
database belongs in `tests/integration/` instead.

### Browser Tests (`tests/playwright/`)

**Purpose**: End-to-end UI testing
**Speed**: Seconds to minutes
**Database**: Live test environment
**Run**: `npm run playwright:test`

**Specialized suites:**

- `:security` - CSRF, XSS, authentication
- `:navigation` - Menu, breadcrumbs, routing
- `:functionality` - Core features
- `:ui` - Visual consistency

## Test Support Helpers (`tests/Support/`)

### `PhpBuiltinServer` — Leak-Proof `php -S` for HTTP Testing

Integration tests that need a real HTTP layer (to access `php://input`, real `$_SERVER` values, and
response headers) use `PhpBuiltinServer` as a shared harness. This centralizes the lifecycle of a
spawned `php -S` process, adds cleanup for servers leaked by previous runs (fatal errors, crashes,
interrupts), and prevents the classic issue where a string command runs under `sh -c`: in the Debian
container `sh` (dash) stays as the parent, so `proc_terminate` kills only `sh` and leaves `php -S`
running forever. (macOS `sh` execs the command, so there it leaks only on a crash.)

**Usage pattern** (from `tests/integration/VerifyCarLandingPageTest.php`):

```php
private static ?PhpBuiltinServer $server = null;
private static string $projectRoot = '';

public static function setUpBeforeClass(): void
{
    parent::setUpBeforeClass();
    self::$projectRoot = dirname(__DIR__, 2);
}

public static function tearDownAfterClass(): void
{
    self::$server?->stop();
    self::$server = null;
    parent::tearDownAfterClass();
}

protected function setUp(): void
{
    parent::setUp();
    $this->requireDatabase();
    $this->exposeTestDatabaseToEnvironment();
    self::$server ??= PhpBuiltinServer::start(self::$projectRoot, self::routerBody());
}

// The router body: PHP source WITHOUT the opening tag.
private static function routerBody(): string
{
    $projectRoot = self::$projectRoot;

    return <<<PHP
    require '{$projectRoot}/vendor/autoload.php';
    \\Dotenv\\Dotenv::createMutable('{$projectRoot}', '.env.test.local')->load();
    chdir('{$projectRoot}/app/verify');
    require '{$projectRoot}/app/verify/verify_car.php';
    PHP;
}

// In a test: self::$server->url('/app/verify/verify_car.php') . '?' . $queryString
```

**Key rules:**

- Router body (`$routerBody`) parameter must **NOT** start with `<?php` — the opening tag is
  supplied by the harness.
- Start the server lazily with `??=` in `setUp()`, after `requireDatabase()`, so a class skipped
  for lack of a DB never spawns one.
- Stop it in `tearDownAfterClass()` with `$server?->stop(); $server = null;`.
- Never hand-roll `proc_open('php -S …')` in a test — always use this harness.

**Tests using this helper:**

- `tests/integration/BrevoWebhookEndpointTest.php` — Brevo webhook endpoint (POST, Authorization
  header, `php://input`)
- `tests/integration/VerifyCarLandingPageTest.php` — Car verification landing page (GET/POST,
  vericode tokens)

**Leak recovery:**

- Router files are `{realpath(tempdir)}/elanreg-phpsrv-{ownerPid}-{nonce}.php`, so the owner is
  recorded in the file name and in the server's command line.
- Each `start()` sweeps first. It kills a server only if it is ours (a `php -S 127.0.0.1:N` whose
  last argument matches that pattern) **and** its owner PID is absent from the same `ps` snapshot,
  then removes router files whose owner is dead. A concurrent run's servers have a live owner, so
  they are left alone. A developer's own `php -S` never matches. If `ps` fails, nothing is killed
  or removed.
- A shutdown hook, registered early in both test bootstraps (ahead of PHPUnit's own handler, which
  can `exit(2)`), stops live servers on a fatal error or `exit()`. After a SIGKILL or an OOM kill, the next run's sweep reclaims them.
- No string ever reaches a shell. The server and the sweep's `ps` and `kill` calls are all spawned
  with array-form `proc_open()`. `stop()` uses `proc_terminate()`, and the sweep runs the `kill`
  binary, not `pkill` or `posix_kill`. Pattern-matching tools can't express the "owner absent from
  the same snapshot" rule, and using the binary keeps one code path.
- Tests: `tests/unit/system/PhpBuiltinServerTest.php` (pure helpers) and
  `PhpBuiltinServerProcessTest.php` (real processes; runs in CI).

### `UserscPageClient` — Session-Aware Requests to a `usersc/` Page

A trait for an integration test that needs a real session and a session-bound CSRF token from a
`usersc/` page (`login.php`, `join.php`). It starts one `PhpBuiltinServer` per test class and
sends requests through a curl cookie jar. Call `startPageClient($page, $remoteAddr)` in `setUp()`,
`stopPageClient()` in `tearDown()`, and `self::stopPageServer()` in `tearDownAfterClass()`. Then
call `$this->request('GET'|'POST', $body)`. To request more pages, pass their paths (from the
project root) as the third argument of `startPageClient()`, and pass one of these paths as the
third argument of `request()`. Examples: `LoginFailureLoggingTest`, `JoinRegistrationClosedTest`,
`LoginFailureHelpTest`.

### `BrevoOverrideStub` — Sweep Leaked Brevo Test Stub

Before v2.30.6, two integration tests (`BrevoWebhookEndpointTest`,
`VerificationToggleEndpointBehaviorTest`) wrote the 6-byte `BrevoOverrideStub::CONTENT` to
`usersc/plugins/sendinblue/override.php`. The tests no longer write it. `brevoReady()` does not
compare `override.php` with the bundled file. So a leaked stub makes the dev site report Brevo as
ready, and `email()` falls back to core PHPMailer. That path is gitignored, so `git status` does
not show a stub that an older run leaked.

The tests that need a ready Brevo save a test API key and use the real plugin files on the
checkout, set up as in
[ENVIRONMENT.md](../docs/development/ENVIRONMENT.md#brevo-plugin-local-setup). If Brevo is still
not ready, these tests fail, and the failure message gives the reason from
`brevoNotReadyReason()`. They fail and do not skip, because a skip exits 0 and would hide a
readiness bug from the pre-push gate. The not-ready tests empty the API key, so they run on every
checkout.

At the start of each integration run, `tests/bootstrap-integration.php` calls
`BrevoOverrideStub::sweep()`. It removes the file only on an exact byte-for-byte match with the
stub, and prints a `NOTE:`. If the stub is present but cannot be removed, the bootstrap prints a
`WARNING:` instead (checked with `BrevoOverrideStub::matches()`).

A real override (a copy of `override.RENAME.php`) and any near-miss such as `"<?php\n\n"`
are never touched: deleting a real override would be far worse than leaving a stub behind. The class
itself prints nothing, so the bootstrap owns the messages. Tests:
`tests/unit/system/BrevoOverrideStubTest.php`.

## Database Fixtures

Integration tests require the `car_models` reference table (plus `settings`
and the `noowner` system account) to be populated. This is provisioning's job,
not the test bootstrap's — see [Test Data Isolation](#test-data-isolation) below.

### Provisioning a Test Schema

```bash
./scripts/provision-schema.sh
```

This applies the vendored stock UserSpice structure, runs `composer migrate`
(which applies the `UpdateSettingsBaselineDefaults`, `RegisterBaselinePermissions`,
and `RegisterNoownerAccount` migrations' ElanRegistry settings defaults,
permissions row, and system account), then `phinx seed:run` for
`CarModelsSeed` (see `database/seeds/`). `tests/bootstrap-integration.php`
verifies these exist on every test run and aborts with a clear message —
pointing at `composer migrate`/`composer seed:run` — if they don't, rather
than silently trying to fix it inline.

### Fixture Requirements by Test

| Test Suite | car_models Required | Auto-loads |
| --- | --- | --- |
| `tests/unit/` | No (uses mocks) | N/A |
| `tests/integration/reference/CarModelTest.php` | Yes | ✅ |
| `tests/integration/cars/services/CarValidatorModelTest.php` | Yes | ✅ |
| Other integration tests | No | N/A |

## Test Data Isolation

Integration tests run against a dedicated, isolated test schema (see #1436).
A **freshly provisioned** schema (`scripts/provision-schema.sh`) starts with no
ambient cars, users, or other rows. Two different lifecycles apply
after that:

- **Per-test fixtures** — anything a test creates (via `createTestUser()`,
  `createTestCar()`, or a direct insert like a `profiles`/`car_transfer_requests`
  row) is torn down after *that test* in `tearDown()`. Every test starts and
  ends with none of its own data left behind.
- **Schema-level reference/config data** — `car_models` is seeded once by
  `composer seed:run` (`database/seeds/CarModelsSeed.php`), then **persists
  across every subsequent run** (it is never torn down). The `noowner`
  system account and `permissions` id=3 row are created once by the
  `RegisterNoownerAccount` and `RegisterBaselinePermissions` migrations. The
  `settings` row (id=1) is created by UserSpice's own install wizard rather
  than a seed. This mirrors a real install, which configures these once, not
  per test. `tests/bootstrap-integration.php` only *verifies* they exist — it
  does not create them itself. Re-running `scripts/provision-schema.sh`
  resets everything, migrations and seeds included.

The `settings` row's ElanRegistry default values are applied by the
`UpdateSettingsBaselineDefaults` migration
(`database/migrations/20260817033111_update_settings_baseline_defaults.php`),
layered over UserSpice's own column defaults. Those values come from the real
ElanRegistry production configuration (`site_name`, `permission_restriction`,
`session_manager`, `req_cap`/`req_num`, `email_login`, etc.), plus the username
lengths (`min_un`/`max_un`). Don't assume a setting *not* covered by that
migration matches production — set it explicitly in your test if it does. A
later migration, `AlignPasswordLengthLimits`, sets the password lengths
(`min_pw`/`max_pw`) and inserts the `us_password_strength` row if it is missing.

Every test must create the fixtures it depends on and must never assume
pre-existing data exists. Tests that relied on ambient data in the old shared
dev database (1590+ cars, 1763+ users) will fail or pass for the wrong reason
against an empty schema.

**Don't** hardcode assumed IDs, grab "whatever exists", or assert on
registry-wide counts:

```php
// Assumes car/user 1 exists, or that a row is "just lying around"
$owner = new Owner($userId = 1);
$row = $this->db->query('SELECT * FROM cars LIMIT 1')->first();
$count = $this->db->query('SELECT COUNT(*) AS c FROM cars')->first();
$this->assertGreaterThan(0, $count->c);
```

**Do** create the fixtures the test needs, then assert against them:

```php
$userId = $this->createTestUser();
$carId = $this->createTestCar($userId, ['chassis' => 'EL12345S']);

$car = $this->db->query('SELECT * FROM cars WHERE id = ?', [$carId])->first();
$this->assertSame($userId, (int) $car->user_id);
```

Use `IntegrationTestCase::createTestUser()` and `createTestCar()`
(`tests/integration/IntegrationTestCase.php`) to create fixture rows — both
generate unique, non-colliding data and are automatically cleaned up in
`tearDown()`.

## Quick Reference

```bash
# Development workflow
composer test:quick              # Fast unit tests only
composer test:medium             # Unit + Integration
composer test:full               # All PHP tests

# Individual suites
composer test:unit               # Unit tests with mocks
composer test:integration        # Integration tests with database
composer test:regression         # Regression tests

# Coverage analysis
composer test:coverage           # HTML coverage report

# Browser tests
npm run playwright:test          # All browser tests
npm run playwright:test:security # Security suite
npm run playwright:test:ui       # UI consistency
```

## CI vs. Local Test Runs, and the `known-broken` Group

`.github/workflows/tests.yml` runs `composer test:quick:ci` and `composer test:regression:ci`
(not plain `test:quick`/`test:regression`) for the CI-blocking check on every PR. Each `:ci`
variant is identical to its base command except it adds one or more `--exclude-group` flags —
both suites support the exclusion identically, so a tagged test is skipped in CI regardless of
which suite it lives in.

**PHPUnit CLI gotcha:** `--exclude-group` does **not** accept a comma-separated list of groups
in a single flag (e.g. `--exclude-group foo,bar` silently excludes nothing, since PHPUnit treats
the whole comma-joined string as one literal group name that matches no test). To exclude
multiple groups, repeat the flag: `--exclude-group foo --exclude-group bar`. Verified empirically
while adding the `requires-upstream-install` group (#1471) — the comma form ran the excluded
test anyway with no error or warning, so this is easy to get wrong silently.

**Second CLI gotcha — CLI exclusions *replace* XML ones:** `phpunit-integration.xml` declares
`<groups><exclude>` for `live-network` (tests making real outbound HTTP calls — `LocationServiceTest`'s
live methods, `RobotsTxtAsServedTest`, `VendorBootstrapMapsScriptTest`) and `known-broken`. In
PHPUnit 12 and 13 any `--exclude-group` passed on the command line **replaces** that XML list entirely
rather than adding to it (`vendor/phpunit/phpunit/src/TextUI/Configuration/Merger.php:1063-1069`),
so a `--exclude-group known-broken` on an integration run would silently re-enable `live-network`.
That is why the integration composer scripts pass no `--exclude-group` at all and rely on the XML
— only the `phpunit-unit.xml` scripts (`test:quick:ci`, `test:regression:ci`) use the flag, and
`phpunit-unit.xml` has no `<groups>` block for them to clobber. To run an excluded group
deliberately, opt it back in with `--group`, which is unaffected:

```bash
vendor/bin/phpunit -c phpunit-integration.xml --group live-network
```

**Why this exists:** landing a new CI gate (`#1437`) should never be blocked indefinitely by
an unrelated, already-tracked, pre-existing bug — but a bypass that's silent or permanent is
worse than no gate at all. The `known-broken` group is the explicit, visible, temporary
escape hatch:

- Tag an affected test method with `#[Group('known-broken')]` **plus** an inline comment
  citing the tracking issue, e.g. `// #1470 — fails on Linux CI, root cause under investigation`.
  **This comment format is load-bearing, not just documentation** — `/finish-milestone`'s
  Step 3.5 greps for the tag and parses the issue number out of that free-text `// #NNN — ...`
  comment to check whether it's still open. A tag added without a `#NNN` reference in that
  exact form will silently defeat that check.
- `composer test:quick`/`composer test:regression` (the default local/dev commands, and each
  `:ci` variant's superset) still run and report these failures — nobody loses visibility locally.
- Only the `:ci` variants (the CI-blocking commands) skip them, and only until the tracking
  issue is resolved and the tag is removed.
- `/finish-milestone` checks for any remaining `known-broken`-tagged tests and asks for
  explicit confirmation before finishing a milestone with known-excluded tests still present
  — this prevents the escape hatch from silently becoming permanent.

Do not use this group for a test you simply don't feel like fixing right now — it exists
specifically for "this genuinely needs investigation, is tracked, and shouldn't block an
unrelated PR" scenarios, discovered in practice when `tests.yml` first ran on a clean Linux
CI checkout and surfaced pre-existing macOS-vs-Linux behavior differences invisible to local
development.

## The `requires-upstream-install` Group — a Different Concept From `known-broken`

A second `--exclude-group` tag exists in `test:quick:ci`: `requires-upstream-install`. Unlike
`known-broken`, this is **not** a temporary bypass for a tracked, resolvable bug — it's a
permanent, environment-conditional classification for a test that structurally cannot assert
anything without a real local UserSpice install (e.g. `SecurityHeadersTest::testUpstreamScriptHashesMatchActualFiles()`,
which verifies CSP hashes against gitignored, environment-local upstream files that never
exist in a fresh checkout — see CLAUDE.md's Template Customization Rules for why those files
aren't tracked).

- Not tied to any GitHub issue, not expected to ever be "resolved" or removed.
- Such a test must `markTestSkipped(...)` with a clear reason when its required local files are
  absent, rather than silently completing with zero assertions (PHPUnit reports a zero-assertion
  test as "risky," not "skipped" — risky tests don't fail the build by default and are easy to
  miss in CI output; an explicit skip is visible and self-explanatory).
- `composer test:quick`/`composer test:regression` (no `:ci` suffix) still run these tests, so a
  developer with a full local UserSpice install gets real verification when running the full suite.
- `composer test:quick:no-upstream` also leaves this group out. `scripts/setup.sh --basic`
  runs it, because that level has no UserSpice files.
- The pre-commit hook leaves this group out when `users/includes/user_spice_ver.php` is missing.
- `/finish-milestone`'s known-broken check does **not** apply to this group — there's nothing to
  resolve or report on, it's a standing, intentional environment split.

## The `setup-script` Group — Slow Tests of `scripts/setup.sh`

`SetupScriptTest` runs `scripts/setup.sh` many times in a fake clone. This takes less than a
minute in the app container, but some minutes on macOS.

- The pre-commit hook excludes the group unless one of these files is staged: `scripts/setup.sh`,
  `scripts/lib/setup-*.sh`, `scripts/setup/`, the test, `tests/Support/SetupFixture.php`,
  `tests/fixtures/setup/` or `.githooks/pre-commit`.
- `composer test:quick`, `composer test:quick:no-upstream` and CI (`test:quick:ci`) run the group.
- To run only this group: `vendor/bin/phpunit -c phpunit-unit.xml --group setup-script`

## The `regression` Group Exclusion in `test:quick:ci` — Keeping the Two CI Steps Disjoint

A third `--exclude-group` tag exists in `test:quick:ci`, but for a different reason than either
group above: `regression`. Since `tests/unit/regression/` is a subdirectory of `tests/unit/`,
`test:quick:ci`'s `Unit` testsuite would otherwise run every regression test a second time —
`.github/workflows/tests.yml`'s dedicated "Run regression tests" step (`composer
test:regression:ci`) already covers them via `--group regression`. Excluding the group from
`test:quick:ci` keeps the two CI steps disjoint, the same way `tests/regression/` and `tests/unit/`
were disjoint directories before #1559 collapsed them together. `composer test:quick` (no `:ci`
suffix, the local/dev command) does **not** exclude this group — locally, one full run of
`tests/unit/` is expected to include everything under it, and running the regression subset
redundantly costs a developer nothing the way a second CI job would.

## Writing New Tests

### Unit Test Example

```php
<?php declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use ElanRegistry\Car\CarValidator;

final class MyValidatorTest extends TestCase
{
    private CarValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new CarValidator();
    }

    public function testValidatesInput(): void
    {
        // Model-combination validation needs a real car_models row — that
        // check is only meaningful in the integration tier (see
        // CarValidatorModelTest.php). Unit tests exercise everything else
        // validateAndSanitizeFields() does.
        $result = $this->validator->validateAndSanitizeFields([
            'chassis' => 'ABC123',
        ], false);

        $this->assertArrayHasKey('chassis', $result);
    }
}
```

### Integration Test Example

```php
<?php declare(strict_types=1);

namespace Tests\Integration\Reference;

use PHPUnit\Framework\TestCase;
use ElanRegistry\Reference\CarModel;

/**
 * @group integration
 * @group reference-data
 */
class MyCarModelTest extends TestCase
{
    private CarModel $carModel;

    protected function setUp(): void
    {
        // Real CarModel with database
        // car_models table populated by CarModelsSeed during provisioning
        $this->carModel = new CarModel();
    }

    public function testQueriesDatabase(): void
    {
        $models = $this->carModel->getAll();
        $this->assertGreaterThanOrEqual(20, count($models));
    }
}
```

## Troubleshooting

### Integration Tests Fail with "car_models table is empty"

**Solution:**

```bash
./scripts/provision-schema.sh
```

`composer seed:run` alone targets whatever `.env` (not `.env.test.local`) points
at — the app/dev database, not the test schema — so it's not a safe substitute
here.

### Unit Tests Access Real Database

**Problem**: Unit test is marked `@group integration` but in `tests/unit/`

**Solution**: Move to `tests/integration/` or remove database dependency and use mocks.

### Suite Dies with "Allowed memory size of … bytes exhausted"

**Problem**: The run stops with "Premature end of PHP process" and prints no
summary line, usually inside an unrelated test.

**Cause**: Each suite runs in one PHP process (`processIsolation="false"`), and
the unit suite's memory peaks at about 128MB, right at PHP's default 128M
limit. Whichever test happens to be running when a small allocation tips it
over dies. The test itself isn't the problem.

**Solution**: All three PHPUnit configs (`phpunit.xml`, `phpunit-unit.xml`,
`phpunit-integration.xml`) set `memory_limit` to `512M` in their `<php>` block,
so this shouldn't recur (#2134). PHPUnit applies that value with `ini_set()`,
so it overrides both `php.ini` and any `php -d memory_limit`. The configs are
therefore the one place to change it; don't add `-d memory_limit` to composer
scripts or hooks. 512M is about 4x the current peak and matches PHPStan's
`--memory-limit`.

`tests/unit/regression/Issue2134RegressionTest.php` fails if any
`phpunit*.xml` loses the setting or the configs disagree. If the suite ever
outgrows 512M, check for a genuine leak first. PHPUnit prints the peak on
every run, so growth shows up there long before a fatal. Then raise the value
in every config together.

### Deprecations Fail the Run

**Problem**: The run ends with `Deprecations: 1` and exits non-zero, but no
test failed. Or the run stops with "Error in bootstrap script" and "A committed
file raised a deprecation".

**Cause**: A PHP deprecation in project code once printed output before the
response headers and broke responses (#2490), and the run still passed. Now
these deprecations fail the pre-commit hook, the pre-push hook and CI (#2491):

- **During a test.** All three PHPUnit configs set `failOnDeprecation="true"`.
  Each `<source>` lists every PHP file tracked in git outside `tests/`, so a
  deprecation that a test or tracked code raises fails the run.
- **While a bootstrap loads a file.** PHPUnit does not see these.
  `tests/Support/BootstrapDeprecationGuard.php` wraps the bootstrap requires
  and stops the run with the file and line. The integration bootstrap cannot
  see code after the `ipCheckBan()` failure in `users/init.php` (#2749). A
  test that runs that code still fails on its deprecation.

Each `<source>` element also sets `ignoreIndirectDeprecations="true"`. A
deprecation that untracked upstream code (`users/` except its tracked files,
untracked `usersc/plugins/`, `vendor/`) raises when upstream code calls it
does not fail the run, because this repo cannot fix that code. The bootstrap
guard ignores untracked files for the same reason. For `E_USER_DEPRECATED`, its
rule is narrower than the PHPUnit rule. During a test, PHPUnit also fails a
`trigger_error()` deprecation that an untracked file raises when tracked code
calls it. The guard ignores that case. For an engine deprecation
(`E_DEPRECATED`), both use only the file that raises it.

**Solution**: For a test-time failure, run the failing suite with
`--display-deprecations` to see the file and line. A bootstrap failure prints
them. Fix the code. Do not remove the attributes or the guard. When you commit
PHP in a new directory or a new root file, add it to `<source>` in every
`phpunit*.xml`. `tests/unit/regression/Issue2491RegressionTest.php` fails if
a config loses an attribute or does not cover a tracked file.

## See Also

- [TESTING.md](../docs/testing/TESTING.md) - Comprehensive testing guide
- [PLAYWRIGHT_E2E.md](../docs/testing/PLAYWRIGHT_E2E.md) - Browser testing details
- [CODING_STANDARDS.md](../docs/development/CODING_STANDARDS.md) - Code quality standards
