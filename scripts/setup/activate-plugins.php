<?php

declare(strict_types=1);

/**
 * Install, activate and configure the UserSpice plugins that the registry needs,
 * without the Plugin Manager page.
 *
 * The script runs each plugin's own install.php, activate.php and migrate.php as
 * user id 1. For the site database, it then sets each setting that is empty or
 * has the stock value, such as the stock verify_url and tag_mode `off`, and keeps
 * each other value. It also sets an empty settings.cron_ip to `off`, and writes
 * sendinblue/override.php if that file does not exist. For the test database
 * (--database tests), it sets none of these and no site language, because the
 * integration tests use the plugin tables but expect no settings. A second run
 * enables the required plugins again in plugins.ini.php, because the site does
 * not work without them.
 *
 * Usage: php scripts/setup/activate-plugins.php [--env-file <path>]
 *            [--plugins-dir <path>] [--database <site|tests>] [--site-url <url>]
 *        php scripts/setup/activate-plugins.php --check <site|tests>
 *            [--env-file <path>]
 *
 * --check changes nothing. It prints one line for each item that the database
 * does not have, and nothing when the database is complete. `tests` checks only
 * the plugins. `site` also checks the admin account, the site language, cron_ip
 * and the email row. It does not read plugins.ini.php.
 *
 * --plugins-dir is a test seam. It replaces usersc/plugins/ for this run: the
 * plugin files, plugins.ini.php and override.php. The plugins find their files through
 * $abs_us_root, so the script makes a temporary site root of symbolic links in
 * which usersc/plugins points at that directory.
 *
 * The plugin files use $user, $db and $master_account from the global scope, so
 * this file loads them from its top level and not from a function.
 */

require_once __DIR__ . '/SetupEnvironment.php';

SetupEnvironment::installErrorHandling();

const SETUP_PLUGINS = ['sendinblue', 'getsettings', 'autoassignun'];

/** Hooker needs only its flag: UserSpice 6.2.1 runs the tracked hooks when it is 1. */
const SETUP_FLAGS = ['hooker', ...SETUP_PLUGINS];

/** The stock installer value, with and without the final slash. It names no real site. */
const SETUP_UNSET_URLS = ['', 'http://localhost/userspice', 'http://localhost/userspice/'];

/** The name of a file in users/lang/. create-admin.php uses the same default. */
const SETUP_DEFAULT_LANGUAGE = 'en-US';

/** The hooks that the plugin installers register: plugin, page, position. */
const SETUP_PLUGIN_HOOKS = [
    ['getsettings', 'login.php', 'bottom'],
    ['autoassignun', 'joinAttempt', 'body'],
    ['autoassignun', 'join.php', 'bottom'],
];

/** Values for a local install. example.com is a reserved name (RFC 2606). */
const SETUP_BREVO_DEFAULTS = [
    'key' => 'local-test',
    'from' => 'registry@example.com',
    'reply' => 'registry@example.com',
    'from_name' => 'Elan Registry (local)',
];

/**
 * @throws \RuntimeException When a plugin directory is missing or not complete
 */
function setupCheckPluginFiles(string $pluginsDir): void
{
    foreach (SETUP_PLUGINS as $plugin) {
        foreach (['install.php', 'activate.php', 'plugin_info.php'] as $file) {
            if (!is_file("{$pluginsDir}/{$plugin}/{$file}")) {
                throw new \RuntimeException("The plugin file {$pluginsDir}/{$plugin}/{$file} is missing.");
            }
        }
    }
    $brevo = "{$pluginsDir}/sendinblue";
    if (!is_file("{$brevo}/override.php") && !is_file("{$brevo}/override.RENAME.php")) {
        throw new \RuntimeException("The plugin file {$brevo}/override.RENAME.php is missing.");
    }
}

/**
 * Set each flag to 1 in plugins.ini.php and keep all other lines.
 *
 * @throws \RuntimeException When the file cannot be parsed or written
 */
