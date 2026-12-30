<?php

declare(strict_types=1);

/**
 * Report whether a development database holds data that must be kept.
 *
 * scripts/setup.sh runs this before it drops and rebuilds a database, so any
 * doubt is an error: exit code 1 and nothing on stdout.
 *
 * Usage: php scripts/setup/db-state.php [--env-file <path>]
 *
 * Output:
 *   empty      The database does not exist, has no tables, or has no car and
 *              no user other than `noowner`.
 *   has-data   Anything else that the script can read.
 *
 * Rows with no `users` table are an error.
 */

require_once __DIR__ . '/SetupEnvironment.php';

SetupEnvironment::installErrorHandling();

/** MySQL ER_BAD_DB_ERROR. A user without a grant gets 1044 instead, which stays an error. */
const MYSQL_UNKNOWN_DATABASE = 1049;

/**
 * @throws \RuntimeException When a table has rows but there is no users table
 * @throws PDOException When a query fails
 */
function setupDatabaseIsEmpty(PDO $pdo): bool
{
    $tables = SetupEnvironment::run(
        $pdo,
        "SELECT TABLE_NAME FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
    )->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array('users', $tables, true)) {
        // An interrupted provision-schema.sh run leaves some tables, all without rows.
        foreach ($tables as $table) {
            $quoted = '`' . str_replace('`', '``', (string) $table) . '`';
            if (SetupEnvironment::run($pdo, "SELECT 1 FROM {$quoted} LIMIT 1")->fetchColumn() !== false) {
                throw new \RuntimeException("The database has rows in {$table} but no users table.");
            }
        }

        return true;
    }

    // BINARY: the column collation ignores case and accents, and only the exact name is the system account.
    $realUser = SetupEnvironment::run(
        $pdo,
        'SELECT 1 FROM users WHERE BINARY username <> ? LIMIT 1',
        ['noowner']
    )->fetchColumn();
    if ($realUser !== false) {
        return false;
    }

    return !in_array('cars', $tables, true)
        || SetupEnvironment::run($pdo, 'SELECT 1 FROM cars LIMIT 1')->fetchColumn() === false;
}

$options = SetupEnvironment::parseOptions(array_slice($argv, 1), ['env-file']);
$environment = SetupEnvironment::load($options['env-file'] ?? null);

try {
    $pdo = $environment->connect();
} catch (PDOException $e) {
    if ($e->getCode() !== MYSQL_UNKNOWN_DATABASE) {
        throw $e;
    }
    $pdo = null;
}

echo $pdo === null || setupDatabaseIsEmpty($pdo) ? 'empty' : 'has-data', "\n";
