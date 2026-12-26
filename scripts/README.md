# Scripts Directory

Utility scripts for the Elan Registry project.

## Build

### build.js

Minifies first-party JS and CSS using esbuild. Invoked via `npm run build` — run
after editing any source file under `app/assets/js/`, `app/assets/css/`, or
`app/admin/assets/`.

```bash
npm run build
```

### build-summary-index.py

Rebuilds `docs/plans/summaries/index.html` from the `/summary` pages. Run it
after you add or delete a summary page. The pages are gitignored under
`docs/plans/`; only the script is tracked.

Each series is one folder: `summaries/<series>/prompt.md` and one page per
run, `summaries/<series>/<YYYY-MM-DD>.html`. `prompt.md` starts with front
matter (`title`, `category`, `refresh_days`), then the regenerate prompt.

- The index groups series by category: Status, Health, Process, Codebase,
  Review, then any other.
- Each series shows its newest page with a `fresh` or `stale` badge (stale:
  older than `refresh_days`), its older pages, and its prompt, collapsed,
  with a Copy button and a link to `prompt.md`.
- It keeps the newest `--keep` pages per series (default 3) and deletes
  older ones. `--keep 0` keeps every page.
- A page outside a series folder gets a warning and is not indexed.
- The index starts with a **Project health** section from the newest
  `summaries/health/<YYYY-MM-DD>.json` snapshot (see `project-health.py`).
  A snapshot older than 7 days shows a stale badge. With two or more
  snapshots, the section also draws the open-issue trend. The builder makes
  no network calls.
- The index ends with **How this index is built**: a flow diagram, the
  refresh commands, and a launchd job (with install and remove commands)
  that runs the health refresh daily at 07:00. The commands use the path of
  the checkout that owns the summaries folder.

```bash
python3 scripts/build-summary-index.py              # default folder, keep 3
python3 scripts/build-summary-index.py --keep 0     # keep every page
```

Exit codes: 0 built; 1 usage error or the folder does not exist. The
hermetic test is `tests/hooks/test-build-summary-index.sh`.

### project-health.py

Reads GitHub with `gh` (2.48 or later, for `gh api --slurp`) and writes a
health snapshot to
`docs/plans/summaries/health/<YYYY-MM-DD>.json` for the index:

- Velocity: issues closed and PRs merged per week (`--weeks`, default 8).
- Open issues: count, and average, median and oldest age in days.
- Issue mix, for open issues and for issues closed in the last 30 days:
  defects, features, security, maintenance, other. The title prefix
  (`bug:`/`fix:`, `feat:`, `security:`, `chore:`/`tech-debt:`/`test:`/
  `refactor:`/`docs:`/`perf:`) decides first. Labels decide only when the
  title has no known prefix.
- Median open-to-close days for issues closed in the last 30 days.
- The current milestone: the lowest version with open issues.

It keeps the newest `--keep` snapshots (default 90). Run it, then the index
builder, by hand or from a scheduled job:

```bash
python3 scripts/project-health.py && python3 scripts/build-summary-index.py
```

Exit codes: 0 written; 1 usage error or the folder does not exist; 2 a `gh`
call failed or returned an unexpected shape (nothing written). The hermetic
test is `tests/hooks/test-project-health.sh`.

## Deployment

### purge-cloudflare-cache.sh

Purges the Cloudflare cache for `usersc/js/` and `usersc/css/` on one host,
by prefix, then checks that the edge no longer serves a cached copy of
`usersc/js/chart.umd.min.js`. Run it after each deploy that ran
`npm run build` (DEPLOYMENT.md, "Deployment Verification Checklist").

```bash
./scripts/purge-cloudflare-cache.sh elanregistry.org
./scripts/purge-cloudflare-cache.sh test.elanregistry.org
```

It needs `op`, `curl` and `jq`. It reads the purge-only API token (Zone →
Cache Purge → Purge, zone `elanregistry.org`) from 1Password with `op run`:
`op://ElanRegistry/Cloudflare Purge ElanRegistry Cache API token/credential`.
Exit codes: 0 purged and checked, 1 the API refused the purge, 2 bad usage,
3 purged but the edge check failed or the edge still serves an old copy.

## Git Hooks Management

### setup-git-hooks.sh

Configures Git to use the `.githooks` directory for pre-commit and commit-msg
quality checks. Run once per developer after cloning the repo.

```bash
./scripts/setup-git-hooks.sh
```

**What it does:**