function setupWritePluginFlags(string $iniFile): void
{
    // This line stops a web request from showing the file.
    $guard = ';<?php die();?>';
    $content = is_file($iniFile) ? file_get_contents($iniFile) : '';
    if ($content === false || parse_ini_string($content, true) === false) {
        throw new \RuntimeException("Cannot parse {$iniFile}. Correct it or delete it, then run setup again.");
    }

    $new = str_starts_with($content, $guard) ? $content : $guard . PHP_EOL . $content;
    foreach (SETUP_FLAGS as $flag) {
        $new = (string) preg_replace("/^[ \t]*{$flag}[ \t]*=[^\r\n]*/m", "{$flag} = 1", $new, -1, $count);
        if ($count === 0) {
            // Directly after the guard line, so the flag is not in an ini section.
            $new = $guard . PHP_EOL . "{$flag} = 1" . PHP_EOL . ltrim(substr($new, strlen($guard)), "\r\n");
        }
    }

    $flags = parse_ini_string($new, true);
    foreach (SETUP_FLAGS as $flag) {
        if (!is_array($flags) || ($flags[$flag] ?? null) !== '1') {
            throw new \RuntimeException("Cannot set {$flag} = 1 in {$iniFile}.");
        }
    }
    if ($new !== $content && file_put_contents($iniFile, $new, LOCK_EX) !== strlen($new)) {
        throw new \RuntimeException("Cannot write {$iniFile}.");
    }
}

/**
 * @throws \RuntimeException When the link cannot be made
 */
function setupMakeLink(string $target, string $link): void
{
    if (!symlink($target, $link)) {
        throw new \RuntimeException("Cannot make the link {$link}.");
    }
}

/**
 * Delete the links and directories that setupLinkedSiteRoot() made.
 */
function setupRemoveLinkedSiteRoot(string $linkedRoot): void
{
    foreach (["{$linkedRoot}/usersc", $linkedRoot] as $directory) {
        if (is_dir($directory)) {
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                // unlink() deletes a link and not its target.
                unlink("{$directory}/{$entry}");
            }
            rmdir($directory);
        }
    }
}

/**
 * Make a site root of symbolic links in which usersc/plugins is $pluginsDir.
 * The process deletes the links when it ends.
 *
 * @throws \RuntimeException When a directory or link cannot be made
 */
function setupLinkedSiteRoot(string $siteRoot, string $pluginsDir): string
{
    $linkedRoot = sys_get_temp_dir() . '/elan-setup-' . bin2hex(random_bytes(8));
    register_shutdown_function(setupRemoveLinkedSiteRoot(...), $linkedRoot);

    foreach ([['', 'usersc'], ['/usersc', 'plugins']] as [$directory, $except]) {
        if (!mkdir($linkedRoot . $directory, 0700)) {
            throw new \RuntimeException("Cannot make the directory {$linkedRoot}{$directory}.");
        }
        foreach (array_diff((array) scandir($siteRoot . $directory), ['.', '..', $except]) as $entry) {
            setupMakeLink("{$siteRoot}{$directory}/{$entry}", "{$linkedRoot}{$directory}/{$entry}");
        }
    }
    setupMakeLink($pluginsDir, "{$linkedRoot}/usersc/plugins");

    // users/classes/Server.php finds the root from the real path of the script
    // file, so this one must be a file and not a link.
    unlink("{$linkedRoot}/z_us_root.php");
    if (!copy("{$siteRoot}/z_us_root.php", "{$linkedRoot}/z_us_root.php")) {
        throw new \RuntimeException("Cannot copy z_us_root.php to {$linkedRoot}.");
    }

    return $linkedRoot;
}

/**
 * Find what the plugin's own files did not do. They report a failure only in a
 * session message and the logs table.
 *
 * @return list<string> One sentence for each problem
 */
