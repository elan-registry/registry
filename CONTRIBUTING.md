# Contributing to the Lotus Elan Registry

This page takes you from a fork to a pull request. It gives one local setup:
Docker, made by `scripts/setup.sh`. The script does not support a setup without
Docker.

## Tools to install

Install these tools before you run the setup script.

| Tool | Why you need it |
| --- | --- |
| git | Gets the code |
| Node.js 22 or later, and npm | Builds the frontend |
| curl and unzip | The setup script downloads UserSpice and the plugins |
| `sha256sum` or `shasum` | The setup script verifies the downloads |
| Docker with Compose 2 or later | Runs the site and the database |
| PHP 8.5 and Composer 2 | The git hooks run tests and checks on your computer |
| `jq` | Only for Claude Code users. The project hooks need it |
| [pre-commit](https://pre-commit.com) | Optional. The git hooks use it to scan for secrets |

The setup script checks the first five rows. It installs none of them. It accepts
Node.js 20, but the Markdown check in the pre-commit hook declares Node.js 22.

### macOS

curl, unzip and `shasum` come with macOS. Install
[Docker Desktop](https://docs.docker.com/desktop/setup/install/mac-install/).
Then use Homebrew:

```bash
brew install git node php@8.5 composer jq pre-commit
brew link php@8.5 --force --overwrite
```

### Linux

Install [Docker Engine](https://docs.docker.com/engine/install/). Your user must
be able to run `docker info`. Do not run the setup as `root`.

Install git, curl and unzip with your package manager. Get
[Node.js](https://nodejs.org/en/download),
[PHP 8.5](https://www.php.net/downloads) and
[Composer](https://getcomposer.org/download/). The pre-commit hook runs the unit
tests, which need these PHP extensions: curl, exif, gd, mbstring, XML and zip.

### Windows (WSL2)

WSL2 is not tested yet. See
[issue #2922](https://github.com/elan-registry/registry/issues/2922).

Turn on the
[Docker Desktop WSL integration](https://docs.docker.com/desktop/features/wsl/)
for your distribution. Install the Linux tools inside that distribution. Run all
commands on this page there.

## Get the code

1. Fork [elan-registry/registry](https://github.com/elan-registry/registry) on
   GitHub.
2. Clone your fork. On WSL2, clone inside the WSL file system, not under
   `/mnt/<drive>/`.
3. Add the main repository as `upstream`.
4. Make a branch from `main`.

```bash
git clone https://github.com/<your-user>/registry.git
cd registry
git remote add upstream https://github.com/elan-registry/registry.git
git fetch upstream
git switch -c my-change upstream/main
```

## Run the setup script

One command makes the site:

```bash
./scripts/setup.sh
```

The script does these things:

- Writes `.env` and `.env.test.local` with a random database password.
- Downloads UserSpice and the plugins at pinned versions.
- Starts the Docker stack.
- Builds the site database and the integration test database.
- Creates the admin account.
- Sets up the plugins, the frontend build and the git hooks.
- Runs the unit tests.

The first run takes some minutes and needs an internet connection. The script
is safe to run again. If it stops, correct the cause that it names, then run it
again.

To see what is missing without any change, run this command:

```bash
./scripts/setup.sh --check
```

For the options and the full list of steps, see
[scripts/README.md](scripts/README.md#setupsh).

The script leaves these steps to you. Each one changes your computer, needs your
own account or keys, or is for an optional tool:

- Install the host tools above.
- Get Cloudflare Turnstile keys, only if you want to test Turnstile. Put them in
  `.env`. See
  [ENVIRONMENT.md](docs/development/ENVIRONMENT.md#cloudflare-turnstile-captcha).
- Put your browser test credentials in `.env.local`, only if you run
  [Playwright](#playwright).
- Install the Playwright browsers, only if you run Playwright.

## Sign in and check the settings

At the end, the script shows the site address. When it makes the admin account
with a new password, it also shows the login and the password. Save the
password. The script does not show it again.

Open the site at <http://localhost:8001/>, not at `127.0.0.1`. From
`127.0.0.1`, UserSpice builds wrong links, for example in email.

Check these settings before you test email or scheduled jobs.

If `cron_ip` is empty, the setup script sets it to `off` in your local database.
Then only the Compose `cron` service and other requests to `127.0.0.1` from inside the `app`
container can run the scheduled jobs. A request from your computer is denied. To
check the value, run this command. If it shows another value, set it to `off` in
Admin, Settings.

```bash
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT cron_ip FROM settings"'
```

`.env` must have this line before you save any Brevo key. A new `.env` from the
script has it:

```text
BREVO_API_HOST=http://mock-brevo:8080/v3
```

The sendinblue plugin must be version 1.8.0 or later. The script installs a
pinned version. Look for the `<version>` line:

```bash
grep '<version>' usersc/plugins/sendinblue/info.xml
```

## Email

By default, the site sends email to mock-brevo, a local stand-in for Brevo.
Read the messages in its inbox at <http://localhost:8091/>.

1. Make sure that `.env` has `BREVO_API_HOST=http://mock-brevo:8080/v3` and
   `US_ENVIRONMENT=development`.
2. The script saves a dummy API key in the plugin. If you save a key yourself,
   use a dummy key such as `local-test`. Never use a live key on a local site.

Without `BREVO_API_HOST`, local email goes to the real Brevo service. A live key
with no `BREVO_API_HOST` line can send email to real people, so do not use that
setup for local work.

You can use Mailtrap as an alternative. See
[EMAIL_SYSTEM.md, "Local Development"](docs/development/EMAIL_SYSTEM.md#local-development).
To use Mailtrap, you deactivate the Brevo plugin. A new run of `scripts/setup.sh`
turns it on again.

## Test

Run these commands on your computer:

```bash
composer test:quick    # Unit tests
composer check:php     # Coding standards and PHPStan
composer check:docs    # Documentation links and indexes
npm run build          # Frontend build
```

Run the tests that need the database in the `app` container. The Docker stack
must run. Start it with `docker compose up -d`. Always give `-u www-data`:

```bash
docker compose exec -u www-data app composer test:integration   # Integration tests
docker compose exec -u www-data app composer test:full          # All PHP tests
```

Run `npm run build` again after you change JavaScript or CSS. After you pull
from `upstream`, run `./scripts/setup.sh` again, so that both databases get the
new migrations.

## Push and send a pull request

The setup script turns on the git hooks in `.githooks/`.

At each commit, the hooks check the staged files:

- A secret scan and file checks, if you have `pre-commit`. Do not run
  `pre-commit install`.
- PHP coding standards, unit tests and PHPStan.
- Markdown lint, JavaScript lint and `composer check:docs`.
- A new build of minified files, if you changed their source.

The commit message hook refuses a first line shorter than 10 characters, and
a line that contains text such as `password=`, `key=` or `token=`.

Write the commit message this way:

1. A short first line, in the imperative, that says exactly what changed.
2. A blank line.
3. Why it changed, and the context.
4. One line that names anything you could not verify.

At each push, the pre-push hook runs the integration tests when your change
touches PHP files in `app/`, `usersc/classes/`, `tests/integration/` or
`database/migrations/`, or `usersc/user_settings.php`. Keep the Docker stack
running. A failed test stops the push.

Push to your fork:

```bash
git push -u origin my-change
```

Open a pull request on GitHub, from your branch to `main` of
`elan-registry/registry`. Fill in the
[pull request template](.github/pull_request_template.md).

## Optional

### Sample data

This command adds the user `sample_user` and two sample cars. It does not change
the accounts that the setup script made. It adds each car only if its ID (1 or
2) is free.

```bash
docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u "$MYSQL_USER" "$MYSQL_DATABASE"' < database/4-sample-data.sql
```

Sign in as `sample_user` with the password `password123`. This password is
public, so load the file only into a local database. Do not load it into a site
that a tunnel exposes, or into a database with a copy of production data. Do not
start a tunnel while the site has this account.

### Local cron

The scheduled jobs do not run unless you start the `cron` service:

```bash
docker compose --profile cron up -d
docker compose logs -f cron             # Press Ctrl-C to stop reading
```

When you finish, stop the whole stack, with the `cron` service. A plain
`docker compose down` leaves `cron` running.

```bash
docker compose --profile cron down
```

These jobs do real work, such as the verification email batch. For details, see
[ENVIRONMENT.md, "Local cron"](docs/development/ENVIRONMENT.md#local-cron).

### Playwright

Some tests need cars and accounts that a fresh setup does not have, so those
tests fail or skip.

1. Install the browsers. On Linux, add `--with-deps`.

   ```bash
   npx playwright install
   ```

2. Put `E2E_DEV_ADMIN_USERNAME` and `E2E_DEV_ADMIN_PASSWORD` in `.env.local`.
   Use the admin account from the setup script. See `.env.example`.
3. Run the tests:

   ```bash
   npm run playwright:test
   ```

For details, see
[PLAYWRIGHT_E2E.md](docs/testing/PLAYWRIGHT_E2E.md) and
[ENVIRONMENT.md](docs/development/ENVIRONMENT.md#playwright-test-credentials-localdev).

### Claude Code

To give Claude Code your own local paths, copy `.claude.local.md.example` to
`.claude.local.md` and edit it. Git ignores the copy.

## Troubleshooting

Start with `./scripts/setup.sh --check`. It names what is missing and changes
nothing. To see why a container fails, run `docker compose logs app` or
`docker compose logs db`.

### A port is in use

The stack uses ports 8001 (site), 8081 (phpMyAdmin), 8091 (email inbox) and
8101 (landing page). Set `APP_HOST_PORT`, `PMA_HOST_PORT`,
`MOCK_BREVO_HOST_PORT` or `LANDING_HOST_PORT` in `.env`, then run the setup
script again.

### MySQL refuses the password, or two clones collide

An old database volume keeps its first password. Two folders with the same name
share one Docker Compose project. See
[scripts/README.md](scripts/README.md#setupsh) for both cases.

### Linux and WSL2

The app container writes files as `APP_UID:APP_GID`. The defaults are 501 and
20, the macOS IDs. The setup script writes your IDs when it creates `.env`. It
does not change an existing `.env`. It warns you when the IDs do not match.

With the wrong IDs, you can get "permission denied" errors, or files with the
wrong owner. To set the IDs yourself:

1. Run `id -u` and `id -g`.
2. Write the two numbers in the checkout's `.env` as `APP_UID` and `APP_GID`.
   Write numbers only, because `.env` does not run commands.
3. Run `docker compose up -d --build app`. An existing image keeps its old IDs
   until you rebuild it.

### Scripts fail with CRLF line endings

A Windows checkout that already has CRLF scripts keeps them after a pull. To
write them again, run these commands in Git Bash, at the root of the checkout.
They discard uncommitted changes in the scripts and hooks.

```bash
git ls-files -z -- '*.sh' '.githooks/*' scripts/server-hooks/post-receive | xargs -0 rm -f
git checkout -- '*.sh' .githooks scripts/server-hooks/post-receive
```

### Reference documents

- [ENVIRONMENT.md](docs/development/ENVIRONMENT.md): environment variables and
  the Docker stack.
- [scripts/README.md](scripts/README.md): the project scripts.
- [SYSTEM_OVERVIEW.md](docs/development/SYSTEM_OVERVIEW.md): what the registry
  does.
- [CODING_STANDARDS.md](docs/development/CODING_STANDARDS.md): code rules.
- [CLAUDE.md](CLAUDE.md): conventions and terms.