- Configures Git to use `.githooks` instead of `.git/hooks`
- Makes all hook files executable
- Verifies installation and tests required tools (PHP, Composer, npx)
- Checks that vendor/ and node_modules/ are present

**Pre-commit hook steps** (`.githooks/pre-commit`):

0. devkit baseline checks: `pre-commit run` on all staged files, with the
   checks in `.pre-commit-config.yaml` (gitleaks, YAML, JSON, merge-conflict
   markers, large files). Install the tool with `brew install pre-commit`. Do
   not run `pre-commit install`: Registry uses `.githooks/`. Without the tool,
   the step prints a warning and the commit goes on.
1. PHP coding standards validation (security, types, PHPDoc, and — for
   `tests/unit/regression/*.php` — issue-linking traceability, checked via
   `checkRegressionTestStructure()` inside this same step, not a separate one)
2. Markdown linting for formatting
3. Unit tests (if critical files changed) — runs concurrently with step 4
4. PHPStan static analysis (if PHP files changed) — runs concurrently with step 3
5. JavaScript linting (if JS files changed and ESLint is available)
6. Documentation consistency (`composer check:docs`, if PHP or Markdown files
   are staged) — dead links, stale indexes, ADR drift, dead symbols
7. Minify first-party JS/CSS (if source files changed and Node is available)