function setupPluginGaps(PDO $pdo): array
{
    $gaps = [];
    foreach (SETUP_PLUGINS as $plugin) {
        $statuses = SetupEnvironment::run($pdo, 'SELECT status FROM us_plugins WHERE plugin = ?', [$plugin])
            ->fetchAll(PDO::FETCH_COLUMN);
        if ($statuses !== ['active']) {
            $gaps[] = "The {$plugin} installer did not record one active plugin. us_plugins has: "
                . ($statuses === [] ? 'no row' : implode(', ', $statuses)) . '.';
        }
    }

    foreach (SETUP_PLUGIN_HOOKS as $hook) {
        $found = SetupEnvironment::run(
            $pdo,
            'SELECT 1 FROM us_plugin_hooks WHERE folder = ? AND page = ? AND position = ? LIMIT 1',
            $hook
        )->fetchColumn();
        if ($found === false) {
            $gaps[] = "The {$hook[0]} installer did not register its hook for {$hook[1]}.";
        }
    }

    // sendinblue migration 00008 adds both. The registry and its tests need them.
    foreach ([['plg_sendinblue', 'tag_mode'], ['plg_sendinblue_messages', 'tags']] as $column) {
        $found = SetupEnvironment::run(
            $pdo,
            'SELECT 1 FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            $column
        )->fetchColumn();
        if ($found === false) {
            $gaps[] = "The sendinblue migrations did not add {$column[0]}.{$column[1]}. "
                . 'Version 1.8.0 or later is necessary.';
        }
    }

    return $gaps;
}

/**
 * Find what a complete setup adds to the site database and this one does not have.
 *
 * @return list<string> One sentence for each problem
 */
function setupSiteGaps(PDO $pdo): array
{
    $gaps = [];
    $username = SetupEnvironment::run($pdo, 'SELECT username FROM users WHERE id = 1')->fetchColumn();
    if ($username === false || $username === 'noowner') {
        $gaps[] = 'There is no admin account. User id 1 is ' . ($username === false ? 'missing.' : 'noowner.');
    }
    $language = SetupEnvironment::run($pdo, 'SELECT default_language FROM settings LIMIT 1')->fetchColumn();
    if ($language === false || (string) $language === '') {
        $gaps[] = 'The site language (settings.default_language) is not set.';
    }
    if (SetupEnvironment::run($pdo, "SELECT 1 FROM settings WHERE cron_ip IS NULL OR cron_ip = ''")->fetchColumn()) {
        $gaps[] = 'The cron allowlist (settings.cron_ip) is empty, so each caller can run cron.php.';
    }
    if (SetupEnvironment::run($pdo, 'SELECT 1 FROM email LIMIT 1')->fetchColumn() === false) {
        $gaps[] = 'The email table has no settings row.';
    }

    return [...$gaps, ...setupPluginGaps($pdo)];
}

/**
 * Set the site language if it has no value. Only the web installer sets it, and
 * without it UserSpice shows "{ Missing Text }" for each string.
 *
 * @throws \RuntimeException When the settings table has no row
 */
function setupConfigureLanguage(PDO $pdo): void
{
    SetupEnvironment::run(
        $pdo,
        "UPDATE settings SET default_language = ? WHERE default_language IS NULL OR default_language = ''",
        [SETUP_DEFAULT_LANGUAGE]
    );
    if (SetupEnvironment::run($pdo, 'SELECT 1 FROM settings LIMIT 1')->fetchColumn() === false) {
        throw new \RuntimeException('The settings table has no row. Provision the schema again.');
    }
}

/**
 * Set cron_ip to `off` if it has no value. A fresh database has none, and
 * CronRequestGate then admits each caller of users/cron/cron.php.
 */
function setupConfigureCron(PDO $pdo): void
{
    SetupEnvironment::run($pdo, "UPDATE settings SET cron_ip = 'off' WHERE cron_ip IS NULL OR cron_ip = ''");
}

/**
 * Set each Brevo setting that is empty, and tag_mode also when it is `off`, the
 * column default. Make override.php from the plugin's template if it does not
 * exist.
 *
 * @throws \RuntimeException When the installer made no settings row, or when
 *                           override.php cannot be written
 */
