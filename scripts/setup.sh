#!/usr/bin/env bash
#
# setup.sh
#
# Makes a local development site from a fresh clone, with no web installer.
# It is safe to run again: it keeps what exists. It stops at the first failure.
# Correct the cause, then run it again. Run it with --help for the options.
#
# The script never reads from stdin and has no prompts. It must stay compatible
# with bash 3.2, the version that macOS installs.
#
# Test seams (tests/unit/system/SetupScriptTest.php). Each tool also comes from
# PATH, so a test can replace it:
#   SETUP_PINS_FILE        Replaces scripts/lib/setup-pins.sh
#   SETUP_EUID             Replaces the effective user ID
#   SETUP_DOCKERENV_PATH   Replaces /.dockerenv
#   SETUP_OS_RELEASE       Replaces /proc/sys/kernel/osrelease (a path)
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"

LEVEL=full
CHECK_ONLY=0
ADMIN_ARGS=()

# Docker, Composer and npm start other programs. Keep the password out of their
# environment. An assignment keeps an export from the caller, so unset first.
unset ADMIN_PASSWORD GENERATED_PASSWORD
ADMIN_PASSWORD="${SETUP_ADMIN_PASSWORD:-}"
unset SETUP_ADMIN_PASSWORD

# A random admin password. The exit trap prints it.
GENERATED_PASSWORD=""
# 1 while the script does not know if the account has that password.
ADMIN_UNCONFIRMED=0
ADMIN_LOGIN=""
WORK_DIR=""
# Set to 1 after the last step.
FINISHED=0

usage() {
    cat <<USAGE
Usage: scripts/setup.sh [options]

Makes a local development site from a fresh clone. You can run it again. It
does not replace an env file, a UserSpice file or an admin password.

Levels:
  (default)   Full: the site in Docker, both databases, an admin account.
  --basic     Dependencies, frontend build, git hooks and unit tests.
              No Docker and no database. Needs PHP ${SETUP_MIN_PHP} and Composer.

Options:
  --check                      Report what is missing and change nothing.
                               Exit code 1 means that something is missing.
  --admin-email <address>      Admin email. Default: admin@example.com
  --admin-username <name>      Admin username. Default: admin
  --admin-password-file <path> File that holds the admin password.
  -h, --help                   Show this help.

Environment:
  SETUP_ADMIN_PASSWORD   Admin password, if there is no password file. Without
                         one, the script makes a password and shows it once.
USAGE
}

step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
warn() { printf 'WARNING: %s\n' "$*" >&2; }
die() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

# shellcheck source=scripts/lib/setup-preflight.sh
. "${SCRIPT_DIR}/lib/setup-preflight.sh"
# shellcheck source=scripts/lib/setup-fetch.sh
. "${SCRIPT_DIR}/lib/setup-fetch.sh"

# --- Options -----------------------------------------------------------------

read_password_file() {
    local content
    [[ -f "$1" && -r "$1" ]] || die "Cannot read the password file $1."
    # `$( )` removes all final newlines. Keep them, then remove only one, as
    # create-admin.php does.
    content="$(cat "$1" && printf x)" || die "Cannot read the password file $1."
    content="${content%x}"
    content="${content%$'\n'}"
    ADMIN_PASSWORD="${content%$'\r'}"
    [[ -n "${ADMIN_PASSWORD}" ]] || die "The password file $1 is empty."
}

parse_options() {
    local name value admin_option=""
    while [[ $# -gt 0 ]]; do
        name="${1%%=*}"
        case "$1" in
            --basic) LEVEL=basic; shift; continue ;;
            --check) CHECK_ONLY=1; shift; continue ;;
            -h|--help) usage; exit 0 ;;
            --admin-email=*|--admin-username=*|--admin-password-file=*)
                value="${1#*=}"
                shift
                ;;
            --admin-email|--admin-username|--admin-password-file)
                value="${2:-}"
                shift
                [[ $# -eq 0 ]] || shift
                ;;
            *) die "Unknown option '$1'. Run scripts/setup.sh --help." ;;
        esac
        case "${value}" in
            ''|--*) die "Option ${name} needs a value." ;;
        esac
        admin_option="${name}"
        case "${name}" in
            --admin-email)
                [[ "${value}" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] \
                    || die "--admin-email is not a valid email address."
                ADMIN_ARGS+=("--email=${value}")
                ;;
            --admin-username)
                [[ "${value}" =~ ^[A-Za-z0-9._-]{5,30}$ ]] \
                    || die "--admin-username must have 5 to 30 characters: letters, digits, '.', '_' or '-'."
                ADMIN_ARGS+=("--username=${value}")
                ;;
            --admin-password-file) read_password_file "${value}" ;;
        esac
    done
    if [[ "${LEVEL}" == basic && -n "${admin_option}" ]]; then
        die "${admin_option} has no effect with --basic, which makes no admin account."
    fi
}

