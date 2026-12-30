<?php

declare(strict_types=1);

require_once __DIR__ . '/SetupDbStateTest.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * scripts/setup/create-admin.php makes users.id 1 the admin and moves the
 * `noowner` system account, with its rows, to a new id (#2924).
 */
#[Group('integration')]
final class SetupCreateAdminTest extends TestCase
{
    use SetupHelperProcess;

    private const GIVEN_PASSWORD = 'Given-Pass-2924x'; // gitleaks:allow ggignore - test value

    public static function setUpBeforeClass(): void
    {
        (new MigrationSandbox())->sweepStale();
    }

    public function testCreateAdminNewPasswordPrintsAStrongPasswordAndChangesNothing(): void
    {
        $this->newSandbox();
        $users = (int) $this->value('SELECT COUNT(*) FROM users');

        $result = $this->createAdmin(['--new-password', '--username=owner.one']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertMatchesRegularExpression('/\Ausername=owner\.one\npassword=\S{24}\n\z/', $result['stdout']);
        self::assertSame($users, (int) $this->value('SELECT COUNT(*) FROM users'));
        self::assertSame('noowner', $this->value('SELECT username FROM users WHERE id = 1'));
    }

    public function testCreateAdminDefaultRunMakesAdminIdOneAndPrintsAWorkingPassword(): void
    {
        $this->newSandbox();

        $result = $this->createAdmin();

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame(1, preg_match(
            '/\Acreated\nemail=admin@example\.com\nusername=admin\npassword=(\S{12,72})\n\z/',
            $result['stdout'],
            $match
        ), $result['stdout']);

        $admin = $this->rows('SELECT * FROM users WHERE id = 1')[0];
        self::assertSame('admin', $admin['username']);
        self::assertSame('admin@example.com', $admin['email']);
        self::assertSame(1, (int) $admin['permissions']);
        self::assertSame(1, (int) $admin['active']);
        self::assertSame(1, (int) $admin['email_verified']);
        self::assertSame('en-US', $admin['language']);
        self::assertStringStartsWith('$2y$13$', (string) $admin['password']);
        self::assertTrue(password_verify($match[1], (string) $admin['password']));
        self::assertSame([1, 2], array_map(intval(...), array_column(
            $this->rows('SELECT permission_id FROM user_permission_matches WHERE user_id = 1 ORDER BY 1'),
            'permission_id'
        )));
        self::assertSame(
            'admin@example.com',
            $this->value('SELECT email_address_seen FROM profiles WHERE user_id = 1')
        );
    }

    public function testCreateAdminNoownerAtIdOneMovesItsRowsToItsNewId(): void
    {
        $pdo = $this->newSandbox();
        self::assertSame(1, (int) $this->value("SELECT id FROM users WHERE username = 'noowner'"));
        $pdo->exec("INSERT INTO cars (model, series, variant, type, chassis, user_id, mtime)
                    VALUES ('S4|SE|DHC', 'S4', 'SE', '45', '7001010001', 1, '2020-01-02 03:04:05')");
        $pdo->exec("INSERT INTO logs (user_id, logdate, logtype, lognote)
                    VALUES (1, '2020-01-02 03:04:05', 'setup-test', 'noowner row')");
        $pdo->exec("INSERT INTO audit (`user`, page, ip, viewed) VALUES (1, 'setup-test', '127.0.0.1', 0)");
        $pdo->exec('DELETE FROM user_permission_matches');
        $pdo->exec('INSERT INTO user_permission_matches (user_id, permission_id) VALUES (1, 1)');
        $history = (int) $this->value('SELECT COUNT(*) FROM cars_hist WHERE user_id = 1');
        self::assertSame(1, $history);
        $crons = (int) $this->value('SELECT COUNT(*) FROM crons WHERE createdby = 1');
        self::assertGreaterThan(0, $crons);
        $deleted = (int) $this->value('SELECT COUNT(*) FROM deleted_accounts_archive');

        $result = $this->createAdmin();

        self::assertSame(0, $result['exit'], $result['stderr']);
        $noowner = (int) $this->value("SELECT id FROM users WHERE username = 'noowner'");
        self::assertGreaterThan(1, $noowner);
        self::assertSame('admin', $this->value('SELECT username FROM users WHERE id = 1'));
        $car = $this->rows('SELECT user_id, mtime FROM cars')[0];
        self::assertSame($noowner, (int) $car['user_id']);
        self::assertSame('2020-01-02 03:04:05', $car['mtime'], 'The move is not a car change.');
        // The history row from the insert moves, and the move adds no row.
        self::assertSame(
            [$noowner],
            array_map(intval(...), array_column($this->rows('SELECT user_id FROM cars_hist'), 'user_id'))
        );
        $log = $this->rows("SELECT user_id, logdate FROM logs WHERE logtype = 'setup-test'")[0];
        self::assertSame($noowner, (int) $log['user_id']);
        self::assertSame('2020-01-02 03:04:05', $log['logdate']);
        self::assertSame($noowner, (int) $this->value("SELECT `user` FROM audit WHERE page = 'setup-test'"));
        self::assertSame(
            [[$noowner, 1], [1, 1], [1, 2]],
            $this->permissionPairs($noowner)
        );
        // crons.createdby = 1 means the master admin, not noowner.
        self::assertSame($crons, (int) $this->value('SELECT COUNT(*) FROM crons WHERE createdby = 1'));
        self::assertSame($deleted, (int) $this->value('SELECT COUNT(*) FROM deleted_accounts_archive'));
    }

    public function testCreateAdminAdminExistsChangesNothing(): void
    {
        $this->newSandbox();
        self::assertSame(0, $this->createAdmin()['exit']);
        $before = $this->accounts();

        $result = $this->createAdmin(
            ['--email', 'other@example.com', '--username', 'otheradmin'],
            ['SETUP_ADMIN_PASSWORD' => self::GIVEN_PASSWORD]
        );

        self::assertSame([0, "exists\n", ''], array_values($result));
        self::assertSame($before, $this->accounts());
    }

    /** @return iterable<string, array{string}> */
    public static function passwordSourceProvider(): iterable
    {
        yield 'environment' => ['environment'];
        yield 'file with a final newline' => ['file'];
        yield 'file, which wins over the environment' => ['both'];
    }

    #[DataProvider('passwordSourceProvider')]
    public function testCreateAdminGivenPasswordIsUsedAndNotPrinted(string $source): void
    {
        $this->newSandbox();
        $arguments = ['--email=owner@example.com', '--username', 'owner.admin'];
        $environment = [];
        if ($source !== 'environment') {
            file_put_contents($this->tmp . '/password', self::GIVEN_PASSWORD . "\n");
            array_push($arguments, '--password-file', $this->tmp . '/password');
        }
        if ($source !== 'file') {
            $environment['SETUP_ADMIN_PASSWORD'] = $source === 'both' ? 'Wrong-Pass-2924x' : self::GIVEN_PASSWORD;
        }

        $result = $this->createAdmin($arguments, $environment);

        self::assertSame(
            [0, "created\nemail=owner@example.com\nusername=owner.admin\n", ''],
            array_values($result)
        );
        $admin = $this->rows('SELECT username, email, password FROM users WHERE id = 1')[0];
        self::assertSame(['owner.admin', 'owner@example.com'], [$admin['username'], $admin['email']]);
        self::assertTrue(password_verify(self::GIVEN_PASSWORD, (string) $admin['password']));
    }

    /**
     * Arguments, SETUP_ADMIN_PASSWORD (null: not set) and the expected error.
     *
     * @return iterable<string, array{list<string>, ?string, string}>
     */
    public static function invalidAccountProvider(): iterable
    {
        yield 'email not an address' => [['--email', 'not-an-address'], null, 'admin email'];
        yield 'email over 100 characters' => [
            ['--email', str_repeat('a', 60) . '@' . str_repeat('b', 40) . '.com'],
            null,
            'admin email',
        ];
        yield 'username with a space' => [['--username', 'two words'], null, 'admin username'];
        yield 'username shorter than min_un' => [['--username', 'abcd'], null, 'admin username'];
        yield 'username in use' => [['--username', 'noowner'], null, 'already uses'];
        yield 'email in use' => [['--email', 'noowner@invalid.example'], null, 'already uses'];
        yield 'password shorter than min_pw' => [[], 'Ab1.x', 'admin password'];
        yield 'password over 72 bytes' => [[], str_repeat('Ab1.', 18) . 'x', '72 bytes'];
        yield 'empty password variable' => [[], '', 'admin password'];
        yield 'password with a control character' => [[], "Given-Pass\t2924", 'control characters'];
        yield 'missing password file' => [
            ['--password-file', '/nonexistent/password'],
            null,
            'Cannot read the password file',
        ];
        yield 'unknown option' => [['--password', 'on-the-command-line'], null, 'Unknown option'];
        yield 'option with no value' => [['--email'], null, 'needs a value'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidAccountProvider')]
    public function testCreateAdminInvalidInputFailsAndChangesNothing(
        array $arguments,
        ?string $password,
        string $error
    ): void {
        $pdo = $this->newSandbox();
        // The stored address must be valid, so that "in use" and not "not valid" refuses it.
        $pdo->exec("UPDATE users SET email = 'noowner@invalid.example' WHERE username = 'noowner'");
        $before = $this->accounts();

        $result = $this->createAdmin($arguments, ['SETUP_ADMIN_PASSWORD' => $password]);

        self::assertRefused($result, $error);
        self::assertSame($before, $this->accounts());
    }

    /**
     * @param list<string>               $arguments
     * @param array<string, string|null> $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function createAdmin(array $arguments = [], array $environment = []): array
    {
        return $this->helper('create-admin.php', ['--env-file', $this->envFile(), ...$arguments], $environment);
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>, int} */
    private function accounts(): array
    {
        return [
            $this->rows('SELECT id, username, email, password, permissions FROM users ORDER BY id'),
            $this->rows('SELECT user_id, permission_id FROM user_permission_matches ORDER BY 1, 2'),
            (int) $this->value('SELECT COUNT(*) FROM profiles'),
        ];
    }

    /**
     * Permission rows as [user_id, permission_id], noowner first.
     *
     * @return list<array{int, int}>
     */
    private function permissionPairs(int $noowner): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row['user_id'], (int) $row['permission_id']],
            $this->rows(
                'SELECT user_id, permission_id FROM user_permission_matches ORDER BY user_id <> ?, permission_id',
                [$noowner]
            )
        );
    }
}