function setupConfigureBrevo(PDO $pdo, string $brevoDir): void
{
    $row = SetupEnvironment::run($pdo, 'SELECT * FROM plg_sendinblue ORDER BY id LIMIT 1')->fetch();
    if ($row === false) {
        throw new \RuntimeException('The sendinblue installer made no row in plg_sendinblue.');
    }

    foreach (SETUP_BREVO_DEFAULTS as $column => $default) {
        if (trim((string) $row[$column]) === '') {
            SetupEnvironment::run(
                $pdo,
                "UPDATE plg_sendinblue SET `{$column}` = ? WHERE id = ?",
                [$default, $row['id']]
            );
        }
    }
    // 'caller' is the plugin option "Calling file name": it tags each mail with
    // the sending file. The tags that the registry logic needs are explicit in
    // each send call (see AppConstants::OWNER_CONTACT_EMAIL_TAG).
    SetupEnvironment::run(
        $pdo,
        "UPDATE plg_sendinblue SET tag_mode = 'caller' WHERE id = ? AND tag_mode IN ('', 'off')",
        [$row['id']]
    );

    $override = "{$brevoDir}/override.php";
    if (!file_exists($override) && !copy("{$brevoDir}/override.RENAME.php", $override)) {
        throw new \RuntimeException("Cannot write {$override}.");
    }
}

/**
 * Make sure that the email settings row exists. In an existing row, set
 * verify_url if it is empty or has the stock value.
 */
function setupConfigureEmail(PDO $pdo, string $siteUrl): void
{
    $row = SetupEnvironment::run($pdo, 'SELECT id, verify_url FROM email ORDER BY id LIMIT 1')->fetch();
    if ($row === false) {
        // Only the web installer adds this row, and login.php and join.php read
        // it without a check. The login page hides "Forgot password" when
        // email_login is empty or the stock value.
        SetupEnvironment::run(
            $pdo,
            "INSERT INTO email
                (id, website_name, smtp_server, smtp_port, email_login, email_pass, from_name, from_email,
                 transport, verify_url, email_act)
             VALUES (1, 'Elan Registry', 'localhost', 25, ?, '', ?, ?, '', ?, 0)",
            [
                SETUP_BREVO_DEFAULTS['from'],
                SETUP_BREVO_DEFAULTS['from_name'],
                SETUP_BREVO_DEFAULTS['from'],
                $siteUrl,
            ]
        );
    } elseif ($siteUrl !== '' && in_array($row['verify_url'], SETUP_UNSET_URLS, true)) {
        SetupEnvironment::run($pdo, 'UPDATE email SET verify_url = ? WHERE id = ?', [$siteUrl, $row['id']]);
    }
}

$setupOptions = SetupEnvironment::parseOptions(
    array_slice($argv, 1),
    ['env-file', 'plugins-dir', 'database', 'site-url', 'check']
);

if (isset($setupOptions['check'])) {
    if (!in_array($setupOptions['check'], ['site', 'tests'], true)) {
        throw new \InvalidArgumentException("--check must be 'site' or 'tests'.");
    }
    if (array_diff(array_keys($setupOptions), ['check', 'env-file']) !== []) {
        throw new \InvalidArgumentException('--check accepts only --env-file.');
    }
    $setupPdo = SetupEnvironment::load($setupOptions['env-file'] ?? null)->connect();
    // MySQL then refuses each write on this connection.
    $setupPdo->exec('SET SESSION TRANSACTION READ ONLY');
    $setupGaps = $setupOptions['check'] === 'site' ? setupSiteGaps($setupPdo) : setupPluginGaps($setupPdo);
    foreach ($setupGaps as $setupGap) {
        echo $setupGap, "\n";
    }
    exit(0);
}

