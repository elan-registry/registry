<?php

declare(strict_types=1);

// Defense in depth: scripts/.htaccess denies web access. This also covers a
// server that ignores that file.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../../vendor/autoload.php';

use ElanRegistry\Database\SessionTimeZone;

/**
 * Shared guard, option parser and database connection for scripts/setup/*.php.
 *
 * scripts/setup.sh runs these helpers in the app container. They refuse each
 * target that is not the local Docker development database.
 */
final class SetupEnvironment
{
    /** The Docker Compose service name. The setup helpers accept no other host. */
    private const LOCAL_DB_HOST = 'db';

    private const LOCAL_ENVIRONMENT = 'development';

    private const DEFAULTS = ['DB_PORT' => '3306'];

    /**
     * @param array<string, string> $database The five DB_* values, by variable name
     */
    private function __construct(private readonly array $database)
    {
    }

    /**
     * Send each error to stderr with exit code 1, so stdout holds only results.
     */
    public static function installErrorHandling(): void
    {
        ini_set('display_errors', 'stderr');
        set_exception_handler(static function (\Throwable $e): void {
            // The message only. A trace can contain the database password.
            fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
            exit(1);
        });
    }

    /**
     * Parse `--name value` and `--name=value`.
     *
     * @param list<string> $arguments The command line without the script name
     * @param list<string> $allowed   Option names without the leading dashes
     * @return array<string, string> The given options
     * @throws \InvalidArgumentException On an unknown option or a missing value
     */
    public static function parseOptions(array $arguments, array $allowed): array
    {
        $options = [];
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            [$name, $value] = explode('=', $argument, 2) + [1 => null];
            if (!str_starts_with($name, '--') || !in_array(substr($name, 2), $allowed, true)) {
                throw new \InvalidArgumentException(
                    "Unknown option '{$name}'. Use: --" . implode(', --', $allowed)
                );
            }
            if ($value === null) {
                $value = array_shift($arguments);
            }
            if ($value === null || $value === '' || str_starts_with($value, '--')) {
                throw new \InvalidArgumentException("Option {$name} needs a value.");
            }
            $options[substr($name, 2)] = $value;
        }

