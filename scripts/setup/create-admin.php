<?php

declare(strict_types=1);

/**
 * Create the master admin account (users.id 1) in a development database.
 *
 * users/init.php gives id 1 full access ($master_account = [1]). On a schema
 * built without the UserSpice web installer, the first migration to add a user
 * gives id 1 to the `noowner` system account. This script moves `noowner` to a
 * new id, with each row that refers to it, and creates the admin as id 1.
 *
 * Usage: php scripts/setup/create-admin.php [--env-file <path>] [--email <address>]
 *            [--username <name>] [--password-file <path>]
 *        php scripts/setup/create-admin.php --new-password [--username <name>] ...
 *
 * With --new-password, the script only prints `username=...` and a random
 * `password=...`, and reads no database. setup.sh then has the password before
 * the account exists.
 *
 * The password comes from --password-file, else from SETUP_ADMIN_PASSWORD, else
 * the script makes a random one. There is no password option, because other
 * processes can read the command line.
 *
 * Output for a new admin: the lines `created`, `email=...`, `username=...`, and
 * `password=...` only for a random password. If id 1 is already a real user,
 * the output is `exists` and nothing changes.
 */

require_once __DIR__ . '/SetupEnvironment.php';

use ElanRegistry\Car\EmailAddress;

SetupEnvironment::installErrorHandling();

const SETUP_ADMIN_ID = 1;
const SETUP_NOOWNER = 'noowner';

/** example.com is a reserved name (RFC 2606), so the address belongs to no person. */
const SETUP_DEFAULT_EMAIL = 'admin@example.com';
const SETUP_DEFAULT_USERNAME = 'admin';

/** bcrypt ignores each byte after this one. */
const SETUP_MAX_PASSWORD_BYTES = 72;

/** The permission rows of a registered user (1) and an administrator (2). */
const SETUP_ADMIN_PERMISSIONS = [1, 2];

/**
 * The columns that hold a users.id, in any table.
 *
 * `crons.createdby` is not here: the migrations write 1 there to mean the
 * master admin, not `noowner`.
 *
 * Add each new users.id column name here. Nothing checks this list.
 */
const SETUP_USER_ID_COLUMNS = [
    'user_id', 'fkUserID', 'created_by', 'requested_by_user_id', 'deleted_by', 'original_user_id',
    'restored_by', 'added_by', 'last_user', 'last_update_by', 'dismissed_by', 'cloak_from',
    'msg_from', 'msg_to',
];

/** Columns that hold a users.id but have a name that is too general for the list above. */
const SETUP_USER_ID_TABLE_COLUMNS = [['audit', 'user'], ['us_saas_orgs', 'owner']];

/**
 * Read the password that the caller gave, or null when there is none.
 *
 * @throws \RuntimeException When the file cannot be read
 */
function setupGivenPassword(?string $file): ?string
{
    if ($file === null) {
        $password = getenv('SETUP_ADMIN_PASSWORD');

        return $password === false ? null : $password;
    }

    $content = is_file($file) && is_readable($file) ? file_get_contents($file) : false;
    if ($content === false) {
        throw new \RuntimeException("Cannot read the password file {$file}.");
    }

    // An editor adds one line ending. The pattern removes only one.
    return (string) preg_replace('/(?:\r\n|\n|\r)\z/', '', $content);
}

/**
 * Make a random password that passes the UserSpice strength rules
 * (users/helpers/us_helpers.php, userSpicePasswordStrength()).
 */
function setupRandomPassword(): string
{
    // No characters that look the same in a terminal (0/O, 1/l/I).
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '-_.'];
    $random = new \Random\Randomizer();

    $password = $random->getBytesFromString(implode('', $sets), 20);
    foreach ($sets as $set) {
        $password .= $random->getBytesFromString($set, 1);
    }

    return $random->shuffleBytes($password);
}

/**
 * @param array<string, mixed> $settings The settings row
 * @throws \InvalidArgumentException When a value is not valid for an account
 */
function setupValidateAccount(array $settings, string $email, string $username, string $password): void
{
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 100) {
        throw new \InvalidArgumentException('The admin email is not a valid address of at most 100 characters.');
    }

    [$minimum, $maximum] = [(int) $settings['min_un'], (int) $settings['max_un']];
    if (
        preg_match('/^[A-Za-z0-9._-]+$/D', $username) !== 1
        || strlen($username) < $minimum
        || strlen($username) > $maximum
    ) {
        throw new \InvalidArgumentException(
            "The admin username must have {$minimum} to {$maximum} characters: letters, digits, '.', '_' or '-'."
        );
    }

    $minimum = max(1, (int) $settings['min_pw']);
    if (strlen($password) < $minimum || strlen($password) > SETUP_MAX_PASSWORD_BYTES) {
        throw new \InvalidArgumentException(
            "The admin password must have {$minimum} to " . SETUP_MAX_PASSWORD_BYTES . ' bytes.'
        );
    }
    // A login form cannot send these, so the account would be locked.
    if (!mb_check_encoding($password, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
        throw new \InvalidArgumentException(
            'The admin password must be one line of UTF-8 text with no control characters.'
        );
    }
}

/**
 * Point each row that refers to one user id at another id.
 */
