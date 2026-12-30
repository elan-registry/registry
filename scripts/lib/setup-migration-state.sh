#!/usr/bin/env bash
#
# setup-migration-state.sh --env-file <path>
#
# Prints `current` if the database has each migration in database/migrations/,
# else `behind`. A database that does not exist is `behind`. Any error gives a
# non-zero exit code.
#
# scripts/setup.sh runs it in the app container. It does not use `phinx status`,
# which creates the phinxlog table, because setup.sh --check must change nothing.
#
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."

[[ $# -eq 2 && "$1" == --env-file && -f "$2" ]] || {
    echo "Usage: scripts/lib/setup-migration-state.sh --env-file <path>" >&2
    exit 1
}
ENV_FILE="$2"

# The same reading as provision-schema.sh: the first raw line.
read_env() {
    { grep -E "^$1=" "${ENV_FILE}" || true; } | head -n 1 | cut -d= -f2-
}

DB_NAME="$(read_env DB_NAME)"
# The name goes into SQL.
[[ "${DB_NAME}" =~ ^[A-Za-z0-9_-]+$ ]] || {
    echo "ERROR: DB_NAME in ${ENV_FILE} can contain only letters, digits, '_' and '-'." >&2
    exit 1
}
DB_HOST="$(read_env DB_HOST)"
DB_PORT="$(read_env DB_PORT)"
DB_USER="$(read_env DB_USER)"
MYSQL_PWD="$(read_env DB_PASS)"
export MYSQL_PWD

query() {
    # The db service has a self-signed certificate. Without this flag, the
    # MariaDB client of the image refuses it (ERROR 2026). With MYSQL_PWD and -P
    # it accepts the certificate, but prints a warning for each query.
    mysql --loose-skip-ssl-verify-server-cert -h "${DB_HOST}" -P "${DB_PORT:-3306}" -u "${DB_USER}" -N -B -e "$1"
}

# Assign first: `set -e` ignores a failed query inside `[[ ]]`, and an error
# that reads as `behind` makes setup.sh rebuild the database.
tables="$(query "SELECT COUNT(*) FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = '${DB_NAME}' AND TABLE_NAME = 'phinxlog'")"
if [[ "${tables}" != 1 ]]; then
    echo behind
    exit 0
fi

applied="$(query "SELECT version FROM \`${DB_NAME}\`.phinxlog WHERE end_time IS NOT NULL")"
for file in database/migrations/[0-9]*_*.php; do
    version="$(basename "${file}")"
    if ! grep -qxF "${version%%_*}" <<< "${applied}"; then
        echo behind
        exit 0
    fi
done
echo current