# --- Exit --------------------------------------------------------------------

show_generated_password() {
    [[ -n "${GENERATED_PASSWORD}" ]] || return 0
    printf '\nAdmin login: %s\nAdmin password: %s\n' "${ADMIN_LOGIN}" "${GENERATED_PASSWORD}"
    if [[ ${ADMIN_UNCONFIRMED} -eq 1 ]]; then
        printf 'The script could not confirm that it created this account. The password applies only if it did.\n'
        printf 'Keep any password that you already have, and try this one before you discard it.\n'
    else
        printf 'Save the password now. The script does not show it again.\n'
    fi
    GENERATED_PASSWORD=""
}

on_exit() {
    local status=$?
    # The password is in no other place, so show it also when a later step fails.
    show_generated_password
    [[ -z "${WORK_DIR}" ]] || rm -rf "${WORK_DIR}"
    # With an EXIT trap, bash 3.2 gives exit code 0 when `set -u` stops the script.
    if [[ ${FINISHED} -eq 0 && ${status} -eq 0 ]]; then
        printf 'ERROR: The setup stopped before its last step.\n' >&2
        exit 1
    fi
}

# --- Env files ---------------------------------------------------------------

random_hex() {
    local value
    # Hexadecimal needs no quotes in an env file, in SQL or in a shell.
    value="$(od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n')"
    [[ ${#value} -eq $(($1 * 2)) ]] || die "Cannot read random bytes from /dev/urandom."
    printf '%s' "${value}"
}

# Move a finished file into place, so an interrupted run leaves no partial env file.
install_env_file() {
    chmod 600 "$1"
    if [[ -e "$2" || -L "$2" ]]; then
        die "$2 appeared during the setup. The script did not replace it."
    fi
    mv "$1" "$2"
    note "Created $2 (mode 600)."
}

raw_env_value() {
    local line
    line="$(env_lines "$1" "$2" | tail -n 1)"
    printf '%s' "${line#*=}"
}

create_env_files() {
    local db_user="${SETUP_DB_USER}" db_pass token uid gid
    # The web server denies *.env* names, also in the work folder.
    local new_env="${WORK_DIR}/new.env" new_test_env="${WORK_DIR}/test.env"
    step "Env files"

    if [[ -e .env ]]; then
        note ".env exists. The script does not change it."
    else
        # Both files use one MySQL account.
        if [[ -e .env.test.local ]]; then
            db_user="$(raw_env_value .env.test.local DB_USER)"
            db_pass="$(raw_env_value .env.test.local DB_PASS)"
            [[ -n "${db_user}" && -n "${db_pass}" ]] || die "Cannot read DB_USER and DB_PASS from .env.test.local."
        else
            db_pass="$(random_hex 24)"
        fi
        token="$(random_hex 32)"
        uid="$(id -u)"
        gid="$(id -g)"
        (
            umask 077
            cat > "${new_env}" <<ENV || exit 1
# Made by scripts/setup.sh. Local development only. See .env.example for all keys.
US_ENVIRONMENT=development

DB_HOST=db
DB_PORT=3306
DB_USER=${db_user}
DB_PASS=${db_pass}
DB_NAME=elanregi_spice

# Without this line, mail goes to the real Brevo service.
BREVO_API_HOST=${SETUP_BREVO_HOST}
BREVO_WEBHOOK_TOKEN=${token}
ENV
            if [[ "${uid}" != 501 || "${gid}" != 20 ]]; then
                printf '\n# The container writes files as this user.\nAPP_UID=%s\nAPP_GID=%s\n' \
                    "${uid}" "${gid}" >> "${new_env}" || exit 1
            fi
            if [[ -n "${COMPOSE_PROJECT_NAME:-}" ]]; then
                printf '\n# The name of the Docker containers and volumes.\nCOMPOSE_PROJECT_NAME=%s\n' \
                    "${COMPOSE_PROJECT}" >> "${new_env}"
            fi
        ) || die "Cannot write the new .env."
        install_env_file "${new_env}" .env
    fi

    if [[ -e .env.test.local ]]; then
        note ".env.test.local exists. The script does not change it."
    else
        db_user="$(raw_env_value .env DB_USER)"
        db_pass="$(raw_env_value .env DB_PASS)"
        [[ -n "${db_user}" && -n "${db_pass}" ]] || die "Cannot read DB_USER and DB_PASS from .env."
        (
            umask 077
            cat > "${new_test_env}" <<ENV
# Made by scripts/setup.sh. Integration tests only. The tests write to this
# database, and scripts/provision-schema.sh deletes and rebuilds it.
DB_HOST=db
DB_PORT=3306
DB_USER=${db_user}
DB_PASS=${db_pass}
DB_NAME=${SETUP_TEST_DB_NAME}
ENV
        ) || die "Cannot write the new .env.test.local."
        install_env_file "${new_test_env}" .env.test.local
    fi
}

# --- Docker and databases ----------------------------------------------------

app_exec() {
    docker compose exec -T -u www-data app "$@"
}

start_stack() {
    step "Docker stack (the first build takes some minutes)"
    docker compose up -d --build --wait || die \
        "The Docker stack did not start. If a port is already in use, set a different" \
        "APP_HOST_PORT, PMA_HOST_PORT, MOCK_BREVO_HOST_PORT or LANDING_HOST_PORT in .env." \
        "If the db service failed, run: docker compose logs db. Then run scripts/setup.sh again."

    step "PHP dependencies"
    app_exec composer install --no-interaction --no-progress || die "composer install failed in the app container."
}

# On a new volume, MySQL first runs a temporary server that has no network port.
# The Compose health check already passes then, because it uses the socket.
wait_for_database() {
    local attempt
    for ((attempt = 1; attempt <= 60; attempt++)); do
        if docker compose exec -T db mysqladmin ping -h 127.0.0.1 --silent >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    die "The database does not accept connections. To see the cause, run: docker compose logs db"
}

# Set DB_STATE to `empty` or `has-data`. Anything else stops the run, because
# `empty` permits the deletion of the database.
read_db_state() {
    local diagnosis
    if ! DB_STATE="$(app_exec php scripts/setup/db-state.php --env-file "$1")"; then
        # The helper only reads, so it is safe to run it again. The second run
        # captures the error text, so the script can find MySQL error 1045.
        diagnosis="$(app_exec php scripts/setup/db-state.php --env-file "$1" 2>&1)" || true
        case "${diagnosis}" in
            *'[1045]'*)
                cat >&2 <<EXPLAIN

MySQL refused DB_USER and DB_PASS from $1. The usual cause is an old volume,
which keeps the password from its first start. The volume is
${COMPOSE_PROJECT}_db_data, of the Compose project '${COMPOSE_PROJECT}'. Correct one of these:
  - Put the old DB_USER and DB_PASS in .env and .env.test.local.
  - If the volume belongs to another folder, set COMPOSE_PROJECT_NAME in .env
    to a name that is not in use.
  - If you do not need its data, delete the volumes of the project. This deletes
    ALL data in its databases:
      docker compose down -v
Then run scripts/setup.sh again.
EXPLAIN
                ;;
        esac
        die "Cannot read the state of the database in $1. No database changed."
    fi
    case "${DB_STATE}" in
        empty|has-data) ;;
        *) die "db-state.php gave an unknown answer for $1. No database changed." ;;
    esac
}