        return $options;
    }

    /**
     * Read the settings and refuse a target that is not local development. It
     * also refuses to run outside a container.
     *
     * The DB_* values come only from the env file, as in provision-schema.sh. A
     * DB_* variable of the process with a different value is an error.
     * US_ENVIRONMENT can come from the process, the env file or the repository
     * .env. Each source that sets it must say `development`.
     *
     * @param string|null $envFile Path from --env-file, or null for the repository .env
     * @return self The checked settings
     * @throws \RuntimeException When the process is not in a container, when the
     *                           file cannot be read, or when a value is missing,
     *                           not clear, or not local
     */
    public static function load(?string $envFile): self
    {
        $repositoryFile = dirname(__DIR__, 2) . '/.env';
        $path = $envFile ?? $repositoryFile;
        $file = is_file($path) || $envFile !== null ? self::readEnvFile($path) : [];
        self::requireUnambiguousDatabaseLines($path, $file);

        // The test env file does not define US_ENVIRONMENT, so .env counts too.
        $repositoryValues = is_file($repositoryFile) ? self::readEnvFile($repositoryFile) : [];
        self::requireDevelopment([
            'the process environment' => getenv('US_ENVIRONMENT'),
            $path => $file['US_ENVIRONMENT'] ?? false,
            $repositoryFile => $repositoryValues['US_ENVIRONMENT'] ?? false,
        ], $repositoryFile);

        $database = [];
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $key) {
            $value = $file[$key] ?? '';
            if ($value === '') {
                $value = self::DEFAULTS[$key] ?? throw new \RuntimeException("{$key} is not set in {$path}.");
            }
            $processValue = getenv($key);
            if ($processValue !== false && $processValue !== $value) {
                // No values in the message, because one can be the password.
                throw new \RuntimeException(
                    "The process environment has a {$key} that differs from {$path}. Unset {$key}, then run this again."
                );
            }
            $database[$key] = $value;
        }

        if ($database['DB_HOST'] !== self::LOCAL_DB_HOST) {
            throw new \RuntimeException(
                "DB_HOST is '{$database['DB_HOST']}'. This script runs only against the Docker service '"
                . self::LOCAL_DB_HOST . "'."
            );
        }
        // Outside the Compose network, DNS can resolve `db` to a different machine.
        if (!file_exists('/.dockerenv')) {
            throw new \RuntimeException(
                'Run this script in the app container: docker compose exec -u www-data app php scripts/setup/...'
            );
        }
        if (!ctype_digit($database['DB_PORT'])) {
            throw new \RuntimeException("DB_PORT is '{$database['DB_PORT']}'. It must be a number.");
        }
        // DB_NAME goes into a PDO DSN, where `;` starts a new setting.
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $database['DB_NAME']) !== 1) {
            throw new \RuntimeException('DB_NAME can contain only letters, digits, "_" and "-".');
        }

        return new self($database);
    }

    /**
     * Connect to the target database.
     *
     * @return PDO A connection that throws on an error and uses the site time zone
     * @throws PDOException When the connection fails
     */
    public function connect(): PDO
    {
        date_default_timezone_set(SessionTimeZone::APP_TIMEZONE);

        return new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $this->database['DB_HOST'],
                $this->database['DB_PORT'],
                $this->database['DB_NAME']
            ),
            $this->database['DB_USER'],
            $this->database['DB_PASS'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                \Pdo\Mysql::ATTR_INIT_COMMAND => SessionTimeZone::initCommand(),
            ]
        );
    }

    /**
     * Make users/init.php use this database. Call this before users/init.php. Its
     * immutable Dotenv load keeps these values and does not replace them with the
     * values from .env.
     */
    public function exportToFramework(): void
    {
        foreach ($this->database as $key => $value) {
            $_ENV[$key] = $value;
        }
    }

    /**
     * Prepare and run one statement with bound values.
     *
     * @param PDO $pdo The connection
     * @param string $sql One statement with placeholders
     * @param array<int|string, scalar|null> $parameters
     * @return PDOStatement The statement after execution
     * @throws PDOException When the statement fails
     */
    public static function run(PDO $pdo, string $sql, array $parameters = []): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }

    /**
     * Refuse when a source sets US_ENVIRONMENT to a different value, or when no
     * source sets it.
     *
     * @param array<string, string|false> $sources        Source name => value, or false when not set
     * @param string                      $repositoryFile The .env that the error message names
     * @throws \RuntimeException When the target is not known to be local development
     */
    private static function requireDevelopment(array $sources, string $repositoryFile): void
    {
        $given = array_filter($sources, static fn (string|false $value): bool => $value !== false);
        foreach ($given as $source => $value) {
            if ($value !== self::LOCAL_ENVIRONMENT) {
                throw new \RuntimeException(
                    "US_ENVIRONMENT is '{$value}' in {$source}. This script runs only with '"
                    . self::LOCAL_ENVIRONMENT . "'. If this is a local development machine, correct it there."
                );
            }
        }
        if ($given === []) {
            throw new \RuntimeException(
                'US_ENVIRONMENT is not set. If this is a local development machine, add the line US_ENVIRONMENT='
                . self::LOCAL_ENVIRONMENT . " to {$repositoryFile}."
            );
        }
    }

    /**
     * @return array<string, string> Variable name => value, as Dotenv reads the file
     * @throws \RuntimeException When the file cannot be read or parsed
     */
    private static function readEnvFile(string $path): array
    {
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new \RuntimeException("Cannot read the env file {$path}.");
        }

        try {
            $values = \Dotenv\Dotenv::parse($content);
        } catch (\Dotenv\Exception\InvalidFileException) {
            // The Dotenv message quotes the line, which can hold a password.
            throw new \RuntimeException("Cannot parse the env file {$path}.");
        }

        return array_map(static fn (?string $value): string => (string) $value, $values);
    }

    /**
     * provision-schema.sh reads the first raw `KEY=value` line, and Dotenv
     * removes quotes and comments and keeps the last line. If the two disagree,
     * db-state.php would check one database and the script would drop another one.
     * So this checks the keys that select the database: DB_HOST, DB_PORT and
     * DB_NAME. scripts/lib/setup-preflight.sh also checks DB_USER and DB_PASS.
     *
     * @param string                $path   The env file
     * @param array<string, string> $values The values that Dotenv read from the file
     * @throws \RuntimeException When one of these lines can be read in two ways
     */
    private static function requireUnambiguousDatabaseLines(string $path, array $values): void
    {
        $content = is_file($path) ? (string) file_get_contents($path) : '';
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME'] as $key) {
            $count = preg_match_all("/^[ \t]*(?:export[ \t]+)?{$key}[ \t]*=.*$/m", $content, $lines);
            if ($count === 0) {
                continue;
            }
            if ($count !== 1 || $lines[0][0] !== $key . '=' . ($values[$key] ?? '')) {
                throw new \RuntimeException(
                    "{$path} must have one {$key}=value line, with no quotes, spaces or comment."
                );
            }
        }
    }
}