**Pre-push hook steps** (`.githooks/pre-push`, #1439):

1. **Blocking integration-test gate** — only on the `origin` remote (GitHub);
   `prod`/`test` deploy pushes always skip it, since those deploy
   already-CI-verified `main` and shouldn't depend on local dev-machine test-DB
   state. Runs the full `composer test:integration` suite (~47s, requires
   a working `.env.test.local` — see `docs/development/ENVIRONMENT.md`) and
   blocks the push (exits non-zero) on any test failure or an unreachable
   test database. When it runs:
   - **Gated files** are `*.php` files under `app/`, `usersc/classes/`,
     `tests/integration/`, or `database/migrations/`, and
     `usersc/user_settings.php`. A push with no gated-file changes skips the
     gate.
     Renames count as a delete plus an add (`--no-renames`), so moving a
     gated file out of those paths still runs it.
   - **What a push is diffed against:**
     - an existing branch whose remote tip is known locally: that remote tip;
     - a new branch, or one whose remote tip isn't known locally: the
       merge-base with its closest parent. Local and `origin` `milestone/*`
       branches and `origin/main` are ranked together, and the one with the
       fewest commits between merge-base and the pushed commit wins. The
       pushed branch itself, and any milestone branch sitting at the pushed
       commit, are never chosen;
     - `main`: its remote tip, or the merge-base with `origin/main` when the
       remote tip is unknown.
   - **Fail-safe:** if no base resolves or a git command fails, the suite
     runs with a warning.
   - **Trade-offs:** merging `main` or the parent into a branch runs the
     suite. A remote tip pushed with `--no-verify` or
     `SKIP_INTEGRATION_GATE=1` isn't re-checked by a later push.
   - **At most once per push.** The suite tests the working tree (`HEAD`),
     so a multi-branch push reuses one result, and pushing a branch that
     isn't `HEAD` prints a warning.
   - **Where it runs (#2171, #2245).** In this checkout's Docker `app`
     container by default, since Docker is the only supported dev
     environment (MAMP retired, #2180) and `.env.test.local` has
     `DB_HOST=db`, which resolves only on the Compose network:
     `docker compose exec -T -u www-data app composer test:integration`. The
     host is a fallback, used only when `.env.test.local` does not point at
     the Docker `db` service. If the stack isn't running, the push is
     blocked with `docker compose up -d` as the fix; it never falls back to
     the host or skips. `INTEGRATION_GATE_RUNNER=host|docker` overrides the
     detection. The detection and run logic (`_integration_runner`,
     `_run_integration_suite`) live in `scripts/lib/integration-runner.sh`,
     shared with `scripts/run-verification-suite.sh`.
   - **Cache.** `$(git rev-parse --git-path integration-passed)` holds a
     single key — tree, test database name and runner (host or Docker) — for
     the most recent pass, so it only skips a re-push of an identical tree to
     the same environment. It is written only when
     the pushed commit is `HEAD` and `git status --porcelain` is empty (no
     modified or untracked, non-ignored files). Force a
     rerun with `rm "$(git rev-parse --git-path integration-passed)"`.

   Bypass: `SKIP_INTEGRATION_GATE=1 git push` skips only this gate;
   `git push --no-verify` skips every push hook.
2. **Non-blocking `/review-pr` reminder** — on the first push of a
   feature/issue-style branch (`issue/*`, `claude/*`, `feat/*`, `fix/*`,
   `chore/*`, `refactor/*`), prints a reminder to run `/review-pr` locally
   before relying on CI's lighter-weight review. Silence with
   `SKIP_REVIEW_PR_REMINDER=1 git push`.

### check-hooks-status.sh

Verifies that git hooks are properly configured and all dependencies are available.
Useful after cloning on a new machine or troubleshooting hook issues.

```bash
./scripts/check-hooks-status.sh
```

### check-coding-standards.php

PHP coding standards checker used by the pre-commit hook. Can also be run directly
to inspect a specific directory.

```bash
php scripts/check-coding-standards.php app/
```

## Cleanup ledger

The cleanup ledger is `docs/development/CLEANUP_LEDGER.md`, a committed
Markdown file. It holds small cleanup finds that change no behaviour,
grouped under a level-3 (`###`) heading for each file. The file's own
"Rules" section is the reference for the format. In short:

- **Format.** A `###` heading names one or more repo-relative paths in
  backticks. A token that ends in `/` names a directory. Each open item is
  one line at column 0 that starts with `- [ ]` and a space.
- **Add an item.** Edit the file. Put the line under the file's heading, or
  add the heading in path order. Do not add an item whose text is already
  under that heading.
- **Fix an item.** Delete its line in the PR that fixes it. Delete the
  heading too when it has no items left. The file has no `- [x]` lines.
- **Orphan check.** `composer check:docs` (`scripts/check-docs.php`, rule
  `ledger-orphan`) fails when a heading names a path that does not exist in
  the working tree: a file, or a directory for a token that ends in `/`. A
  PR that deletes or renames a file must move or delete its group.

`flow-ledger-items-for-files` in the devkit `flow` plugin lists the open
items for a set of files.

## Milestone release checks

The devkit `flow` plugin provides the other milestone, release, commit,
plan, ledger and PR review scripts as `flow-*` commands, with their tests.
See <https://github.com/unibrain1/devkit>.

### check-deploy-sheet-fresh.sh

Checks whether the rendered deploy sheet is stale.
`check-deploy-sheet-for-branch.sh` calls it.

```bash
scripts/check-deploy-sheet-fresh.sh v2.30.5
```

- Reads the stamp `docs/plans/releases/<version>-deploy.md.sha`. It holds the
  commit that the sheet was rendered against. It compares that commit with
  the tip of `milestone/<version>`.
- The sheet is stale only when a **deploy input** changed after the stamp:
  - `database/migrations/` (any change)
  - `scripts/server-hooks/post-receive`
  - `.env.example`
  - `app/admin/scripts/fix/` and `app/admin/scripts/maintenance/`
  - `docs/development/RELEASE_INSTRUCTIONS_TEMPLATE.md`
  - a `.php` file that calls `securePage(`, outside `tests/`, `database/`,
    `scripts/`, `vendor/` and `users/`. The file is added or deleted, or it
    is modified and gains or loses `securePage(`.
- Release notes, `CLAUDE.md`, review fixes and other code commits do not make
  the sheet stale.
- It cannot see a manual procedure in a merged PR body. A merge of `main` into
  the milestone branch can report stale because of a `main` migration. Render
  the sheet again.

| Code | Meaning |
| --- | --- |
| 0 | Fresh. No deploy input changed since the stamp. |
| 1 | Stale. Stderr lists the changed paths. |
| 2 | Cannot verify: no stamp, an unreadable stamp, a bad stamp, a commit or branch that does not resolve, or a failed `git` command. Never treat it as fresh or stale. |

The hermetic test is `tests/hooks/test-check-deploy-sheet-fresh.sh`.

### check-deploy-sheet-for-branch.sh

The `milestone_checks` and `release_checks` command in `.claude/project.md`.
`/flow:finish-milestone` Step 3.5 and `/flow:release-milestone` Step 4 run
it on `milestone/<version>`. The devkit passes no version, so the script
reads it from the branch name. It then runs
`check-deploy-sheet-fresh.sh <version>`.

```bash
scripts/check-deploy-sheet-for-branch.sh
```

It does not render the sheet. Render the sheet and its stamp by hand first
([RELEASE_INSTRUCTIONS_TEMPLATE.md](../docs/development/RELEASE_INSTRUCTIONS_TEMPLATE.md#render-the-sheet)).
The devkit gap is
[unibrain1/devkit#83](https://github.com/unibrain1/devkit/issues/83).

Exit codes are the same as `check-deploy-sheet-fresh.sh`. It also exits 2
when the branch is not `milestone/v<version>` or the sheet file is missing.

The hermetic test is `tests/hooks/test-check-deploy-sheet-for-branch.sh`.

## Database

### sync-prod-snapshot.sh

Copies the production docroot, car images included, to
`~/Downloads/elanregistry-prod-snapshot` for analysis. It only pulls from
production. It does not copy `.env`, `.env.*`, `backups/`, or `.git/`. The
snapshot can still hold other files with secrets or personal data, so treat
it as private. A re-run is incremental and deletes local files that
production no longer has. The script refuses a `--dest` folder that is not
new, empty, or an earlier snapshot. The folder is `chmod 700`. Delete it
when the analysis is done.

```bash
./scripts/sync-prod-snapshot.sh                  # full copy
./scripts/sync-prod-snapshot.sh --skip-images    # code and config only
./scripts/sync-prod-snapshot.sh --dry-run        # list changes, write nothing
./scripts/sync-prod-snapshot.sh --dest ~/Downloads/prod-2026-11-11
```

`.snapshot-synced-at` in the folder holds the UTC time of the last sync.

### refresh-local-db.sh

Refreshes the local development database from production: fetches a dump over
SSH, upserts the registry tables, masks every email address, and syncs car
images into a persistent local cache.

**Requirements:** this checkout's Docker stack must be running
(`docker compose up -d --wait`). The target env file must set `DB_HOST=db`. The
script runs `mysql` and `mysqldump` inside the `db` container, using that
container's own credentials, so no local MySQL client is needed. The env file
supplies only `DB_NAME` and `DB_HOST`. `--db NAME` must match `elanregi_*`, the
container user's grant scope, and `DB_HOST` is still checked.
`--images-only` needs no Docker.

```bash
# Full refresh: fetch a fresh production dump, import, sync images
./scripts/refresh-local-db.sh --fetch

# DB only (skip image rsync)
./scripts/refresh-local-db.sh --fetch --skip-images

# Images only (skip DB refresh)
./scripts/refresh-local-db.sh --images-only

# Import a dump you already have, instead of fetching
./scripts/refresh-local-db.sh ~/Downloads/my-dump.sql

# Rehearse against the scratch test schema before touching your dev DB
./scripts/refresh-local-db.sh --fetch --env-file .env.test.local
```

A rehearsal fills the integration-test schema (the `DB_NAME` in
`.env.test.local`, for example `elanregi_dev_test`) with registry data. Each
run also adds `cars_hist` rows through the `cars` triggers. The integration
suite then fails (it runs out of memory in `BackupCriticalTablesTest`).
Afterwards, restore the backup that the rehearsal's first run made
(`db-backups/<that DB_NAME>_<timestamp>.sql.gz`), with the restore command
below. It is the only backup taken before any import. A later run backs up
the schema that an earlier run already filled.

Default dump path: `~/Downloads/unibrain_registry.sql`.

**`--fetch`** runs `mysqldump` on the production host over the `a2hosting` SSH
alias, reading DB credentials from the prod docroot `.env` there — no production
credentials are stored locally. It dumps only the tables listed below (which
also sidesteps the broken `users_carsview` view), uses `--single-transaction`
so the live site is never blocked, and verifies the `Dump completed` trailer
before importing so a truncated download cannot silently import partial data.

**Tables imported:** `cars`, `cars_hist`, `car_models`, `car_transfer_requests`,
`elan_factory_info`, `users`, `profiles`, `user_permission_matches`, `audit`.
Deliberately excluded: `logs`/`crons_logs` (noise), `users_online`/
`users_session` (prod session state), `settings`/`email` (would overwrite local
dev config, holds SMTP credentials), and `phinxlog`/`fix_script_runs`/`updates`/
`pages`/`menus`/`permissions` (locally owned by migrations).

**Email masking** replaces every address with `dev.owner.{id}@elanregistry.local`,
preserving user id 1. The masking `UPDATE`s run inside the same transaction as
the inserts, so real addresses are never the committed state. A verification
pass then re-checks all five email columns; if any unmasked address survives,
the script exits non-zero. The import has already run, and it is not rolled
back, so the rows stay for inspection.
Restore manually from `db-backups/`:

```bash
gunzip < <checkout>/db-backups/<file>.sql.gz | docker compose --project-directory <checkout> exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" <DB_NAME>'
```

City and IP columns are intentionally left intact — they are coarse-grained and
needed to exercise location and map features.

**Safety:** the local database is dumped to `db-backups/` before any import.
`--env-file` and `--db` retarget the import, so a refresh can be rehearsed
against a scratch schema first.

**Images** sync in two hops: production to a persistent cache outside the repo
(`~/Developer/Web/ElanRegistry/.local-userimages`, override with
`ELAN_IMAGE_CACHE`), then cache to `./userimages/`. Only the first hop touches
the network, and it is incremental across runs, so the cache survives
`git clean`, branch switches, and repo moves.

## Playwright Authentication

These scripts create a saved Playwright authentication state so that tests can run
as an authenticated user without entering credentials on every run. Run once
(or whenever the session expires).

### playwright-auth-setup.js

Consolidated setup script (#2035) for the Test/Prod admin account (the only
Test/Prod role since #2471). Saves an authenticated session to
`tests/playwright/.auth/user-<tier>-admin.json`. Launches a headed browser;
fails fast if Cloudflare Turnstile is enabled on the target environment
rather than hanging or attempting to bypass it — disable Turnstile manually
first, then re-enable it once the auth file is saved.

Credentials are read from `.env.local` (`E2E_<TIER>_ADMIN_USERNAME`/
`_PASSWORD` — see `docs/development/ENVIRONMENT.md`), not from environment
variables or 1Password.

```bash
node scripts/playwright-auth-setup.js <test|prod> admin

# Examples:
node scripts/playwright-auth-setup.js test admin
node scripts/playwright-auth-setup.js prod admin
```

## Server Hooks

### server-hooks/post-receive

Git post-receive hook installed on the production and test servers. Handles
deployment when a branch is pushed: checks out the work tree, writes the VERSION
file, runs Composer, executes pending migrations, self-updates the hook from the
deployed tree, and removes dev-only files listed in `.deployignore`.

This file is managed in the repo and self-updates on every push — do not edit
the hook on the server directly.

## Troubleshooting Git Hooks

### Hooks Not Running

**Symptom:** Commits succeed without quality checks running.

```bash
# Check hook configuration
git config core.hooksPath
# Should output: .githooks

# If not configured:
./scripts/setup-git-hooks.sh
```

### Tests Failing Unexpectedly

**Symptom:** Pre-commit hook reports test failures.

```bash
composer install
npm install
composer test:quick
```

### Coding Standards Violations

**Symptom:** Pre-commit blocked with "PHP coding standards violations".

```bash
# Run directly to see detail
php scripts/check-coding-standards.php app/
```

Common issues: missing `declare(strict_types=1)`, missing return type
declarations, missing PHPDoc on public methods, SQL string concatenation.

### Push Blocked by the Integration-Test Gate

**Symptom:** `git push` blocked with an integration-suite failure or a
"Could not connect to the test database" error, on a push that touches
`app/`, `usersc/classes/`, `tests/integration/`, `database/migrations/`, or
`usersc/user_settings.php`.

```bash
# Confirm .env.test.local exists and points at a reachable, provisioned schema
cat .env.test.local
docker compose exec -u www-data app scripts/provision-schema.sh   # (re)builds the schema if missing/stale

# Reproduce the failure directly, in the app container
docker compose exec -u www-data app composer test:integration
```

See `docs/development/ENVIRONMENT.md` — "Test Database Isolation" for setup.

### Need to Bypass Hooks Temporarily

```bash
# Emergency only — fix issues before merging
git commit --no-verify -m "message"
git push --no-verify              # skips every push hook, including the integration gate
SKIP_INTEGRATION_GATE=1 git push  # skips only the integration gate; keeps the /review-pr reminder
SKIP_REVIEW_PR_REMINDER=1 git push  # silences only the /review-pr reminder
rm "$(git rev-parse --git-path integration-passed)"  # not a bypass: forces the gate to rerun
```

### Getting Help

```bash
./scripts/check-hooks-status.sh   # full status report
git diff --cached --name-only     # verify staged files
```

## Adding New Scripts

1. Place in `scripts/`
2. Make executable: `chmod +x scripts/your-script.sh`
3. Add a section to this README
4. Include usage examples and a `--help` flag where appropriate
5. Use `set -e` for bash scripts