# Set MIGRATION_STATE to `current` or `behind`.
read_migration_state() {
    MIGRATION_STATE="$(app_exec bash scripts/lib/setup-migration-state.sh --env-file "$1")" \
        || die "Cannot read the migrations of the database in $1."
    case "${MIGRATION_STATE}" in
        current|behind) ;;
        *) die "setup-migration-state.sh gave an unknown answer for $1." ;;
    esac
}

setup_databases() {
    wait_for_database
    step "Development database"
    read_db_state .env
    if [[ "${DB_STATE}" == empty ]]; then
        app_exec scripts/provision-schema.sh --env-file .env --full --force \
            || die "Cannot build the development database."
    else
        note "The database has data. The script only runs the new migrations."
        app_exec composer migrate || die "composer migrate failed."
    fi

    step "Integration test database"
    read_db_state .env.test.local
    read_migration_state .env.test.local
    if [[ "${MIGRATION_STATE}" == behind || -e "${TEST_DB_MARKER}" ]]; then
        # The migrations finish before the seeds start, so an interrupted run
        # can look current. This file records the interruption.
        : > "${TEST_DB_MARKER}"
        app_exec scripts/provision-schema.sh --env-file .env.test.local \
            || die "Cannot build the test database. DB_USER must be ${SETUP_DB_USER}, because docker/mysql-init/ gives access only to that user."
        rm -f "${TEST_DB_MARKER}"
    else
        note "The test database is current."
    fi
}

