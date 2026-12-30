<?php

declare(strict_types=1);

require_once __DIR__ . '/MigrationSandbox.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs a scripts/setup helper (#2924) as a child process against a throwaway
 * schema. SetupCreateAdminTest and SetupActivatePluginsTest use it too.
 *
 * A missing database fails these tests. They never skip.
 */
trait SetupHelperProcess
{
    private ?MigrationSandbox $sandbox = null;

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/setup-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0700);
    }

    protected function tearDown(): void
    {
        try {
            $this->sandbox?->drop();
        } finally {
            $this->sandbox = null;
            self::removeTree($this->tmp);
            parent::tearDown();
        }
    }

    private static function repo(string $path = ''): string
    {
        return dirname(__DIR__, 3) . ($path === '' ? '' : '/' . $path);
    }

    /** A new schema: the vendored structure and, by default, each migration. */
    private function newSandbox(bool $migrate = true): \PDO
    {
        $this->sandbox = (new MigrationSandbox())->create();
        if ($migrate) {
            $this->sandbox->migrateTo(null);
        }

        return $this->sandbox->pdo();
    }

    private function pdo(): \PDO
    {
        return $this->sandbox?->pdo() ?? throw new \LogicException('Call newSandbox() first.');
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $params */
    private function value(string $sql, array $params = []): mixed
    {
        $rows = $this->rows($sql, $params);
        self::assertNotSame([], $rows, "No row: {$sql}");

        return reset($rows[0]);
    }

    /** @param array<string, string> $overrides Replaces a DB_* value */
    private function envFile(array $overrides = [], string $extraLines = ''): string
    {
        $values = $overrides + [
            'DB_HOST' => MigrationSandbox::env('DB_HOST'),
            'DB_PORT' => MigrationSandbox::env('DB_PORT') ?: '3306',
            'DB_USER' => MigrationSandbox::env('DB_USER'),
            'DB_PASS' => MigrationSandbox::env('DB_PASS'),
            'DB_NAME' => $overrides['DB_NAME'] ?? $this->sandbox?->name(),
        ];
        $content = '';
        foreach ($values as $key => $value) {
            $content .= "{$key}={$value}\n";
        }
        $path = $this->tmp . '/env-' . bin2hex(random_bytes(4));
        file_put_contents($path, $content . $extraLines);

        return $path;
    }

    /**
     * The child gets only these variables, so a DB_* value of the PHPUnit
     * process cannot replace a value from --env-file.
     *
     * @param list<string>               $command
     * @param array<string, string|null> $environment Null removes a variable
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runProcess(array $command, array $environment = []): array
    {
        $environment += [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $this->tmp,
            'US_ENVIRONMENT' => 'development',
        ];
        $out = $this->tmp . '/stdout';
        $err = $this->tmp . '/stderr';
        $environment = array_filter($environment, static fn (?string $value): bool => $value !== null);
        // proc_open() drops a variable with an empty value. env(1) keeps it.
        foreach (array_keys($environment, '', true) as $name) {
            $command = ['env', "{$name}=", ...$command];
        }
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            self::repo(),
            $environment
        );
        self::assertNotFalse($process);
        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => (string) file_get_contents($out), 'stderr' => (string) file_get_contents($err)];
    }

    /**
     * @param list<string>               $arguments
     * @param array<string, string|null> $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function helper(string $script, array $arguments, array $environment = []): array
    {
        return $this->runProcess(
            [PHP_BINARY, self::repo("scripts/setup/{$script}"), ...$arguments],
            $environment
        );
    }

    /** @param array{exit: int, stdout: string, stderr: string} $result */
    private static function assertRefused(array $result, string $errorPart): void
    {
        self::assertSame(1, $result['exit'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString($errorPart, $result['stderr']);
    }

    /** Removes links, not their targets. */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::removeTree("{$path}/{$entry}");
            }
            rmdir($path);
        }
    }
}

