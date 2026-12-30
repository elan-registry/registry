# shellcheck shell=bash
#
# Checks before any change, and the --check report, for scripts/setup.sh.
# Sourced, not executed. Nothing here changes a file, a container or a database.

SETUP_MIN_PHP=8.5
SETUP_MIN_NODE=20

# docker/mysql-init/ gives access only to this user, on elanregi_* databases.
SETUP_DB_USER=elanregi_spice
# The value in .env.example and .env.test.local.sample.
SETUP_SAMPLE_DB_USER=database_user
SETUP_TEST_DB_NAME=elanregi_spice_test
SETUP_BREVO_HOST=http://mock-brevo:8080/v3

# setup.sh makes this file before it rebuilds the test database and deletes it
# after the rebuild succeeds. So the file stays after a failed rebuild.
TEST_DB_MARKER=users/.setup-test-database

MISSING_TOOLS=()
REFUSALS=()
GAP_COUNT=0

SITE_URL=""

# Set to 1 when the Docker questions below go to a local daemon that answers.
DOCKER_IS_READY=0
COMPOSE_PROJECT=""

missing_tool() { MISSING_TOOLS+=("$1"); }
refuse() { REFUSALS+=("$1"); }
# Printed at once, because an error in a later database check ends the script.
gap() {
    GAP_COUNT=$((GAP_COUNT + 1))
    printf 'Not set up: %s\n' "$1"
}

print_list() {
    local item
    for item in "$@"; do
        printf '  - %s\n' "${item}"
    done
}

# --- Pins --------------------------------------------------------------------

load_pins() {
    local file="${SETUP_PINS_FILE:-${SCRIPT_DIR}/lib/setup-pins.sh}" name
    [[ -f "${file}" && -r "${file}" ]] || die "Cannot read the pins file ${file}."
    # shellcheck source=scripts/lib/setup-pins.sh
    . "${file}" || die "The pins file ${file} has a shell error."
    for name in USERSPICE_VERSION USERSPICE_URL SENDINBLUE_URL GETSETTINGS_URL AUTOASSIGNUN_REPO; do
        [[ -n "${!name:-}" ]] || die "${name} is not set in ${file}."
    done
    for name in USERSPICE_SHA256 SENDINBLUE_SHA256 GETSETTINGS_SHA256; do
        [[ "${!name:-}" =~ ^[0-9a-f]{64}$ ]] \
            || die "${name} in ${file} must have 64 hexadecimal digits in lower case."
    done
    # A branch or a short commit ID does not fix the content.
    [[ "${AUTOASSIGNUN_COMMIT:-}" =~ ^[0-9a-f]{40}$ ]] \
        || die "AUTOASSIGNUN_COMMIT in ${file} must be a full commit ID in lower case."
}

# --- Tools -------------------------------------------------------------------

# Usage: get_tool <Homebrew command> <instruction for Linux and WSL2>
get_tool() {
    if [[ "${PLATFORM}" == Darwin ]]; then
        printf '%s' "$1"
    else
        printf '%s' "$2"
    fi
}

need_command() {
    command -v "$1" >/dev/null 2>&1 || missing_tool "$1. Get it: $(get_tool "$2" "$3")"
}

php_is_current() {
    # shellcheck disable=SC2016  # $argv is a PHP variable.
    php -r 'exit(version_compare(PHP_VERSION, $argv[1], ">=") ? 0 : 1);' "${SETUP_MIN_PHP}" >/dev/null 2>&1
}

check_node() {
    local how version
    how="$(get_tool 'brew install node' "https://nodejs.org/en/download (version ${SETUP_MIN_NODE} or later)")"
    if ! command -v node >/dev/null 2>&1; then
        missing_tool "node ${SETUP_MIN_NODE} or later. Get it: ${how}"
    else
        version="$(node -v 2>/dev/null || true)"
        if [[ ! "${version}" =~ ^v([0-9]+)\. || "${BASH_REMATCH[1]}" -lt ${SETUP_MIN_NODE} ]]; then
            missing_tool "node ${SETUP_MIN_NODE} or later (found '${version}'). Get it: ${how}"
        fi
    fi
    command -v npm >/dev/null 2>&1 || missing_tool "npm. It comes with Node.js. Get it: ${how}"
}