create_admin() {
    local output prepared password status=0
    # A local keeps an export from the caller, so remove it.
    export -n output prepared password
    step "Admin account"
    password="${ADMIN_PASSWORD}"
    # Ctrl-C ends `docker compose exec`, but the helper in the container goes on
    # and can commit the account. So this script must have a random password
    # before the call that creates the account.
    if [[ -z "${password}" ]]; then
        prepared="$(app_exec php scripts/setup/create-admin.php --new-password \
            ${ADMIN_ARGS[@]+"${ADMIN_ARGS[@]}"})" || die "Cannot make an admin password."
        ADMIN_LOGIN="$(sed -n 's/^username=//p' <<< "${prepared}")"
        password="$(sed -n 's/^password=//p' <<< "${prepared}")"
        [[ -n "${password}" ]] || die "create-admin.php gave no password."
        GENERATED_PASSWORD="${password}"
        ADMIN_UNCONFIRMED=1
    fi
    # -e with no value takes the password from the environment, not from argv.
    output="$(SETUP_ADMIN_PASSWORD="${password}" docker compose exec -T -u www-data \
        -e SETUP_ADMIN_PASSWORD app php scripts/setup/create-admin.php --env-file .env \
        ${ADMIN_ARGS[@]+"${ADMIN_ARGS[@]}"})" || status=$?
    [[ ${status} -eq 0 ]] || die "Cannot create the admin account."

    case "${output}" in
        created*)
            ADMIN_UNCONFIRMED=0
            ADMIN_LOGIN="$(sed -n 's/^username=//p' <<< "${output}")"
            note "Created the admin account '${ADMIN_LOGIN}'."
            ;;
        exists)
            # An existing account keeps its password, so the new one is of no use.
            GENERATED_PASSWORD=""
            note "An admin account exists. The script does not change its email, username or password."
            ;;
        *) die "create-admin.php gave an unknown answer." ;;
    esac
}

activate_plugins() {
    step "UserSpice plugins"
    app_exec php scripts/setup/activate-plugins.php --env-file .env --site-url "${SITE_URL}" \
        || die "Cannot activate the plugins for the database in .env."
    # The integration tests use the plugin tables too, but expect no settings.
    app_exec php scripts/setup/activate-plugins.php --env-file .env.test.local --database tests \
        || die "Cannot activate the plugins for the database in .env.test.local."
}

# --- Frontend, hooks, final check ----------------------------------------------

build_frontend() {
    step "Frontend"
    npm install --no-audit --no-fund || die "npm install failed."
    npm run build || die "npm run build failed. It needs an internet connection."
}

install_git_hooks() {
    step "Git hooks"
    if [[ "$(git config core.hooksPath || true)" == .githooks ]]; then
        note "The hooks are already set."
        return 0
    fi
    local output
    output="$(bash scripts/setup-git-hooks.sh 2>&1)" || true
    # That script gives exit code 0 also when it fails, so read the result.
    if [[ "$(git config core.hooksPath || true)" != .githooks ]]; then
        printf '%s\n' "${output}" >&2
        die "The git hooks are not set. Run: git config core.hooksPath .githooks"
    fi
    note "Git now uses .githooks/."
}

check_site() {
    local code body="${WORK_DIR}/home.html"
    step "Final check: ${SITE_URL}"
    code="$(curl -sS --noproxy localhost --retry 5 --retry-connrefused --max-time 120 \
        -o "${body}" -w '%{http_code}' "${SITE_URL}")" || die "The site at ${SITE_URL} does not answer."
    [[ "${code}" == 200 ]] || die \
        "The site at ${SITE_URL} gives HTTP ${code}, not 200. To see the cause, run: docker compose logs app"
    # HTTP 200 does not show that PHP wrote the full page. The page has no
    # </html>, because the site footer ends with </body> and more scripts.
    grep -qi '</body>' "${body}" || die \
        "The home page is not complete. To see the cause, run: docker compose logs app"
    # HTTP 200 does not show that UserSpice found a language file.
    if grep -q 'Missing Text' "${body}"; then
        die "The home page shows 'Missing Text'. UserSpice did not load a language file from users/lang/."
    fi
    note "HTTP 200."
}