/**
 * scripts/setup/db-state.php is the only check before setup.sh drops the
 * development database, and scripts/lib/setup-migration-state.sh decides if the
 * test database is rebuilt (#2924).
 */
#[Group('integration')]
final class SetupDbStateTest extends TestCase
{
    use SetupHelperProcess;

    public static function setUpBeforeClass(): void
    {
        (new MigrationSandbox())->sweepStale();
    }

    public function testDbStateMissingDatabasePrintsEmpty(): void
    {
        // No schema has this name. The grant covers elanregi_%, so MySQL reports "unknown database".
        $result = $this->helper('db-state.php', [
            '--env-file',
            $this->envFile(['DB_NAME' => MigrationSandbox::NAME_PREFIX . time() . '_absent']),
        ]);

        self::assertSame([0, "empty\n", ''], array_values($result));
    }

    public function testDbStateDatabaseWithNoTablesPrintsEmpty(): void
    {
        $pdo = $this->newSandbox(false);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $pdo->exec("DROP TABLE `{$table}`");
        }

        $result = $this->helper('db-state.php', ['--env-file', $this->envFile()]);

        self::assertSame([0, "empty\n", ''], array_values($result));
    }

    /** @return iterable<string, array{string, string}> */
    public static function contentProvider(): iterable
    {
        $user = static fn (string $name): string =>
            "INSERT INTO users (username, email, permissions, created, modified, join_date)
             VALUES ('{$name}', 'x@example.com', 1, NOW(), NOW(), NOW())";

        yield 'only noowner' => ['', 'empty'];
        yield 'one other user' => [$user('member'), 'has-data'];
        yield 'a name that differs from noowner only in case' => [
            "UPDATE users SET username = 'NoOwner' WHERE username = 'noowner'",
            'has-data',
        ];
        yield 'one car and no other user' => [
            "INSERT INTO cars (model, series, variant, type, chassis, user_id)
             VALUES ('S4|SE|DHC', 'S4', 'SE', '45', '7001010001', 1)",
            'has-data',
        ];
    }

    #[DataProvider('contentProvider')]
    public function testDbStateProvisionedDatabaseReportsItsContent(string $sql, string $expected): void
    {
        $pdo = $this->newSandbox();
        self::assertSame(['noowner'], $pdo->query('SELECT username FROM users')->fetchAll(\PDO::FETCH_COLUMN));
        if ($sql !== '') {
            self::assertSame(1, $pdo->exec($sql));
        }

        $result = $this->helper('db-state.php', ['--env-file', $this->envFile()]);

        self::assertSame([0, "{$expected}\n", ''], array_values($result));
    }

    public function testDbStateRowsButNoUsersTableFails(): void
    {
        $pdo = $this->newSandbox(false);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec('DROP TABLE users');
        $pdo->exec('CREATE TABLE keep_me (id INT)');
        $pdo->exec('INSERT INTO keep_me VALUES (1)');

        self::assertRefused(
            $this->helper('db-state.php', ['--env-file', $this->envFile()]),
            'but no users table'
        );
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function unreadableProvider(): iterable
    {
        yield 'wrong password' => [['DB_PASS' => 'not-the-password'], '', '[1045]'];
        yield 'schema with no grant' => [['DB_NAME' => 'setup_no_grant'], '', '[1044]'];
        yield 'DB_HOST is not db' => [['DB_HOST' => '127.0.0.1'], '', "DB_HOST is '127.0.0.1'"];
        // provision-schema.sh reads the first line and Dotenv keeps the last.
        yield 'two DB_NAME lines' => [[], "DB_NAME=setup_other\n", 'must have one DB_NAME=value line'];
        yield 'quoted DB_NAME' => [['DB_NAME' => '"quoted"'], '', 'must have one DB_NAME=value line'];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('unreadableProvider')]
    public function testDbStateTargetThatItCannotTrustFails(array $overrides, string $extra, string $error): void
    {
        $envFile = $this->envFile($overrides + ['DB_NAME' => MigrationSandbox::NAME_PREFIX . '1_absent'], $extra);

        self::assertRefused($this->helper('db-state.php', ['--env-file', $envFile]), $error);
    }

    /** @return iterable<string, array{?string, string, string}> */
    public static function environmentProvider(): iterable
    {
        yield 'production in the process' => ['production', '', "US_ENVIRONMENT is 'production'"];
        yield 'production in the env file' => [
            'development',
            "US_ENVIRONMENT=production\n",
            "US_ENVIRONMENT is 'production'",
        ];
        yield 'not set in any source' => [null, '', 'US_ENVIRONMENT is not set'];
    }

    /**
     * Runs a copy of the helper in a tree with no .env, so the developer's .env
     * cannot supply or contradict US_ENVIRONMENT.
     */
    #[DataProvider('environmentProvider')]
    public function testDbStateNotKnownToBeDevelopmentFails(?string $process, string $extra, string $error): void
    {
        mkdir($this->tmp . '/scripts/setup', 0700, true);
        foreach (['SetupEnvironment.php', 'db-state.php'] as $file) {
            copy(self::repo("scripts/setup/{$file}"), "{$this->tmp}/scripts/setup/{$file}");
        }
        symlink(self::repo('vendor'), $this->tmp . '/vendor');
        $envFile = $this->envFile(['DB_NAME' => MigrationSandbox::NAME_PREFIX . '1_absent'], $extra);

        $result = $this->runProcess(
            [PHP_BINARY, $this->tmp . '/scripts/setup/db-state.php', '--env-file', $envFile],
            ['US_ENVIRONMENT' => $process]
        );

        self::assertRefused($result, $error);
    }

    public function testMigrationStateMissingDatabasePrintsBehind(): void
    {
        $envFile = $this->envFile(['DB_NAME' => MigrationSandbox::NAME_PREFIX . time() . '_absent']);

        $result = $this->migrationState($envFile);

        self::assertSame([0, "behind\n", ''], array_values($result));
    }

    public function testMigrationStateNoPhinxlogPrintsBehindAndCreatesNoTable(): void
    {
        $pdo = $this->newSandbox(false);
        $before = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertNotContains('phinxlog', $before);

        $result = $this->migrationState($this->envFile());

        self::assertSame([0, "behind\n", ''], array_values($result));
        self::assertSame($before, $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return iterable<string, array{string, string}> */
    public static function phinxlogProvider(): iterable
    {
        yield 'each migration' => ['', 'current'];
        yield 'one migration missing' => ['DELETE FROM phinxlog ORDER BY version LIMIT 1', 'behind'];
        yield 'one migration not finished' => [
            'UPDATE phinxlog SET end_time = NULL ORDER BY version DESC LIMIT 1',
            'behind',
        ];
    }

    #[DataProvider('phinxlogProvider')]
    public function testMigrationStateProvisionedDatabaseReportsItsState(string $sql, string $expected): void
    {
        $pdo = $this->newSandbox();
        if ($sql !== '') {
            self::assertSame(1, $pdo->exec($sql));
        }

        $result = $this->migrationState($this->envFile());

        self::assertSame([0, "{$expected}\n", ''], array_values($result));
    }

    public function testMigrationStateWrongPasswordFailsAndPrintsNoState(): void
    {
        $result = $this->migrationState($this->envFile([
            'DB_PASS' => 'not-the-password',
            'DB_NAME' => MigrationSandbox::NAME_PREFIX . '1_absent',
        ]));

        self::assertNotSame(0, $result['exit']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('Access denied', $result['stderr']);
    }

    /** @return array{exit: int, stdout: string, stderr: string} */
    private function migrationState(string $envFile): array
    {
        return $this->runProcess(
            ['bash', self::repo('scripts/lib/setup-migration-state.sh'), '--env-file', $envFile]
        );
    }
}