$setupDatabase = $setupOptions['database'] ?? 'site';
if (!in_array($setupDatabase, ['site', 'tests'], true)) {
    throw new \InvalidArgumentException("--database must be 'site' or 'tests'.");
}
$setupSiteUrl = $setupOptions['site-url'] ?? '';
if ($setupDatabase === 'tests' && $setupSiteUrl !== '') {
    throw new \InvalidArgumentException('--site-url has no effect with --database tests.');
}
if ($setupSiteUrl !== '') {
    // The email templates add a path directly to this value.
    $setupSiteUrl = rtrim($setupSiteUrl, '/') . '/';
    if (
        filter_var($setupSiteUrl, FILTER_VALIDATE_URL) === false
        || preg_match('#^https?://[^?\#]+$#Di', $setupSiteUrl) !== 1
        || strlen($setupSiteUrl) > 255
    ) {
        throw new \InvalidArgumentException('--site-url must be an http or https URL with no query.');
    }
}

$setupSiteRoot = dirname(__DIR__, 2);
$setupPluginsDir = realpath($setupOptions['plugins-dir'] ?? "{$setupSiteRoot}/usersc/plugins");
if ($setupPluginsDir === false) {
    throw new \RuntimeException('The plugins directory does not exist.');
}
setupCheckPluginFiles($setupPluginsDir);

$setupEnvironment = SetupEnvironment::load($setupOptions['env-file'] ?? null);
// Connect before users/init.php: its DB class ends the process with exit code 0
// when the connection fails.
$setupPdo = $setupEnvironment->connect();
if (SetupEnvironment::run($setupPdo, 'SELECT 1 FROM users WHERE id = 1')->fetchColumn() === false) {
    throw new \RuntimeException('There is no user with id 1. Run create-admin.php first.');
}

// Before users/init.php, which reads the language and the flags once when it starts.
if ($setupDatabase === 'site') {
    setupConfigureLanguage($setupPdo);
    setupConfigureCron($setupPdo);
}
setupWritePluginFlags("{$setupPluginsDir}/plugins.ini.php");

if ($setupPluginsDir !== realpath("{$setupSiteRoot}/usersc/plugins")) {
    $setupSiteRoot = setupLinkedSiteRoot($setupSiteRoot, $setupPluginsDir);
}

// UserSpice and the plugins can end the process with a redirect or die(), which
// give exit code 0. Report that as a failure, with the text they wrote.
register_shutdown_function(static function (): void {
    if (!defined('SETUP_PLUGINS_FINISHED')) {
        $output = ob_get_level() > 0 ? trim((string) ob_get_clean()) : '';
        fwrite(STDERR, "ERROR: The plugin setup did not finish. {$output}\n");
        exit(1);
    }
});
ob_start();

$setupEnvironment->exportToFramework();
$_SERVER['SCRIPT_FILENAME'] = "{$setupSiteRoot}/z_us_root.php";
$noMaintenanceRedirect = true;
// The plugins run require_once("init.php"), which PHP finds in the current directory.
chdir("{$setupSiteRoot}/users");
require_once "{$setupSiteRoot}/users/init.php";
$user = new User(1);

foreach (SETUP_PLUGINS as $setupPlugin) {
    foreach (['install.php', 'activate.php', 'migrate.php'] as $setupFile) {
        $setupPath = "{$setupSiteRoot}/usersc/plugins/{$setupPlugin}/{$setupFile}";
        if (is_file($setupPath)) {
            include $setupPath;
        }
    }
}

$setupGaps = setupPluginGaps($setupPdo);
if ($setupGaps !== []) {
    throw new \RuntimeException(implode(' ', $setupGaps));
}
if ($setupDatabase === 'site') {
    setupConfigureBrevo($setupPdo, "{$setupPluginsDir}/sendinblue");
    setupConfigureEmail($setupPdo, $setupSiteUrl);
}

ob_end_clean();
define('SETUP_PLUGINS_FINISHED', true);
echo 'activated ', implode(' ', SETUP_PLUGINS), "\n";