function setupMoveUserReferences(PDO $pdo, int $from, int $to): void
{
    $columns = SetupEnvironment::run(
        $pdo,
        "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name, c.EXTRA AS extra
           FROM information_schema.COLUMNS c
           JOIN information_schema.TABLES t
             ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
          WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'"
    )->fetchAll();

    $names = array_map(strtolower(...), SETUP_USER_ID_COLUMNS);
    $keepTimestamps = [];
    foreach ($columns as $column) {
        if (stripos((string) $column['extra'], 'on update') !== false) {
            // Without this, MySQL sets the column to the current time.
            $keepTimestamps[$column['table_name']] =
                ", `{$column['column_name']}` = `{$column['column_name']}`";
        }
    }

    // The new id is not a change of owner, so the cars_update trigger must not
    // add a cars_hist row. The trigger tests this session variable.
    $pdo->exec('SET @disable_triggers = 1');
    foreach ($columns as $column) {
        [$table, $name] = [(string) $column['table_name'], (string) $column['column_name']];
        if (
            in_array(strtolower($name), $names, true)
            || in_array([$table, $name], SETUP_USER_ID_TABLE_COLUMNS, true)
        ) {
            SetupEnvironment::run(
                $pdo,
                "UPDATE `{$table}` SET `{$name}` = ?" . ($keepTimestamps[$table] ?? '') . " WHERE `{$name}` = ?",
                [$to, $from]
            );
        }
    }
    $pdo->exec('SET @disable_triggers = NULL');
}

/**
 * Insert the admin row and make its id 1. The caller holds the transaction.
 *
 * @param array<string, string|int> $account Column values without the id
 */
function setupInsertAdmin(PDO $pdo, array $account, bool $moveNoowner): void
{
    if (!$moveNoowner) {
        $account['id'] = SETUP_ADMIN_ID;
    }
    SetupEnvironment::run(
        $pdo,
        'INSERT INTO users (`' . implode('`, `', array_keys($account)) . '`) VALUES ('
        . implode(', ', array_fill(0, count($account), '?')) . ')',
        array_values($account)
    );
    if (!$moveNoowner) {
        return;
    }

    // Exchange the two ids. MySQL gives the new id, so it was never the id of a
    // deleted user. There is no DELETE, because a trigger on `users` records
    // the address of each deleted account.
    $newId = (int) $pdo->lastInsertId();
    foreach ([[SETUP_ADMIN_ID, -1], [$newId, SETUP_ADMIN_ID], [-1, $newId]] as [$from, $to]) {
        SetupEnvironment::run($pdo, 'UPDATE users SET id = ? WHERE id = ?', [$to, $from]);
    }
    setupMoveUserReferences($pdo, SETUP_ADMIN_ID, $newId);
}

$arguments = array_slice($argv, 1);
$options = SetupEnvironment::parseOptions(
    array_values(array_diff($arguments, ['--new-password'])),
    ['env-file', 'email', 'username', 'password-file']
);
if (in_array('--new-password', $arguments, true)) {
    echo 'username=' . ($options['username'] ?? SETUP_DEFAULT_USERNAME) . "\npassword=" . setupRandomPassword() . "\n";
    exit(0);
}
$pdo = SetupEnvironment::load($options['env-file'] ?? null)->connect();

// A failure below ends the process. MySQL then discards the open transaction.
$pdo->beginTransaction();

$current = SetupEnvironment::run($pdo, 'SELECT username FROM users WHERE id = ? FOR UPDATE', [SETUP_ADMIN_ID])
    ->fetchColumn();
if ($current !== false && $current !== SETUP_NOOWNER) {
    $pdo->rollBack();
    echo "exists\n";
    exit(0);
}

$settings = SetupEnvironment::run(
    $pdo,
    'SELECT min_un, max_un, min_pw, default_language FROM settings WHERE id = 1'
)->fetch();
if ($settings === false) {
    throw new \RuntimeException('The settings table has no row. Run the migrations first.');
}

$email = $options['email'] ?? SETUP_DEFAULT_EMAIL;
$username = $options['username'] ?? SETUP_DEFAULT_USERNAME;
$givenPassword = setupGivenPassword($options['password-file'] ?? null);
$password = $givenPassword ?? setupRandomPassword();
setupValidateAccount($settings, $email, $username, $password);

// The same rule as User::create(): a login accepts a username or an email.
$taken = SetupEnvironment::run(
    $pdo,
    'SELECT 1 FROM users WHERE username IN (?, ?) OR email IN (?, ?) LIMIT 1',
    [$username, $email, $username, $email]
)->fetchColumn();
if ($taken !== false) {
    throw new \RuntimeException('Another account already uses the admin username or email.');
}

$now = date('Y-m-d H:i:s');
setupInsertAdmin($pdo, [
    'username' => $username,
    'email' => $email,
    'password' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 13]),
    'fname' => 'Local',
    'lname' => 'Admin',
    'permissions' => 1,
    'active' => 1,
    'email_verified' => 1,
    'oauth_tos_accepted' => 1,
    'language' => (string) ($settings['default_language'] ?: 'en-US'),
    'join_date' => $now,
    'created' => $now,
    'modified' => $now,
], $current === SETUP_NOOWNER);

foreach (SETUP_ADMIN_PERMISSIONS as $permission) {
    SetupEnvironment::run(
        $pdo,
        'INSERT INTO user_permission_matches (user_id, permission_id) VALUES (?, ?)',
        [SETUP_ADMIN_ID, $permission]
    );
}

// The same columns as usersc/scripts/during_user_creation.php.
SetupEnvironment::run(
    $pdo,
    "INSERT INTO profiles (user_id, bio, city, state, country, email_address_since, email_address_seen)
     VALUES (?, ?, '', '', '', ?, ?)",
    [SETUP_ADMIN_ID, "automatically added - {$now}", $now, EmailAddress::normalize($email)]
);

$pdo->commit();

echo "created\nemail={$email}\nusername={$username}\n";
if ($givenPassword === null) {
    echo "password={$password}\n";
}