manual_steps() {
    local advice
    printf '\nSteps that you must do yourself, if you need them:\n'
    if [[ "${LEVEL}" == full ]]; then
        if mail_goes_to_mock; then
            cat <<'STEPS'
  - Real email: the site sends mail to the local mock. To use Brevo, set a real
    API key on the sendinblue plugin page and remove BREVO_API_HOST from .env.
STEPS
        else
            cat <<STEPS
  - Email: your .env does not send mail to the local mock. With a real API key,
    the site can send mail to real addresses. To use the mock, set this in .env:
    BREVO_API_HOST=${SETUP_BREVO_HOST}
STEPS
        fi
        advice="$(container_user_advice)"
        if [[ -n "${advice}" ]]; then
            printf '  - File owner: %s\n    Then run: docker compose up -d --build app\n' "${advice}"
        fi
        cat <<'STEPS'
  - Turnstile: set TURNSTILE_SITE_KEY and TURNSTILE_SECRET_KEY in .env.
  - Scheduled jobs: set "cron_ip" to "off", then run
    docker compose --profile cron up -d
STEPS
        if ! command -v php >/dev/null 2>&1 || ! command -v composer >/dev/null 2>&1 || ! php_is_current; then
            printf '  - Git hooks: install PHP %s and Composer on this computer. The hooks use them.\n' "${SETUP_MIN_PHP}"
        fi
    else
        printf '  - The site and the integration tests: run scripts/setup.sh without --basic. It needs Docker.\n'
        printf '  - git push of app code: the hook runs the integration tests, which need the full\n'
        printf '    setup. Without it: SKIP_INTEGRATION_GATE=1 git push (CI does not run them).\n'
    fi
    if ! command -v pre-commit >/dev/null 2>&1; then
        printf '  - Secret scan in the git hooks: install pre-commit (https://pre-commit.com).\n'
    fi
    cat <<'STEPS'
  - Browser tests: run "npx playwright install", then put the E2E_DEV_* values
    from .env.example in .env.local.

Details: docs/development/ENVIRONMENT.md
STEPS
}

# --- Main --------------------------------------------------------------------

trap_signals() {
    trap 'exit 129' HUP
    trap 'exit 130' INT
    trap 'exit 143' TERM
}

run_basic() {
    step "PHP dependencies"
    composer install --no-interaction --no-progress || die "composer install failed."
    build_frontend
    install_git_hooks
    step "Final check: unit tests"
    # This level has no UserSpice files, so it leaves out the tests that need them.
    composer test:quick:no-upstream || die "The unit tests failed."
    printf '\nThe basic setup is complete.\n'
    manual_steps
}

run_full() {
    # In users/, because a move in one file system is atomic and git ignores it.
    mkdir -p users
    WORK_DIR="${REPO_ROOT}/users/.setup-work"
    rm -rf "${WORK_DIR}"
    mkdir "${WORK_DIR}"

    create_env_files
    fetch_userspice
    fetch_plugins
    start_stack
    setup_databases
    create_admin
    activate_plugins
    build_frontend
    install_git_hooks
    check_site
    step "Final check: unit tests"
    app_exec composer test:quick || die "The unit tests failed."

    printf '\nThe setup is complete.\nSite: %s\n' "${SITE_URL}"
    show_generated_password
    manual_steps
}

main() {
    # A command below must never wait for input.
    exec </dev/null
    parse_options "$@"
    cd "${REPO_ROOT}"
    # Docker Compose prefers a variable of the shell to the line in .env. The
    # container would then get a different database, user ID or webhook token
    # than .env and the helpers use.
    unset DB_HOST DB_PORT DB_NAME DB_USER DB_PASS APP_UID APP_GID BREVO_WEBHOOK_TOKEN

    load_pins
    preflight
    if [[ ${CHECK_ONLY} -eq 1 ]]; then
        report_check
        return 0
    fi
    stop_on_problems

    trap on_exit EXIT
    trap_signals
    if [[ "${LEVEL}" == basic ]]; then
        run_basic
    else
        run_full
    fi
    FINISHED=1
}

main "$@"