check_php() {
    local how
    how="$(get_tool "brew install php@${SETUP_MIN_PHP} && brew link php@${SETUP_MIN_PHP} --force --overwrite" \
        "https://www.php.net/downloads (version ${SETUP_MIN_PHP} or later)")"
    if ! command -v php >/dev/null 2>&1; then
        missing_tool "php ${SETUP_MIN_PHP} or later. Get it: ${how}"
    elif ! php_is_current; then
        missing_tool "php ${SETUP_MIN_PHP} or later (found '$(php -r 'echo PHP_VERSION;' 2>/dev/null || true)'). Get it: ${how}"
    elif ! php -r 'exit(extension_loaded("zip") ? 0 : 1);' >/dev/null 2>&1; then
        # The unit tests make zip files.
        missing_tool "The PHP extension zip. Get it: $(get_tool "brew reinstall php@${SETUP_MIN_PHP}" "install the package php${SETUP_MIN_PHP}-zip")"
    fi
    need_command composer 'brew install composer' 'https://getcomposer.org/download/'
}

is_local_endpoint() {
    [[ "$1" == unix://* ]]
}

# Compose would build and start the stack, with the new passwords, on the other machine.
check_docker_endpoint() {
    local context
    if [[ -n "${DOCKER_HOST:-}" ]] && ! is_local_endpoint "${DOCKER_HOST}"; then
        refuse "DOCKER_HOST is '${DOCKER_HOST}', which is not a local Docker. Run: unset DOCKER_HOST"
        return 1
    fi
    context="$(docker context inspect --format '{{.Endpoints.docker.Host}}' 2>/dev/null || true)"
    if ! is_local_endpoint "${context}"; then
        refuse "The Docker context uses '${context:-an unknown endpoint}', which is not a local Docker. Run: docker context ls, then docker context use <local context>"
        return 1
    fi
}

check_docker() {
    local how version
    how="$(get_tool 'https://docs.docker.com/desktop/setup/install/mac-install/' 'https://docs.docker.com/engine/install/')"
    if [[ ${IS_WSL} -eq 1 ]]; then
        how="https://docs.docker.com/desktop/features/wsl/ (turn on the WSL integration for this distribution)"
    fi
    if ! command -v docker >/dev/null 2>&1; then
        missing_tool "docker. Get it: ${how}"
        return 0
    fi
    version="$(docker compose version --short 2>/dev/null || true)"
    if [[ ! "${version#v}" =~ ^([0-9]+)\. || "${BASH_REMATCH[1]}" -lt 2 ]]; then
        missing_tool "Docker Compose 2 or later. Get it: https://docs.docker.com/compose/install/"
    fi
    check_docker_endpoint || return 0
    if docker info >/dev/null 2>&1; then
        DOCKER_IS_READY=1
    else
        missing_tool "A Docker daemon that runs and that your user can use. Start Docker, then make sure that 'docker info' works."
    fi
}

check_tools() {
    need_command git 'brew install git' 'install the package git'
    check_node
    if [[ "${LEVEL}" == basic ]]; then
        check_php
        return 0
    fi
    need_command curl 'brew install curl' 'install the package curl'
    need_command unzip 'brew install unzip' 'install the package unzip'
    if ! command -v sha256sum >/dev/null 2>&1 && ! command -v shasum >/dev/null 2>&1; then
        missing_tool "sha256sum or shasum. Get it: $(get_tool 'brew install coreutils' 'install the package coreutils')"
    fi
    check_docker
}

# --- Local development only ----------------------------------------------------

# Print each line of an env file that sets one key.
env_lines() {
    grep -E "^[[:space:]]*(export[[:space:]]+)?$2[[:space:]]*=" "$1" || true
}

# Print the value of one line without a final carriage return, outer spaces, one
# pair of quotes and a comment. Unlike Dotenv, it does not replace escape
# sequences or variables.
env_line_value() {
    # `t` tests each substitution since the last `t`. The first `t` only clears
    # the flag that the earlier substitutions set.
    sed -E -e 's/^[^=]*=//' -e $'s/\r$//' -e 's/^[[:space:]]+//' -e 't reset' -e ':reset' \
        -e "s/^\"([^\"]*)\".*/\1/" -e t -e "s/^'([^']*)'.*/\1/" -e t \
        -e 's/(^|[[:space:]]+)#.*//' -e 's/[[:space:]]+$//' <<< "$1"
}

env_value() {
    env_line_value "$(env_lines "$1" "$2" | tail -n 1)"
}

# provision-schema.sh and setup-migration-state.sh read the first raw line. PHP
# and Docker Compose remove quotes and comments, and replace variables. A value
# that they can read in different ways is a danger before a DROP.
check_database_lines() {
    local file="$1" key lines value
    # In a variable, because bash 3.2 and later versions quote a pattern differently.
    local plain='=[^[:space:]"'\''#$\]+$'
    for key in DB_HOST DB_PORT DB_NAME; do
        lines="$(env_lines "${file}" "${key}")"
        if [[ -z "${lines}" ]]; then
            [[ "${key}" == DB_PORT ]] || refuse "${file} has no ${key}. Add one ${key}=value line."
        elif [[ ! "${lines}" =~ ^${key}=[A-Za-z0-9._-]+$ ]]; then
            refuse "${file} must have one ${key}=value line, with no quotes, spaces or comment."
        fi
    done
    for key in DB_USER DB_PASS; do
        lines="$(env_lines "${file}" "${key}")"
        if [[ -z "$(env_value "${file}" "${key}")" ]]; then
            refuse "${file} has no value for ${key}."
        elif [[ ! "${lines}" =~ ^${key}${plain} ]]; then
            refuse "${file} must have one ${key}=value line, with no quotes, spaces, comment, '#', '\$' or '\\'."
        fi
    done
    if [[ "$(env_value "${file}" DB_USER)" == "${SETUP_SAMPLE_DB_USER}" ]]; then
        refuse "DB_USER in ${file} is '${SETUP_SAMPLE_DB_USER}', the example value, and MySQL cannot start its first setup with it. Set DB_USER=${SETUP_DB_USER}, and a DB_PASS of your own."
    fi
    value="$(env_value "${file}" DB_HOST)"
    if [[ -n "${value}" && "${value}" != db ]]; then
        refuse "DB_HOST in ${file} is '${value}'. The setup uses only the Docker service: DB_HOST=db"
    fi
}

check_env_file() {
    local file="$1" lines line value
    if [[ ! -f "${file}" || ! -r "${file}" ]]; then
        refuse "${file} is not a file that you can read."
        return 0
    fi
    check_database_lines "${file}"

    lines="$(env_lines "${file}" US_ENVIRONMENT)"
    if [[ -z "${lines}" ]]; then
        # .env.test.local does not need the line.
        [[ "${file}" != .env ]] \
            || refuse ".env has no US_ENVIRONMENT. If this is a local development machine, add this line to .env: US_ENVIRONMENT=development"
        return 0
    fi
    while IFS= read -r line; do
        value="$(env_line_value "${line}")"
        [[ "${value}" == development ]] \
            || refuse "US_ENVIRONMENT in ${file} is '${value}'. The setup runs only on a local development machine: US_ENVIRONMENT=development"
    done <<< "${lines}"
}

lower() { tr '[:upper:]' '[:lower:]' <<< "$1"; }

check_database_names() {
    local app_name=elanregi_spice test_name="${SETUP_TEST_DB_NAME}"
    [[ ! -r .env ]] || app_name="$(env_value .env DB_NAME)"
    [[ ! -r .env.test.local ]] || test_name="$(env_value .env.test.local DB_NAME)"
    # A missing name already has its own message.
    [[ -n "${app_name}" && -n "${test_name}" ]] || return 0

    if [[ "$(lower "${test_name}")" != *test* ]]; then
        refuse "DB_NAME in .env.test.local is '${test_name}'. The setup deletes and rebuilds the test database, so the name must contain 'test'."
    fi
    if [[ "$(lower "${test_name}")" == "$(lower "${app_name}")" ]]; then
        refuse "The site and the integration tests use the same database, '${app_name}'. Set a different DB_NAME in one of the two env files."
    fi
}

mail_goes_to_mock() {
    [[ "$(env_value .env BREVO_API_HOST)" == "${SETUP_BREVO_HOST}" ]]
}

# Print the problem and the correction when the container writes files as a
# different user. Print nothing when the IDs match, and on macOS, where Docker
# Desktop gives each file to the user.
container_user_advice() {
    local uid gid
    [[ "${PLATFORM}" == Linux && -r .env ]] || return 0
    uid="$(env_value .env APP_UID)"
    gid="$(env_value .env APP_GID)"
    if [[ "${uid:-501}" != "$(id -u)" || "${gid:-20}" != "$(id -g)" ]]; then
        printf 'The container writes files as %s:%s, and you are %s:%s. In .env, set APP_UID=%s and APP_GID=%s.' \
            "${uid:-501}" "${gid:-20}" "$(id -u)" "$(id -g)" "$(id -u)" "$(id -g)"
    fi
}

# Warnings only. These values can be correct for some machines, so they do not
# stop the setup.
check_env_advice() {
    [[ -r .env ]] || return 0
    local advice
    if ! mail_goes_to_mock; then
        warn ".env does not send mail to the local mock. To use it, add: BREVO_API_HOST=${SETUP_BREVO_HOST}"
    fi
    if [[ "$(env_value .env DB_USER)" != "${SETUP_DB_USER}" ]]; then
        warn "DB_USER in .env is not ${SETUP_DB_USER}, the only user that docker/mysql-init/ gives access to the test database."
    fi
    advice="$(container_user_advice)"
    [[ -z "${advice}" ]] || warn "${advice}"
}

# Set COMPOSE_PROJECT to the name that Docker Compose uses for this folder.
read_compose_project() {
    # Docker Compose prefers the environment to .env, and .env to the folder name.
    local name="${COMPOSE_PROJECT_NAME:-}"
    if [[ -z "${name}" && -r .env ]]; then
        name="$(env_value .env COMPOSE_PROJECT_NAME)"
    fi
    if [[ -z "${name}" ]]; then
        # The same change that Docker Compose makes to a folder name.
        name="$(lower "${REPO_ROOT##*/}" | LC_ALL=C sed -E -e 's/[^a-z0-9_-]//g' -e 's/^[_-]+//')"
    fi
    if [[ ! "${name}" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
        refuse "Docker Compose cannot use the project name '${name}'. Set COMPOSE_PROJECT_NAME to lower-case letters, digits, '-' and '_'."
        return 1
    fi
    COMPOSE_PROJECT="${name}"
}

# Two clones in folders with the same name have the same Compose project. The
# second one would take the containers and the database volume of the first one.
check_compose_project() {
    local label=com.docker.compose.project folders folder volumes other_name
    read_compose_project || return 0
    [[ ${DOCKER_IS_READY} -eq 1 ]] || return 0

    if [[ -e .env ]]; then
        other_name="set COMPOSE_PROJECT_NAME in .env to a name that is not in use"
    else
        other_name="run COMPOSE_PROJECT_NAME=<name> scripts/setup.sh, which writes the name to .env"
    fi
    if ! folders="$(docker ps -a --filter "label=${label}=${COMPOSE_PROJECT}" \
        --format "{{.Label \"${label}.working_dir\"}}" 2>/dev/null)" \
        || ! volumes="$(docker volume ls -q --filter "label=${label}=${COMPOSE_PROJECT}" \
            --filter label=com.docker.compose.volume=db_data 2>/dev/null)"; then
        refuse "Docker does not list the containers and volumes of the Compose project '${COMPOSE_PROJECT}'. Make sure that 'docker ps -a' and 'docker volume ls' work."
        return 0
    fi

    while IFS= read -r folder; do
        # -ef compares the folders and not the text, so a symbolic link is equal.
        if [[ -n "${folder}" && ! "${folder}" -ef "${REPO_ROOT}" ]]; then
            refuse "The Docker containers of the Compose project '${COMPOSE_PROJECT}' belong to the folder ${folder}, not to ${REPO_ROOT}. The setup would take its containers and its database. Rename this folder, or ${other_name}. If you moved this clone from that folder, run: docker compose down"
            return 0
        fi
    done <<< "${folders}"

    if [[ -n "${volumes}" && ! -e .env && ! -e .env.test.local ]]; then
        refuse "The Compose project '${COMPOSE_PROJECT}' already has the database volume '${volumes}', and ${REPO_ROOT} has no .env that holds its password. If the volume belongs to another folder, rename this folder, or ${other_name}. If it belongs to this folder, put the old .env back. If you do not need its data, run: DB_NAME=x DB_USER=x DB_PASS=x docker compose -p ${COMPOSE_PROJECT} down -v. This deletes all data in the databases of the project."
    fi
}

check_ports() {
    # Docker Compose also prefers the environment to .env.
    local port="${APP_HOST_PORT:-}"
    if [[ -z "${port}" && -r .env ]]; then
        port="$(env_value .env APP_HOST_PORT)"
    fi
    port="${port:-8001}"
    if [[ ! "${port}" =~ ^[0-9]{1,5}$ ]]; then
        refuse "APP_HOST_PORT is '${port}'. It must be a port number."
    fi
    # Not 127.0.0.1: UserSpice makes wrong URLs from that address (#2231).
    # shellcheck disable=SC2034  # scripts/setup.sh reads it.
    SITE_URL="http://localhost:${port}/"
}

check_installed_files() {
    local version plugin file=users/includes/user_spice_ver.php
    if [[ -e "${file}" ]]; then
        version="$(installed_userspice_version "${file}")"
        [[ "${version}" == "${USERSPICE_VERSION}" ]] || refuse \
            "users/ holds UserSpice '${version:-unknown}', and this setup installs ${USERSPICE_VERSION}. The script does not upgrade UserSpice."
    fi
    for plugin in sendinblue getsettings autoassignun; do
        if [[ -e "usersc/plugins/${plugin}" ]] && ! plugin_is_complete "${plugin}"; then
            refuse "usersc/plugins/${plugin} is not complete. Move it out of usersc/plugins/. The setup then downloads the plugin."
        fi
    done
}

check_platform() {
    local release="${SETUP_OS_RELEASE:-/proc/sys/kernel/osrelease}" kernel=""
    PLATFORM="$(uname -s)"
    IS_WSL=0
    case "${PLATFORM}" in
        Darwin) ;;
        Linux)
            [[ ! -r "${release}" ]] || kernel="$(lower "$(cat "${release}")")"
            [[ "${kernel}" != *microsoft* ]] || IS_WSL=1
            ;;
        *) refuse "This system is '${PLATFORM}'. Use macOS, Linux, or WSL2 on Windows." ;;
    esac
    if [[ ${IS_WSL} -eq 1 && "${REPO_ROOT}" == /mnt/[a-zA-Z]/* ]]; then
        refuse "The clone is on a Windows drive (${REPO_ROOT}), which does not keep file modes. Clone it in the WSL file system, for example in your home folder."
    fi
}

check_guards() {
    if [[ "${SETUP_EUID:-${EUID}}" == 0 ]]; then
        refuse "You are root. Run the script as your own user, without sudo."
    fi
    if command -v git >/dev/null 2>&1 && ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        refuse "${REPO_ROOT} is not a git clone. Get the code with git clone, not as a zip file."
    fi
    [[ "${LEVEL}" == full ]] || return 0

    if [[ -e "${SETUP_DOCKERENV_PATH:-/.dockerenv}" ]]; then
        refuse "This is a container. Run the script on the host. It starts the containers."
    fi
    local file
    for file in .env .env.test.local; do
        if [[ -e "${file}" || -L "${file}" ]]; then
            check_env_file "${file}"
        fi
    done
    check_database_names
    check_ports
    check_installed_files
    check_compose_project
    check_env_advice
}

preflight() {
    check_platform
    check_tools
    check_guards
}

print_problems() {
    if [[ ${#MISSING_TOOLS[@]} -gt 0 ]]; then
        printf 'Missing tools:\n'
        print_list "${MISSING_TOOLS[@]}"
    fi
    if [[ ${#REFUSALS[@]} -gt 0 ]]; then
        printf 'The setup cannot run here:\n'
        print_list "${REFUSALS[@]}"
    fi
}

stop_on_problems() {
    if [[ ${#MISSING_TOOLS[@]} -gt 0 || ${#REFUSALS[@]} -gt 0 ]]; then
        print_problems >&2
        die "The script changed nothing. Correct each item above, then run it again."
    fi
}

# --- Check mode --------------------------------------------------------------

check_dependencies() {
    [[ -f vendor/autoload.php ]] || gap "The PHP dependencies (vendor/)."
    [[ -d node_modules ]] || gap "The Node dependencies (node_modules/)."
    # The last file that scripts/build.js writes.
    [[ -f usersc/js/versatiles-colorful.json ]] || gap "The frontend build (usersc/js/, usersc/css/)."
    if [[ "$(git config core.hooksPath 2>/dev/null || true)" != .githooks ]]; then
        gap "The git hooks (core.hooksPath is not .githooks)."
    fi
}

check_plugins() {
    local plugin flags=usersc/plugins/plugins.ini.php
    for plugin in sendinblue getsettings autoassignun; do
        [[ -e "usersc/plugins/${plugin}" ]] || gap "The plugin ${plugin} (usersc/plugins/${plugin})."
    done
    for plugin in hooker sendinblue getsettings autoassignun; do
        if ! grep -qE "^[[:space:]]*${plugin}[[:space:]]*=[[:space:]]*\"?1\"?[[:space:]]*$" "${flags}" 2>/dev/null; then
            gap "The activation of the plugin ${plugin} (${flags})."
        fi
    done
}

# Usage: check_database_content <env file> <site|tests> <name of the database>
check_database_content() {
    local output line
    output="$(app_exec php scripts/setup/activate-plugins.php --check "$2" --env-file "$1")" \
        || die "Cannot check the plugins in the database in $1."
    while IFS= read -r line; do
        [[ -z "${line}" ]] || gap "$3: ${line}"
    done <<< "${output}"
}

check_databases() {
    local running
    if ! running="$(docker compose ps --status running --services)"; then
        gap "The list of running services. Docker Compose failed, so the check did not read the databases."
        return 0
    fi
    if ! grep -qx app <<< "${running}"; then
        gap "The running Docker stack. The check did not read the databases."
        return 0
    fi
    # The helpers need Composer's autoloader.
    [[ -f vendor/autoload.php ]] || return 0

    if [[ -f .env ]]; then
        read_db_state .env
        if [[ "${DB_STATE}" == empty ]]; then
            gap "The development database and its admin account."
        else
            read_migration_state .env
            [[ "${MIGRATION_STATE}" == current ]] || gap "New migrations in the development database."
            check_database_content .env site "The development database"
        fi
    fi
    if [[ -f .env.test.local ]]; then
        read_db_state .env.test.local
        read_migration_state .env.test.local
        if [[ "${MIGRATION_STATE}" == behind || -e "${TEST_DB_MARKER}" ]]; then
            gap "A current integration test database."
        else
            check_database_content .env.test.local tests "The integration test database"
        fi
    fi
}

report_check() {
    print_problems
    if [[ "${LEVEL}" == full ]]; then
        [[ -e .env ]] || gap "The file .env."
        [[ -e .env.test.local ]] || gap "The file .env.test.local."
        if [[ ! -e users/includes/user_spice_ver.php ]]; then
            gap "UserSpice ${USERSPICE_VERSION} (users/)."
        elif ! userspice_is_complete; then
            gap "UserSpice, which has no record of a complete copy. The setup adds the missing files and keeps the others."
        fi
        check_plugins
    fi
    check_dependencies
    # With a problem above, the containers can belong to a different target.
    if [[ "${LEVEL}" == full && ${#MISSING_TOOLS[@]} -eq 0 && ${#REFUSALS[@]} -eq 0 ]]; then
        check_databases
    fi
    if [[ ${#MISSING_TOOLS[@]} -gt 0 || ${#REFUSALS[@]} -gt 0 || ${GAP_COUNT} -gt 0 ]]; then
        printf '\nThe check changed nothing.\n'
        exit 1
    fi
    printf 'Nothing is missing. The check changed nothing.\n'
}
