<?php

declare(strict_types=1);

require_once __DIR__ . '/SetupDbStateTest.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * scripts/setup/activate-plugins.php installs the plugins and fills in the
 * settings that only the web installer sets (#2924).
 *
 * Each run uses --plugins-dir with a copy of tests/fixtures/setup/plugins, so
 * usersc/plugins of this checkout does not change. A new sandbox has `noowner`
 * as users.id 1, which is the state of the test database.
 */
#[Group('integration')]
final class SetupActivatePluginsTest extends TestCase
{
    use SetupHelperProcess {
        setUp as private setUpHelperProcess;
    }

    private string $plugins = '';

    public static function setUpBeforeClass(): void
    {
        (new MigrationSandbox())->sweepStale();
    }

    protected function setUp(): void
    {
        $this->setUpHelperProcess();
        $this->plugins = $this->tmp . '/plugins';
        self::copyTree(self::repo('tests/fixtures/setup/plugins'), $this->plugins);
    }

    public function testActivatePluginsFreshDatabaseInstallsPluginsAndDefaults(): void
    {
        $this->newSandbox();
        $admin = $this->helper('create-admin.php', ['--env-file', $this->envFile()]);
        self::assertSame(0, $admin['exit'], $admin['stderr']);
        self::assertNull($this->value('SELECT default_language FROM settings'));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM email'));
        $repositoryFiles = $this->repositoryPluginHashes();

        $result = $this->activate(['--site-url', 'http://localhost:8001']);

        self::assertSame([0, "activated sendinblue getsettings autoassignun\n", ''], array_values($result));
        self::assertSame(
            [['autoassignun', 'active'], ['getsettings', 'active'], ['sendinblue', 'active']],
            array_map(array_values(...), $this->rows('SELECT plugin, status FROM us_plugins ORDER BY plugin'))
        );
        self::assertSame(
            [
                ['autoassignun', 'join.php', 'bottom'],
                ['autoassignun', 'joinAttempt', 'body'],
                ['getsettings', 'login.php', 'bottom'],
            ],
            $this->pluginHooks()
        );
        // Only the sendinblue migrations make these, and they run only when the flag is set.
        self::assertSame(
            'caller',
            $this->value('SELECT tag_mode FROM plg_sendinblue')
        );
        self::assertNotSame([], $this->rows("SHOW COLUMNS FROM plg_sendinblue_messages LIKE 'tags'"));
        self::assertSame(
            [[
                'key' => 'local-test',
                'from' => 'registry@example.com',
                'reply' => 'registry@example.com',
                'from_name' => 'Elan Registry (local)',
            ]],
            $this->rows('SELECT `key`, `from`, reply, from_name FROM plg_sendinblue')
        );
        self::assertSame('en-US', $this->value('SELECT default_language FROM settings'));
        self::assertSame(
            [['id' => 1, 'verify_url' => 'http://localhost:8001/', 'email_act' => 0]],
            array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'verify_url' => $row['verify_url'],
                    'email_act' => (int) $row['email_act'],
                ],
                $this->rows('SELECT id, verify_url, email_act FROM email')
            )
        );
        self::assertSame(
            ['autoassignun' => '1', 'getsettings' => '1', 'hooker' => '1', 'sendinblue' => '1'],
            $this->flags()
        );
        self::assertStringStartsWith(';<?php die();?>', $this->ini());
        self::assertFileEquals(
            $this->plugins . '/sendinblue/override.RENAME.php',
            $this->plugins . '/sendinblue/override.php'
        );
        self::assertSame($repositoryFiles, $this->repositoryPluginHashes());
    }

    public function testActivatePluginsSecondRunAddsNoRowAndChangesNoSetting(): void
    {
        $this->newSandbox();
        $arguments = ['--site-url', 'http://localhost:8001/'];
        self::assertSame(0, $this->activate($arguments)['exit']);
        $before = $this->state();
        $linkedRoots = glob(sys_get_temp_dir() . '/elan-setup-*');

        $result = $this->activate($arguments);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame($before, $this->state());
        self::assertCount(3, $before['us_plugins']);
        self::assertSame($linkedRoots, glob(sys_get_temp_dir() . '/elan-setup-*'), 'A linked site root stayed.');
    }

    public function testActivatePluginsValuesThatAreSetAreKept(): void
    {
        $pdo = $this->newSandbox();
        $pdo->exec("UPDATE settings SET default_language = 'de-DE', cron_ip = '203.0.113.7'");
        $pdo->exec("INSERT INTO plg_sendinblue (id, `from`, reply, `key`, from_name)
                    VALUES (1, 'me@real.example', 're@real.example', 'real-key', 'Real Name')");
        $pdo->exec("ALTER TABLE plg_sendinblue ADD COLUMN tag_mode VARCHAR(10) NOT NULL DEFAULT 'off'");
        $pdo->exec("UPDATE plg_sendinblue SET tag_mode = 'fixed'");
        $this->insertEmailRow('https://real.example/');
        file_put_contents($this->plugins . '/sendinblue/override.php', "<?php\n// Edited by the developer.\n");
        file_put_contents(
            $this->plugins . '/plugins.ini.php',
            ";<?php die();?>\nhooker = 0\ndemo = 2\nsendinblue = 2\nsendinblue.mod = 2\n"
        );

        $result = $this->activate(['--site-url', 'http://localhost:8001']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('de-DE', $this->value('SELECT default_language FROM settings'));
        self::assertSame('203.0.113.7', $this->value('SELECT cron_ip FROM settings'));
        self::assertSame(
            [[
                'key' => 'real-key',
                'from' => 'me@real.example',
                'reply' => 're@real.example',
                'from_name' => 'Real Name',
                'tag_mode' => 'fixed',
            ]],
            $this->rows('SELECT `key`, `from`, reply, from_name, tag_mode FROM plg_sendinblue')
        );
        self::assertSame($this->emailRow('https://real.example/'), $this->rows('SELECT * FROM email'));
        self::assertSame(
            "<?php\n// Edited by the developer.\n",
            file_get_contents($this->plugins . '/sendinblue/override.php')
        );
        $flags = $this->flags();
        ksort($flags);
        self::assertSame(
            [
                'autoassignun' => '1',
                'demo' => '2',
                'getsettings' => '1',
                'hooker' => '1',
                'sendinblue' => '1',
                'sendinblue.mod' => '2',
            ],
            $flags
        );
    }

    /**
     * Stored verify_url, --site-url (empty: not given) and the expected value.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function verifyUrlProvider(): iterable
    {
        yield 'empty' => ['', 'http://localhost:8001', 'http://localhost:8001/'];
        yield 'stock value' => ['http://localhost/userspice', 'http://localhost:8001', 'http://localhost:8001/'];
        yield 'stock value with slash' => [
            'http://localhost/userspice/',
            'http://localhost:8001',
            'http://localhost:8001/',
        ];
        yield 'no --site-url' => ['http://localhost/userspice', '', 'http://localhost/userspice'];
    }

    #[DataProvider('verifyUrlProvider')]
    public function testActivatePluginsExistingEmailRowChangesOnlyAnUnsetVerifyUrl(
        string $stored,
        string $siteUrl,
        string $expected
    ): void {
        $this->newSandbox();
        $this->insertEmailRow($stored);

        $result = $this->activate($siteUrl === '' ? [] : ['--site-url', $siteUrl]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame($this->emailRow($expected), $this->rows('SELECT * FROM email'));
    }

    public function testActivatePluginsEmptyLanguageBecomesEnUs(): void
    {
        $pdo = $this->newSandbox();
        self::assertSame(1, $pdo->exec("UPDATE settings SET default_language = ''"));

        $result = $this->activate();

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('en-US', $this->value('SELECT default_language FROM settings'));
    }

    /** @return iterable<string, array{string}> SQL value of an empty settings.cron_ip */
    public static function emptyCronIpProvider(): iterable
    {
        yield 'NULL' => ['NULL'];
        yield 'empty string' => ["''"];
    }

    /** An empty cron_ip lets each caller run users/cron/cron.php. */
    #[DataProvider('emptyCronIpProvider')]
    public function testActivatePluginsEmptyCronIpBecomesOff(string $empty): void
    {
        $pdo = $this->newSandbox();
        $pdo->exec("UPDATE settings SET cron_ip = {$empty}");

        $result = $this->activate();

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('off', $this->value('SELECT cron_ip FROM settings'));
    }

    #[DataProvider('emptyCronIpProvider')]
    public function testCheckReportsAnEmptyCronIp(string $empty): void
    {
        $pdo = $this->newSandbox();
        self::assertSame(0, $this->helper('create-admin.php', ['--env-file', $this->envFile()])['exit']);
        self::assertSame(0, $this->activate()['exit']);
        $pdo->exec("UPDATE settings SET cron_ip = {$empty}");
        $before = $this->contentOfEachTable();

        $result = $this->check('site');

        self::assertSame(
            [0, "The cron allowlist (settings.cron_ip) is empty, so each caller can run cron.php.\n", ''],
            array_values($result)
        );
        self::assertSame($before, $this->contentOfEachTable());
    }

    /**
     * The integration tests expect a test database with none of these values.
     */
    public function testActivatePluginsForTestsInstallsPluginsAndSetsNoValue(): void
    {
        $this->newSandbox();

        $result = $this->activate(['--database', 'tests']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame([0, '', ''], array_values($this->check('tests')));
        self::assertNull($this->value('SELECT default_language FROM settings'));
        self::assertNull($this->value('SELECT cron_ip FROM settings'));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM email'));
        self::assertSame(
            0,
            (int) $this->value(
                "SELECT COUNT(*) FROM plg_sendinblue
                  WHERE COALESCE(`key`, '') <> '' OR COALESCE(`from`, '') <> '' OR COALESCE(reply, '') <> ''
                     OR COALESCE(from_name, '') <> '' OR tag_mode <> 'off'"
            )
        );
    }

    public function testActivatePluginsForTestsKeepsValuesThatAreSet(): void
    {
        $this->newSandbox();
        self::assertSame(0, $this->activate(['--site-url', 'http://localhost:8001'])['exit']);
        $before = $this->state();

        $result = $this->activate(['--database', 'tests']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame($before, $this->state());
    }

    public function testActivatePluginsUnknownDatabaseFails(): void
    {
        $this->newSandbox();

        self::assertRefused($this->activate(['--database', 'test']), "--database must be 'site' or 'tests'");
        self::assertNull($this->value('SELECT default_language FROM settings'));
    }

    public function testActivatePluginsUnparsableIniFailsAndKeepsTheFile(): void
    {
        $this->newSandbox();
        $broken = ";<?php die();?>\nhooker = (\n";
        file_put_contents($this->plugins . '/plugins.ini.php', $broken);

        self::assertRefused($this->activate(), 'Cannot parse');
        self::assertSame($broken, $this->ini());
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM us_plugins'));
    }

    /**
     * A plugin file can end the process with exit code 0, which setup.sh would
     * read as success.
     */
    public function testActivatePluginsPluginThatEndsTheProcessFails(): void
    {
        $this->newSandbox();
        file_put_contents($this->plugins . '/getsettings/install.php', "<?php die('installer stopped');\n");

        $result = $this->activate();

        self::assertRefused($result, 'The plugin setup did not finish.');
        self::assertStringContainsString('installer stopped', $result['stderr']);
    }

    public function testActivatePluginsInstallerThatRecordsNothingFails(): void
    {
        $this->newSandbox();
        file_put_contents($this->plugins . '/getsettings/install.php', "<?php\n");

        self::assertRefused($this->activate(), 'The getsettings installer did not record one active plugin');
    }

    public function testActivatePluginsNoUserWithIdOneFails(): void
    {
        $pdo = $this->newSandbox();
        $pdo->exec('DELETE FROM users');

        self::assertRefused($this->activate(), 'Run create-admin.php first');
        self::assertFileDoesNotExist($this->plugins . '/plugins.ini.php');
    }

    public function testActivatePluginsSiteUrlWithAQueryFails(): void
    {
        $this->newSandbox();

        self::assertRefused($this->activate(['--site-url', 'http://localhost:8001/?a=1']), '--site-url');
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM email'));
    }

    public function testActivatePluginsIncompletePluginDirectoryFails(): void
    {
        $this->newSandbox();
        unlink($this->plugins . '/autoassignun/activate.php');

        self::assertRefused($this->activate(), 'autoassignun/activate.php is missing');
        self::assertFileDoesNotExist($this->plugins . '/plugins.ini.php');
    }

    public function testCheckCompleteDatabasePrintsNothing(): void
    {
        $this->newSandbox();
        self::assertSame(0, $this->helper('create-admin.php', ['--env-file', $this->envFile()])['exit']);
        self::assertSame(0, $this->activate()['exit']);

        $result = $this->check('site');

        self::assertSame([0, '', ''], array_values($result));
    }

    public function testCheckDatabaseWithNoPluginsReportsEachGapAndWritesNothing(): void
    {
        $this->newSandbox();
        $before = $this->contentOfEachTable();

        $result = $this->check('site');

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        foreach (
            [
                'There is no admin account. User id 1 is noowner.',
                'The site language (settings.default_language) is not set.',
                'The email table has no settings row.',
                'The cron allowlist (settings.cron_ip) is empty, so each caller can run cron.php.',
                'The sendinblue installer did not record one active plugin. us_plugins has: no row.',
                'The getsettings installer did not register its hook for login.php.',
                'The autoassignun installer did not register its hook for joinAttempt.',
                'The sendinblue migrations did not add plg_sendinblue.tag_mode.',
            ] as $gap
        ) {
            self::assertStringContainsString($gap, $result['stdout']);
        }
        self::assertSame($before, $this->contentOfEachTable());
        self::assertFileDoesNotExist($this->plugins . '/plugins.ini.php');
    }

    /** @return iterable<string, array{string, string, string}> Mode, change to a complete database, output */
    public static function oneGapProvider(): iterable
    {
        yield 'noowner is id 1 in the test database' => ['tests', '', ''];
        yield 'noowner is id 1 in the site database' => [
            'site', '', "There is no admin account. User id 1 is noowner.\n",
        ];
        yield 'no user with id 1' => [
            'site', 'DELETE FROM users WHERE id = 1', "There is no admin account. User id 1 is missing.\n",
        ];
        yield 'plugin installed but not active' => [
            'tests',
            "UPDATE us_plugins SET status = 'installed' WHERE plugin = 'getsettings'",
            "The getsettings installer did not record one active plugin. us_plugins has: installed.\n",
        ];
        yield 'hook missing' => [
            'tests',
            "DELETE FROM us_plugin_hooks WHERE folder = 'autoassignun' AND page = 'join.php'",
            "The autoassignun installer did not register its hook for join.php.\n",
        ];
    }

    #[DataProvider('oneGapProvider')]
    public function testCheckReportsOnlyTheGap(string $mode, string $sql, string $expected): void
    {
        $pdo = $this->newSandbox();
        self::assertSame(0, $this->activate()['exit']);
        if ($sql !== '') {
            self::assertSame(1, $pdo->exec($sql));
        }

        self::assertSame([0, $expected, ''], array_values($this->check($mode)));
    }

    public function testCheckWithAnUnknownModeFails(): void
    {
        self::assertRefused($this->check('all'), "--check must be 'site' or 'tests'");
    }

    public function testActivatePluginsInstallerWithNoHookFails(): void
    {
        $this->newSandbox();
        $installer = $this->plugins . '/getsettings/install.php';
        $source = (string) file_get_contents($installer);
        file_put_contents($installer, str_replace('registerHooks($hooks, $plugin_name);', '', $source));

        self::assertRefused($this->activate(), 'The getsettings installer did not register its hook for login.php');
    }

    /** @return array{exit: int, stdout: string, stderr: string} */
    private function check(string $mode): array
    {
        return $this->helper('activate-plugins.php', ['--check', $mode, '--env-file', $this->envFile()]);
    }

    /** @return array<string, string|null> Table name => checksum of its rows */
    private function contentOfEachTable(): array
    {
        $tables = array_column(
            $this->rows(
                "SELECT TABLE_NAME AS name FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
            ),
            'name'
        );
        $checksums = $this->rows('CHECKSUM TABLE `' . implode('`, `', $tables) . '`');

        return array_column($checksums, 'Checksum', 'Table');
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function activate(array $arguments = []): array
    {
        return $this->helper(
            'activate-plugins.php',
            ['--env-file', $this->envFile(), '--plugins-dir', $this->plugins, ...$arguments]
        );
    }

    private function insertEmailRow(string $verifyUrl): void
    {
        $this->pdo()->prepare(
            "INSERT INTO email
                (id, website_name, smtp_server, smtp_port, email_login, email_pass, from_name, from_email,
                 transport, verify_url, email_act)
             VALUES (1, 'My Site', 'smtp.real.example', 587, 'me', 'secret', 'Me', 'me@real.example', 'tls', ?, 1)"
        )->execute([$verifyUrl]);
    }

    /** @return list<array<string, mixed>> The row that insertEmailRow() made, as it must stay. */
    private function emailRow(string $verifyUrl): array
    {
        $rows = $this->rows('SELECT * FROM email');
        self::assertCount(1, $rows);
        $expected = [
            'website_name' => 'My Site',
            'smtp_server' => 'smtp.real.example',
            'email_login' => 'me',
            'email_pass' => 'secret',
            'from_name' => 'Me',
            'from_email' => 'me@real.example',
            'transport' => 'tls',
            'verify_url' => $verifyUrl,
        ];

        return [array_replace($rows[0], $expected, ['smtp_port' => 587, 'email_act' => 1])];
    }

    /** @return list<array{string, string, string}> The hooks of the three plugins */
    private function pluginHooks(): array
    {
        return array_map(
            static fn (array $row): array => [$row['folder'], $row['page'], $row['position']],
            $this->rows(
                "SELECT folder, page, position FROM us_plugin_hooks
                  WHERE folder IN ('sendinblue', 'getsettings', 'autoassignun') ORDER BY folder, page"
            )
        );
    }

    /** @return array<string, list<array<string, mixed>>|string> */
    private function state(): array
    {
        return [
            'us_plugins' => $this->rows('SELECT id, plugin, status FROM us_plugins ORDER BY id'),
            'hooks' => $this->rows('SELECT * FROM us_plugin_hooks ORDER BY id'),
            'sendinblue' => $this->rows('SELECT * FROM plg_sendinblue ORDER BY id'),
            'email' => $this->rows('SELECT * FROM email ORDER BY id'),
            'settings' => $this->rows('SELECT default_language, cron_ip FROM settings'),
            'ini' => $this->ini(),
        ];
    }

    private function ini(): string
    {
        return (string) file_get_contents($this->plugins . '/plugins.ini.php');
    }

    /** @return array<string, string> */
    private function flags(): array
    {
        $flags = parse_ini_string($this->ini(), false, INI_SCANNER_RAW);
        self::assertIsArray($flags);
        ksort($flags);

        return $flags;
    }

    /** @return list<string|false> */
    private function repositoryPluginHashes(): array
    {
        return array_map(
            static fn (string $file): string|false => is_file($file) ? hash_file('sha256', $file) : false,
            [self::repo('usersc/plugins/plugins.ini.php'), self::repo('usersc/plugins/sendinblue/override.php')]
        );
    }

    private static function copyTree(string $from, string $to): void
    {
        mkdir($to, 0700);
        foreach (array_diff((array) scandir($from), ['.', '..']) as $entry) {
            if (is_dir("{$from}/{$entry}")) {
                self::copyTree("{$from}/{$entry}", "{$to}/{$entry}");
            } else {
                copy("{$from}/{$entry}", "{$to}/{$entry}");
            }
        }
    }
}
