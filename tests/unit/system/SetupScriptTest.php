<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\SetupFixture;

/**
 * scripts/setup.sh, run in a fake clone with stubbed tools (#2924).
 *
 * Nothing here reaches a real Docker, database or network. See
 * Tests\Support\SetupFixture for the stubs and the download fixtures.
 *
 * The pre-commit hook leaves out the group `setup-script` unless setup files are
 * staged. See tests/README.md.
 */
#[Group('system')]
#[Group('setup-script')]
final class SetupScriptTest extends TestCase
{
    private const GENERATED = 'Stub-Generated-Passw0rd';

    private SetupFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new SetupFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    // ------------------------------------------------------------------
    // Order of the steps
    // ------------------------------------------------------------------

    public function testFullRunOnFreshCloneCallsStepsInOrderAndExitsZero(): void
    {
        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCallsInOrder([
            'curl -fsSL -o .*userspice\.zip',
            'docker compose up -d --build --wait',
            'docker compose exec -T -u www-data app composer install',
            'docker compose exec -T db mysqladmin ping -h 127\.0\.0\.1',
            'app php scripts/setup/db-state\.php --env-file \.env$',
            'app scripts/provision-schema\.sh --env-file \.env --full --force$',
            'app scripts/provision-schema\.sh --env-file \.env\.test\.local$',
            'app php scripts/setup/create-admin\.php --env-file \.env$',
            'activate-plugins\.php --env-file \.env --site-url http://localhost:8001/$',
            'activate-plugins\.php --env-file \.env\.test\.local --database tests$',
            'npm install',
            'npm run build',
            'curl .*-w %\{http_code\} http://localhost:8001/$',
            'app composer test:quick$',
        ]);
        self::assertSame('.githooks', $this->fixture->git(['config', 'core.hooksPath']));
        self::assertStringContainsString("The setup is complete.\nSite: http://localhost:8001/", $result['out']);
    }

    public function testHelpOptionShowsUsageAndChangesNothing(): void
    {
        $before = $this->fixture->snapshot();

        $result = $this->fixture->run(['--help']);

        self::assertSame(0, $result['status'], $result['all']);
        self::assertStringContainsString('Usage: scripts/setup.sh [options]', $result['out']);
        self::assertSame($before, $this->fixture->snapshot());
    }

    // ------------------------------------------------------------------
    // Options and other wrong input
    // ------------------------------------------------------------------

    /** @return array<string, array{list<string>, string}> */
    public static function badOptions(): array
    {
        return [
            'unknown option' => [['--verbose'], "Unknown option '--verbose'"],
            'removed basic level' => [['--basic'], "Unknown option '--basic'"],
            'value missing at end' => [['--admin-email'], 'Option --admin-email needs a value'],
            'value is another option' => [['--admin-username', '--check'], 'Option --admin-username needs a value'],
            'empty value' => [['--admin-password-file='], 'Option --admin-password-file needs a value'],
            'email with no domain dot' => [['--admin-email', 'a@b'], 'not a valid email address'],
            'email with a space' => [['--admin-email=a b@example.com'], 'not a valid email address'],
            'username too short' => [['--admin-username', 'abcd'], 'must have 5 to 30 characters'],
            'username too long' => [['--admin-username', str_repeat('a', 31)], 'must have 5 to 30 characters'],
            'username with shell text' => [['--admin-username', 'admin;id'], 'must have 5 to 30 characters'],
            'password file missing' => [['--admin-password-file', '/nonexistent/pw'], 'Cannot read the password file'],
            'password file is a directory' => [['--admin-password-file', 'scripts'], 'Cannot read the password file'],
        ];
    }

    /** @param list<string> $arguments */
    #[DataProvider('badOptions')]
    public function testBadOptionStopsBeforeAnyChange(array $arguments, string $message): void
    {
        $this->assertStopsWithoutChange($arguments, [], $message);
        self::assertSame([], $this->fixture->calls());
    }

    public function testEmptyPasswordFileStopsBeforeAnyChange(): void
    {
        $this->fixture->write('pw', "\n");

        $this->assertStopsWithoutChange(['--admin-password-file', 'pw'], [], 'is empty');
    }

    /** @return array<string, array{string, string|null, string}> */
    public static function badPins(): array
    {
        return [
            'no URL' => ['USERSPICE_URL', null, 'USERSPICE_URL is not set'],
            'short SHA-256' => ['USERSPICE_SHA256', 'abc123', 'USERSPICE_SHA256 in'],
            'upper case SHA-256' => ['SENDINBLUE_SHA256', str_repeat('A', 64), 'SENDINBLUE_SHA256 in'],
            'branch for commit' => ['AUTOASSIGNUN_COMMIT', 'main', 'must be a full commit ID'],
        ];
    }

    #[DataProvider('badPins')]
    public function testBadPinsFileStopsBeforeAnyChange(string $name, ?string $value, string $message): void
    {
        if ($value === null) {
            unset($this->fixture->pins[$name]);
        } else {
            $this->fixture->pins[$name] = $value;
        }
        $this->fixture->writePins();

        $this->assertStopsWithoutChange([], [], $message);
    }

    public function testMissingPinsFileStopsBeforeAnyChange(): void
    {
        $this->assertStopsWithoutChange([], ['SETUP_PINS_FILE' => '/nonexistent/pins'], 'Cannot read the pins file');
    }

    // ------------------------------------------------------------------
    // Preflight: tools
    // ------------------------------------------------------------------

    /** @return array<string, array{list<string>, string}> */
    public static function missingTools(): array
    {
        return [
            'git' => [['git'], '  - git. Get it:'],
            'curl' => [['curl'], '  - curl. Get it:'],
            'unzip' => [['unzip'], '  - unzip. Get it:'],
            'checksum tools' => [['sha256sum', 'shasum'], '  - sha256sum or shasum. Get it:'],
            'docker' => [['docker'], '  - docker. Get it:'],
            'node' => [['node'], '  - node 20 or later. Get it:'],
            'npm' => [['npm'], '  - npm. It comes with Node.js.'],
        ];
    }

    /** @param list<string> $tools */
    #[DataProvider('missingTools')]
    public function testMissingToolIsNamedAndNothingChanges(array $tools, string $message): void
    {
        $this->fixture->removeTool(...$tools);

        $this->assertStopsWithoutChange([], [], $message);
    }

    /** @return array<string, array{string, string, string}> */
    public static function unusableTools(): array
    {
        return [
            'old node' => ['node_version', 'v18.19.0', "node 20 or later (found 'v18.19.0')"],
            'Compose 1' => ['compose_version', '1.29.2', 'Docker Compose 2 or later'],
            'daemon down' => ['fail_info', '', 'A Docker daemon that runs'],
        ];
    }

    #[DataProvider('unusableTools')]
    public function testUnusableToolIsNamedAndNothingChanges(string $state, string $value, string $message): void
    {
        $this->fixture->set($state, $value);

        $this->assertStopsWithoutChange([], [], $message);
    }

    public function testTwoMissingToolsAreBothNamedInOneRun(): void
    {
        $this->fixture->removeTool('unzip', 'npm');

        $result = $this->assertStopsWithoutChange([], [], '  - unzip.');

        self::assertStringContainsString('  - npm.', $result['err']);
    }

    public function testEitherChecksumToolIsEnough(): void
    {
        $this->fixture->removeTool('sha256sum');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
    }

    // ------------------------------------------------------------------
    // Guards: local development only
    // ------------------------------------------------------------------

    private const ENV = "US_ENVIRONMENT=development\nDB_HOST=db\nDB_PORT=3306\n"
        . "DB_USER=elanregi_spice\nDB_PASS=secret\nDB_NAME=elanregi_spice\n";

    private const TEST_ENV = "DB_HOST=db\nDB_PORT=3306\nDB_USER=elanregi_spice\nDB_PASS=secret\n"
        . "DB_NAME=elanregi_spice_test\n";

    /** @return array<string, array{string, string, string, string}> */
    public static function badEnvFiles(): array
    {
        return [
            'remote host' => ['.env', 'DB_HOST=db', 'DB_HOST=db.example.com', "DB_HOST in .env is 'db.example.com'"],
            'remote test host' => ['.env.test.local', 'DB_HOST=db', 'DB_HOST=10.0.0.5', "DB_HOST in .env.test.local is '10.0.0.5'"],
            'quoted host' => ['.env', 'DB_HOST=db', 'DB_HOST="db"', '.env must have one DB_HOST=value line'],
            'duplicate host' => ['.env', 'DB_HOST=db', "DB_HOST=db\nDB_HOST=db", '.env must have one DB_HOST=value line'],
            'exported second host' => ['.env', 'DB_HOST=db', "DB_HOST=db\nexport DB_HOST=prod", '.env must have one DB_HOST=value line'],
            'CRLF database name' => ['.env', "DB_NAME=elanregi_spice\n", "DB_NAME=elanregi_spice\r\n", '.env must have one DB_NAME=value line'],
            'no test database name' => ['.env.test.local', "DB_NAME=elanregi_spice_test\n", '', '.env.test.local has no DB_NAME'],
            'quoted password' => ['.env', 'DB_PASS=secret', 'DB_PASS="secret"', '.env must have one DB_PASS=value line'],
            'password with a comment' => [
                '.env.test.local', 'DB_PASS=secret', 'DB_PASS=secret # local', '.env.test.local must have one DB_PASS=value line', // gitleaks:allow ggignore - test value
            ],
            'password with a variable' => ['.env', 'DB_PASS=secret', 'DB_PASS=a$USER', '.env must have one DB_PASS=value line'],
            'duplicate user' => [
                '.env', 'DB_USER=elanregi_spice', "DB_USER=elanregi_spice\nDB_USER=other", '.env must have one DB_USER=value line',
            ],
            'space before the user' => ['.env', 'DB_USER=', ' DB_USER=', '.env must have one DB_USER=value line'],
            'example user' => ['.env', 'DB_USER=elanregi_spice', 'DB_USER=database_user', "'database_user', the example value"],
            'no password' => ['.env', 'DB_PASS=secret', 'DB_PASS=', '.env has no value for DB_PASS'],
            'production' => ['.env', '=development', '=production', "US_ENVIRONMENT in .env is 'production'"],
            'second US_ENVIRONMENT is production' => [
                '.env', '=development', "=development\nUS_ENVIRONMENT=production", "US_ENVIRONMENT in .env is 'production'",
            ],
            'no US_ENVIRONMENT' => ['.env', "US_ENVIRONMENT=development\n", '', '.env has no US_ENVIRONMENT'],
            'production test file' => [
                '.env.test.local', 'DB_HOST=db', "US_ENVIRONMENT=production\nDB_HOST=db",
                "US_ENVIRONMENT in .env.test.local is 'production'",
            ],
            'test name without test' => [
                '.env.test.local', '=elanregi_spice_test', '=elanregi_other', "must contain 'test'",
            ],
            'test name equal to app name' => [
                '.env', 'DB_NAME=elanregi_spice', 'DB_NAME=ELANREGI_spice_test', 'use the same database',
            ],
            'bad port' => ['.env', 'DB_HOST=db', "DB_HOST=db\nAPP_HOST_PORT=80/x", 'It must be a port number'],
        ];
    }

    #[DataProvider('badEnvFiles')]
    public function testEnvFileThatIsNotLocalStopsBeforeAnyChange(
        string $file,
        string $search,
        string $replace,
        string $message
    ): void {
        $this->writeEnvFiles();
        $this->fixture->write($file, str_replace($search, $replace, $this->fixture->read($file)));

        $this->assertStopsWithoutChange([], [], $message);
    }

    public function testAppThatUsesTheTestDatabaseNameWithNoTestFileStopsBeforeAnyChange(): void
    {
        $this->fixture->write('.env', str_replace('=elanregi_spice' . "\n", "=elanregi_spice_test\n", self::ENV));

        $this->assertStopsWithoutChange([], [], 'use the same database');
    }

    /** @return array<string, array{string}> */
    public static function acceptedEnvironmentLines(): array
    {
        return [
            'plain' => ["US_ENVIRONMENT=development\n"],
            'quoted with a comment' => ["US_ENVIRONMENT=\"development\" # local\n"],
            'CRLF' => ["US_ENVIRONMENT=development\r\n"],
        ];
    }

    /** The control for the refusals above: these env files are accepted. */
    #[DataProvider('acceptedEnvironmentLines')]
    public function testLocalEnvFilesRunAndStayByteIdentical(string $line): void
    {
        $this->writeEnvFiles();
        $this->fixture->write('.env', str_replace("US_ENVIRONMENT=development\n", $line, self::ENV));
        $env = $this->fixture->read('.env');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame($env, $this->fixture->read('.env'));
        self::assertSame(self::TEST_ENV, $this->fixture->read('.env.test.local'));
    }

    /** @return array<string, array{array<string, string>, string, string, string}> */
    public static function unsafeMachines(): array
    {
        return [
            'tcp DOCKER_HOST' => [['DOCKER_HOST' => 'tcp://10.0.0.2:2375'], '', '', "DOCKER_HOST is 'tcp://10.0.0.2:2375'"],
            'ssh Docker context' => [[], 'endpoint', 'ssh://deploy@example.com', "The Docker context uses 'ssh://deploy@example.com'"],
            'root' => [['SETUP_EUID' => '0'], '', '', 'You are root'],
            'in a container' => [['SETUP_DOCKERENV_PATH' => '/'], '', '', 'This is a container'],
            'other system' => [[], 'uname', 'FreeBSD', "This system is 'FreeBSD'"],
        ];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('unsafeMachines')]
    public function testUnsafeMachineStopsBeforeAnyChange(
        array $environment,
        string $state,
        string $value,
        string $message
    ): void {
        if ($state !== '') {
            $this->fixture->set($state, $value);
        }

        $this->assertStopsWithoutChange([], $environment, $message);
    }

    public function testFolderThatIsNotAGitCloneStopsBeforeAnyChange(): void
    {
        rename($this->fixture->repo . '/.git', $this->fixture->root . '/git-moved');

        $this->assertStopsWithoutChange([], [], 'is not a git clone');
    }

    public function testUnixDockerHostIsAccepted(): void
    {
        $result = $this->fixture->run([], ['DOCKER_HOST' => 'unix:///run/user/1000/docker.sock']);

        self::assertSame(0, $result['status'], $result['all']);
    }

    public function testDatabaseVariablesOfTheShellDoNotReachDocker(): void
    {
        $result = $this->fixture->run([], ['DB_HOST' => 'prod.example.com', 'DB_NAME' => 'live', 'APP_UID' => '0']);

        self::assertSame(0, $result['status'], $result['all']);
        self::assertNull($this->fixture->stateContent('leaked_env'));
    }

    public function testExportedPasswordNamesOfTheShellDoNotReachDocker(): void
    {
        $result = $this->fixture->run([], [
            'ADMIN_PASSWORD' => 'old',
            'GENERATED_PASSWORD' => 'old',
            'password' => 'old',
            'prepared' => 'old',
        ]);

        self::assertSame(0, $result['status'], $result['all']);
        self::assertNull($this->fixture->stateContent('leaked_env'));
    }

    // ------------------------------------------------------------------
    // Compose project
    // ------------------------------------------------------------------

    /** The fake clone is in the folder `repo`, so that is its project name. */
    public function testContainersOfAnotherFolderStopTheRunAndTheCheck(): void
    {
        $this->fixture->set('containers', "{$this->fixture->repo}\n/home/me/work/registry\n");
        $this->writeEnvFiles();

        $result = $this->assertStopsWithoutChange([], [], "the Compose project 'repo' belong to the folder /home/me/work/registry");
        self::assertStringContainsString('Rename this folder, or set COMPOSE_PROJECT_NAME in .env', $result['err']);

        $check = $this->fixture->run(['--check']);
        self::assertSame(1, $check['status'], $check['all']);
        self::assertStringContainsString('belong to the folder /home/me/work/registry', $check['out']);
        $this->assertNotCalled('compose (ps|exec|up)');
    }

    public function testVolumeWithNoEnvFileStopsBeforeAnyChange(): void
    {
        $this->fixture->set('volumes', 'repo_db_data');

        $this->assertStopsWithoutChange([], [], "already has the database volume 'repo_db_data'");
        $this->assertCalled('volume ls .*project=repo .*volume=db_data$');
        self::assertStringContainsString(
            'DB_NAME=x DB_USER=x DB_PASS=x docker compose -p repo down -v',
            $this->fixture->run()['err']
        );
        $this->assertNotCalled('down -v');
    }

    /** @return array<string, array{string}> */
    public static function dockerQuestions(): array
    {
        return ['containers' => ['fail_ps'], 'volumes' => ['fail_volumes']];
    }

    #[DataProvider('dockerQuestions')]
    public function testProjectThatDockerCannotListStopsBeforeAnyChange(string $failure): void
    {
        $this->fixture->set($failure);

        $this->assertStopsWithoutChange([], [], 'Docker does not list the containers and volumes');
    }

    public function testContainersOfThisFolderThroughASymbolicLinkAreAccepted(): void
    {
        $link = $this->fixture->root . '/link';
        symlink($this->fixture->repo, $link);
        $this->fixture->set('containers', $link);

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
    }

    public function testProjectNameOfTheEnvFileReplacesTheFolderName(): void
    {
        $this->writeEnvFiles();
        $this->fixture->write('.env', self::ENV . "COMPOSE_PROJECT_NAME=second\n");

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('^docker ps -a .*project=second ');
        $this->assertNotCalled('project=repo');
    }

    /** Docker Compose makes this change to a folder name: lower case, no dot, no leading `_`. */
    public function testProjectNameFromTheFolderNameIsTheNameThatComposeUses(): void
    {
        $this->fixture->remove();
        $this->fixture = new SetupFixture('_My.Registry');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('^docker ps -a .*project=myregistry ');
    }

    /** Without the line in .env, a later `docker compose up` uses the other project. */
    public function testProjectNameOfTheShellIsWrittenToTheNewEnvFile(): void
    {
        $result = $this->fixture->run([], ['COMPOSE_PROJECT_NAME' => 'second']);

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('^docker ps -a .*project=second ');
        self::assertStringContainsString("\nCOMPOSE_PROJECT_NAME=second\n", $this->fixture->read('.env'));
    }

    public function testProjectNameThatComposeRefusesStopsBeforeAnyChange(): void
    {
        $this->assertStopsWithoutChange([], ['COMPOSE_PROJECT_NAME' => "a\nDB_HOST=x"], 'cannot use the project name');
    }

    /** @return array<string, array{string, string, string}> */
    public static function installedFilesThatBlock(): array
    {
        return [
            'other UserSpice version' => [
                'users/includes/user_spice_ver.php', "<?php\n\$user_spice_ver = '6.1.7';\n",
                "users/ holds UserSpice '6.1.7'",
            ],
            'partial plugin' => [
                'usersc/plugins/getsettings/install.php', "partial\n", 'usersc/plugins/getsettings is not complete',
            ],
        ];
    }

    #[DataProvider('installedFilesThatBlock')]
    public function testInstalledFilesThatDoNotMatchStopBeforeAnyChange(
        string $path,
        string $content,
        string $message
    ): void {
        $this->fixture->write($path, $content);

        $this->assertStopsWithoutChange([], [], $message);
    }

    // ------------------------------------------------------------------
    // Env files
    // ------------------------------------------------------------------

    public function testNewEnvFilesAreLocalOnlyWithMode600AndATestDatabaseName(): void
    {
        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $env = $this->fixture->read('.env');
        $test = $this->fixture->read('.env.test.local');
        foreach (['US_ENVIRONMENT=development', 'DB_HOST=db', 'DB_NAME=elanregi_spice', 'DB_USER=elanregi_spice'] as $line) {
            self::assertStringContainsString("\n{$line}\n", $env);
        }
        self::assertStringContainsString("\nBREVO_API_HOST=http://mock-brevo:8080/v3\n", $env);
        self::assertMatchesRegularExpression('/^DB_PASS=[0-9a-f]{48}$/m', $env);
        self::assertMatchesRegularExpression('/^BREVO_WEBHOOK_TOKEN=[0-9a-f]{64}$/m', $env);
        self::assertStringContainsString('DB_NAME=elanregi_spice_test', $test);
        preg_match('/^DB_PASS=.*$/m', $env, $password);
        self::assertStringContainsString("\n{$password[0]}\n", $test);
        foreach (['.env', '.env.test.local'] as $file) {
            self::assertSame(0600, fileperms($this->fixture->repo . '/' . $file) & 0777, $file);
        }
        self::assertStringNotContainsString('APP_UID', $env, '501:20 is the default of the Compose file');
        self::assertFalse($this->fixture->exists('users/.setup-work'), 'the work folder is removed');
    }

    public function testOtherUserIdIsWrittenAsAppUidAndAppGid(): void
    {
        $this->fixture->set('uid', '1000');
        $this->fixture->set('gid', '1001');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertStringContainsString("\nAPP_UID=1000\nAPP_GID=1001\n", $this->fixture->read('.env'));
    }

    public function testNewEnvFileUsesTheAccountOfAnExistingTestEnvFile(): void
    {
        $this->fixture->write('.env.test.local', self::TEST_ENV);

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertStringContainsString("\nDB_USER=elanregi_spice\nDB_PASS=secret\n", $this->fixture->read('.env'));
        self::assertSame(self::TEST_ENV, $this->fixture->read('.env.test.local'));
    }

    public function testNewTestEnvFileUsesTheAccountOfAnExistingEnvFile(): void
    {
        $env = str_replace('DB_PASS=secret', 'DB_PASS=other-secret', self::ENV); // gitleaks:allow ggignore - test value
        $this->fixture->write('.env', $env);

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame($env, $this->fixture->read('.env'));
        self::assertStringEndsWith(
            "DB_USER=elanregi_spice\nDB_PASS=other-secret\nDB_NAME=elanregi_spice_test\n",
            $this->fixture->read('.env.test.local')
        );
    }

    /** @return array<string, array{string, string, string}> */
    public static function envAdvice(): array
    {
        return [
            'no mail host' => ['', '', '.env does not send mail to the local mock'],
            'other user' => ['DB_USER=elanregi_spice', 'DB_USER=me', 'DB_USER in .env is not elanregi_spice'],
            'other user ID' => ['DB_HOST=db', "DB_HOST=db\nAPP_UID=1000", 'writes files as 1000:20, and you are 501:20'],
        ];
    }

    #[DataProvider('envAdvice')]
    public function testEnvFileThatCanBeWrongGivesAWarningAndRuns(string $search, string $replace, string $message): void
    {
        $this->writeEnvFiles();
        $this->fixture->write('.env', str_replace($search, $replace, self::ENV));

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertMatchesRegularExpression('/^WARNING: .*' . preg_quote($message, '/') . '/m', $result['err']);
    }

    // ------------------------------------------------------------------
    // Downloads
    // ------------------------------------------------------------------

    public function testGoodDownloadsAddOnlyIgnoredFilesThatAreNotThere(): void
    {
        $this->fixture->write('users/login.php', "my change\n");

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame("stock language\n", $this->fixture->read('users/lang/en-US.php'));
        self::assertSame("my change\n", $this->fixture->read('users/login.php'), 'an existing file is kept');
        self::assertSame("project init\n", $this->fixture->read('users/init.php'), 'a tracked file is kept');
        self::assertSame("project root\n", $this->fixture->read('z_us_root.php'), 'a tracked file is kept');
        foreach (['instructions.txt', 'SECURITY.md', 'usersc/includes/user_agreement.php'] as $unignored) {
            self::assertFalse($this->fixture->exists($unignored), "{$unignored} is not ignored by git");
        }
        self::assertFalse($this->fixture->exists('users/cron/stock_job.php'), 'users/cron/ is project code');
        self::assertFalse($this->fixture->exists('install'), 'the web installer is never extracted');
        foreach (['sendinblue', 'getsettings', 'autoassignun'] as $plugin) {
            self::assertTrue($this->fixture->exists("usersc/plugins/{$plugin}/install.php"), $plugin);
        }
        self::assertFalse($this->fixture->exists('usersc/plugins/autoassignun/.git'));
        self::assertSame(
            '',
            $this->fixture->git(['status', '--porcelain', '--untracked-files=all', '--', 'users', 'usersc', 'SECURITY.md'])
        );
    }

    /** @return array<string, array{string, string}> */
    public static function damagedDownloads(): array
    {
        return [
            'other content' => ["another file\n", 'is not the pinned file'],
            'truncated zip' => ['truncate', 'is not the pinned file'],
            'HTML page' => ["<!DOCTYPE html><title>Not found</title>\n", 'is not the pinned file'],
        ];
    }

    #[DataProvider('damagedDownloads')]
    public function testDownloadWithTheWrongSha256IsNotExtracted(string $content, string $message): void
    {
        $zip = $this->fixture->downloads . '/userspice.zip';
        if ($content === 'truncate') {
            $content = substr((string) file_get_contents($zip), 0, 100);
        }
        file_put_contents($zip, $content);

        $this->assertDownloadRefused($message);
        self::assertStringNotContainsString('unzip ', implode("\n", $this->fixture->calls()));
    }

    public function testDownloadThatIsNotAZipStopsAlsoWithAMatchingSha256(): void
    {
        $zip = $this->fixture->downloads . '/userspice.zip';
        file_put_contents($zip, "<!DOCTYPE html>\n");
        $this->fixture->pins['USERSPICE_SHA256'] = (string) hash_file('sha256', $zip);
        $this->fixture->writePins();

        $this->assertDownloadRefused('is not a zip file that unzip can read');
    }

    /** @return array<string, array{array<string, string>, array<string, string>, string}> */
    public static function unsafeZips(): array
    {
        return [
            'parent path' => [['users/../../escape.php' => 'x'], [], 'has a path outside its own folder'],
            'leading parent path' => [['../escape.php' => 'x'], [], 'has a path outside its own folder'],
            'absolute path' => [['/tmp/escape.php' => 'x'], [], 'has a path outside its own folder'],
            'backslash path' => [['users\\..\\escape.php' => 'x'], [], 'has a path outside its own folder'],
            'symbolic link' => [[], ['users/link.php' => '/etc/passwd'], 'has a symbolic link'],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $symlinks
     */
    #[DataProvider('unsafeZips')]
    public function testZipWithAnUnsafeEntryIsNotInstalled(array $files, array $symlinks, string $message): void
    {
        $this->fixture->pins['USERSPICE_SHA256'] = $this->fixture->makeZip(
            'userspice.zip',
            SetupFixture::userSpiceFiles() + $files,
            $symlinks
        );
        $this->fixture->writePins();

        $this->assertDownloadRefused($message);
    }

    public function testFailedSearchForSymbolicLinksDoesNotInstallTheZip(): void
    {
        $this->fixture->installExecutable('find', "#!/bin/sh\nexit 1\n");

        $this->assertDownloadRefused('Cannot look for symbolic links');
    }

    public function testZipOfAnotherUserSpiceVersionIsNotInstalled(): void
    {
        $this->fixture->pins['USERSPICE_SHA256'] = $this->fixture->makeZip(
            'userspice.zip',
            SetupFixture::userSpiceFiles('6.3.0')
        );
        $this->fixture->writePins();

        $this->assertDownloadRefused('The zip does not hold UserSpice 6.2.1');
    }

    public function testAutoassignCommitThatIsNotThereStopsWithoutThePlugin(): void
    {
        $this->fixture->pins['AUTOASSIGNUN_COMMIT'] = str_repeat('0', 40);
        $this->fixture->writePins();

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('does not have the pinned commit', $result['err']);
        self::assertFalse($this->fixture->exists('usersc/plugins/autoassignun'));
    }

    public function testInterruptedUserSpiceCopyIsCompletedOnTheNextRun(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        unlink($this->fixture->repo . '/users/.setup-userspice');
        unlink($this->fixture->repo . '/users/lang/en-US.php');
        $this->fixture->write('users/login.php', "my change\n");

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame("stock language\n", $this->fixture->read('users/lang/en-US.php'));
        self::assertSame("my change\n", $this->fixture->read('users/login.php'));
    }

    // ------------------------------------------------------------------
    // Databases
    // ------------------------------------------------------------------

    public function testDevelopmentDatabaseWithDataIsOnlyMigrated(): void
    {
        $this->fixture->set('dbstate_dev', 'has-data');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('app composer migrate$');
        $this->assertNotCalled('provision-schema\.sh --env-file \.env --');
    }

    public function testEmptyDevelopmentDatabaseIsProvisionedAndNotMigrated(): void
    {
        $this->fixture->set('dbstate_dev', 'empty');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('provision-schema\.sh --env-file \.env --full --force$');
        $this->assertNotCalled('composer migrate');
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function rebuildCases(): array
    {
        return [
            'behind' => ['behind', 'has-data', '', true],
            'current' => ['current', 'has-data', '', false],
            'current and empty' => ['current', 'empty', '', false],
            'current after an interrupted rebuild' => ['current', 'empty', 'marker', true],
        ];
    }

    #[DataProvider('rebuildCases')]
    public function testTestDatabaseIsRebuiltOnlyWhenBehindOrInterrupted(
        string $migration,
        string $state,
        string $marker,
        bool $rebuilt
    ): void {
        $this->fixture->set('migration_test', $migration);
        $this->fixture->set('dbstate_test', $state);
        if ($marker !== '') {
            $this->fixture->write('users/.setup-test-database', '');
        }

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $calls = preg_grep('#provision-schema\.sh --env-file \.env\.test\.local$#', $this->fixture->calls());
        self::assertCount($rebuilt ? 1 : 0, (array) $calls);
        self::assertFalse($this->fixture->exists('users/.setup-test-database'));
    }

    public function testFailedTestDatabaseRebuildKeepsTheMarkerForTheNextRun(): void
    {
        $this->fixture->set('fail_provision_test');

        $failed = $this->fixture->run();

        self::assertSame(1, $failed['status'], $failed['all']);
        self::assertStringContainsString('Cannot build the test database', $failed['err']);
        self::assertNotNull($this->fixture->stateContent('marker_seen_test'), 'the marker is set before the rebuild');
        self::assertTrue($this->fixture->exists('users/.setup-test-database'));

        // The migrations can have finished before the failure, so the database looks current.
        $this->fixture->unset('fail_provision_test');
        $this->fixture->set('migration_test', 'current');
        $this->fixture->clearCalls();
        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('provision-schema\.sh --env-file \.env\.test\.local$');
        self::assertFalse($this->fixture->exists('users/.setup-test-database'));
    }

    /** @return array<string, array{string, string, string}> */
    public static function helperFailures(): array
    {
        return [
            'db-state fails' => ['fail_dbstate_dev', 'boom', 'Cannot read the state of the database in .env'],
            'db-state answers something else' => ['dbstate_dev', 'maybe', 'unknown answer for .env'],
            'db-state answers nothing' => ['dbstate_dev', '', 'unknown answer for .env'],
            'migration state fails' => ['fail_migration_test', 'boom', 'Cannot read the migrations'],
            'migration state answers something else' => ['migration_test', 'unknown', 'unknown answer for .env.test.local'],
            'database never answers' => ['fail_ping', '', 'does not accept connections'],
        ];
    }

    #[DataProvider('helperFailures')]
    public function testDatabaseHelperErrorStopsTheRun(string $state, string $value, string $message): void
    {
        $this->fixture->set($state, $value);

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString($message, $result['err']);
        $this->assertNotCalled('provision-schema\.sh --env-file \.env\.test\.local');
        $this->assertNotCalled('create-admin');
        if (str_contains($state, '_dev')) {
            $this->assertNotCalled('provision-schema');
        }
    }

    public function testRefusedDatabasePasswordExplainsTheStaleVolume(): void
    {
        $this->fixture->set('fail_dbstate_dev', 'SQLSTATE[HY000] [1045] Access denied');

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString("repo_db_data, of the Compose project 'repo'", $result['err']);
        self::assertStringContainsString('docker compose down -v', $result['err']);
        $this->assertNotCalled('down -v');
    }

    public function testStackThatDoesNotStartNamesTheDatabaseLog(): void
    {
        $this->fixture->set('fail_up');

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('docker compose logs db', $result['err']);
    }

    /** With an EXIT trap, `set -u` ends bash 3.2 with exit code 0. A run on macOS shows this. */
    public function testScriptThatStopsAtAnUnsetVariableGivesANonZeroExit(): void
    {
        $script = $this->fixture->read('scripts/setup.sh');
        $changed = str_replace("\n    fetch_plugins\n", "\n    : \"\${SETUP_NOT_SET}\"\n", $script);
        self::assertNotSame($script, $changed);
        $this->fixture->write('scripts/setup.sh', $changed);

        $result = $this->fixture->run();

        self::assertStringContainsString('SETUP_NOT_SET: unbound variable', $result['err']);
        self::assertNotSame(0, $result['status'], $result['all']);
        self::assertFalse($this->fixture->exists('users/.setup-work'));
    }

    // ------------------------------------------------------------------
    // Guard of the PHP helpers, before any connection
    // ------------------------------------------------------------------

    /** @return array<string, array{string, string, array<string, string>, string}> */
    public static function helperTargets(): array
    {
        $local = 'US_ENVIRONMENT=development';

        return [
            'remote host' => ['DB_HOST=db', 'DB_HOST=db.example.com', [], "DB_HOST is 'db.example.com'"],
            'production in .env' => [$local, 'US_ENVIRONMENT=production', [], "US_ENVIRONMENT is 'production'"],
            'production in the process' => [
                $local, $local, ['US_ENVIRONMENT' => 'production'], "US_ENVIRONMENT is 'production' in the process",
            ],
            'no US_ENVIRONMENT' => ["{$local}\n", '', [], 'US_ENVIRONMENT is not set'],
            // provision-schema.sh would drop the database that the file names.
            'other database in the process' => [$local, $local, ['DB_NAME' => 'other'], 'has a DB_NAME that differs'],
        ];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('helperTargets')]
    public function testPhpHelperRefusesATargetThatIsNotLocal(
        string $search,
        string $replace,
        array $environment,
        string $message
    ): void {
        $this->fixture->write('.env', str_replace($search, $replace, self::ENV));

        $result = $this->fixture->runHelper('db-state.php', ['--env-file', $this->fixture->repo . '/.env'], $environment);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertSame('', $result['out']);
        self::assertStringContainsString($message, $result['err']);
    }

    // ------------------------------------------------------------------
    // Admin password
    // ------------------------------------------------------------------

    public function testGeneratedPasswordIsShownOnceAndNotOnTheNextRun(): void
    {
        $first = $this->fixture->run();
        $second = $this->fixture->run();

        self::assertSame(0, $first['status'], $first['all']);
        self::assertSame(1, substr_count($first['all'], self::GENERATED));
        self::assertStringContainsString('Admin login: admin', $first['out']);
        self::assertStringNotContainsString('could not confirm', $first['out']);
        self::assertSame(0, $second['status'], $second['all']);
        self::assertStringNotContainsString(self::GENERATED, $second['all']);
        self::assertStringContainsString('An admin account exists', $second['out']);
    }

    public function testGeneratedPasswordIsShownWhenTheAdminStepIsInterrupted(): void
    {
        $this->fixture->set('interrupt_create_admin');

        $result = $this->fixture->run();

        self::assertNotSame(0, $result['status'], $result['all']);
        self::assertSame(self::GENERATED, $this->fixture->stateContent('admin_password_received'));
        self::assertSame(1, substr_count($result['out'], 'Admin password: ' . self::GENERATED), $result['all']);
        self::assertStringContainsString('could not confirm', $result['out']);
    }

    public function testGeneratedPasswordIsKeptWhenTheHelperAnswerIsNotKnown(): void
    {
        $this->fixture->set('noisy_create_admin');

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('unknown answer', $result['err']);
        self::assertSame(1, substr_count($result['out'], 'Admin password: ' . self::GENERATED), $result['all']);
        self::assertStringNotContainsString('Save the password now', $result['out']);
        self::assertStringContainsString('Admin login: admin', $result['out']);
    }

    /** @return array<string, array{string}> */
    public static function stepsAfterTheAdmin(): array
    {
        return [
            'create-admin itself fails after its output' => ['fail_create_admin'],
            'plugin activation' => ['fail_activate_dev'],
            'npm build' => ['fail_npm_build'],
            'final check' => ['fail_site'],
            'unit tests' => ['fail_unit_tests'],
        ];
    }

    #[DataProvider('stepsAfterTheAdmin')]
    public function testGeneratedPasswordIsShownAlsoWhenALaterStepFails(string $failure): void
    {
        $this->fixture->set($failure);

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertSame(1, substr_count($result['out'], 'Admin password: ' . self::GENERATED), $result['all']);
    }

    /** @return array<string, array{string, string}> */
    public static function passwordFiles(): array
    {
        return [
            'no line ending' => ['File-Passw0rd x', 'File-Passw0rd x'],
            'one newline' => ["File-Passw0rd\n", 'File-Passw0rd'],
            'CRLF' => ["File-Passw0rd\r\n", 'File-Passw0rd'],
            'only one of two newlines is removed' => ["File-Passw0rd\n\n", "File-Passw0rd\n"],
        ];
    }

    #[DataProvider('passwordFiles')]
    public function testPasswordFileReachesTheHelperWithoutArguments(string $content, string $expected): void
    {
        $this->fixture->write('pw', $content);

        $result = $this->fixture->run(['--admin-password-file', 'pw']);

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame($expected, $this->fixture->stateContent('admin_password_received'));
        $this->assertPasswordStayedPrivate('File-Passw0rd', $result['all']);
    }

    public function testPasswordVariableReachesOnlyTheHelper(): void
    {
        $result = $this->fixture->run([], ['SETUP_ADMIN_PASSWORD' => 'Env-Passw0rd-123']); // gitleaks:allow ggignore - test value

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame('Env-Passw0rd-123', $this->fixture->stateContent('admin_password_received'));
        $this->assertPasswordStayedPrivate('Env-Passw0rd-123', $result['all']);
    }

    public function testPasswordFileWinsOverTheVariable(): void
    {
        $this->fixture->write('pw', "File-Passw0rd\n");

        $result = $this->fixture->run(['--admin-password-file=pw'], ['SETUP_ADMIN_PASSWORD' => 'Env-Passw0rd-123']); // gitleaks:allow ggignore - test value

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame('File-Passw0rd', $this->fixture->stateContent('admin_password_received'));
    }

    public function testEmailAndUsernameAreGivenToTheHelper(): void
    {
        $result = $this->fixture->run(['--admin-email', 'me@example.org', '--admin-username=owner.one']);

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('create-admin\.php --env-file \.env --email=me@example\.org --username=owner\.one$');
        self::assertStringContainsString('Admin login: owner.one', $result['out']);
    }

    // ------------------------------------------------------------------
    // Hooks and final check
    // ------------------------------------------------------------------

    public function testHooksScriptThatExitsZeroButSetsNothingFailsTheRun(): void
    {
        $this->fixture->write('scripts/setup-git-hooks.sh', "#!/bin/bash\nexit 0\n");

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('The git hooks are not set', $result['err']);
    }

    public function testRunWaitsForADatabaseThatAnswersLate(): void
    {
        $this->fixture->set('ping_failures', '2');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertCount(3, preg_grep('#mysqladmin ping#', $this->fixture->calls()));
    }

    /** @return array<string, array{string, string, string}> */
    public static function finalCheckFailures(): array
    {
        return [
            'server error' => ['home_code', '500', 'gives HTTP 500, not 200'],
            'redirect' => ['home_code', '302', 'gives HTTP 302, not 200'],
            'no answer' => ['fail_site', '', 'does not answer'],
            'no language file' => ['home_body', '<h1>{ Missing Text }</h1></body>', "shows 'Missing Text'"],
            'empty page' => ['home_body', '', 'The home page is not complete'],
            'page that stops before its end' => ['home_body', '<html><body><h1>Elan', 'The home page is not complete'],
            'unit tests fail' => ['fail_unit_tests', '', 'The unit tests failed'],
        ];
    }

    #[DataProvider('finalCheckFailures')]
    public function testFailedFinalCheckGivesANonZeroExit(string $state, string $value, string $message): void
    {
        $this->fixture->set($state, $value);

        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString($message, $result['err']);
        self::assertStringNotContainsString('The setup is complete', $result['out']);
    }

    public function testSiteUrlUsesThePortOfTheEnvFile(): void
    {
        $this->writeEnvFiles();
        $this->fixture->write('.env', self::ENV . "APP_HOST_PORT=8555\n");

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $this->assertCalled('curl .* http://localhost:8555/$');
        $this->assertCalled('--site-url http://localhost:8555/$');
    }

    // ------------------------------------------------------------------
    // Run again
    // ------------------------------------------------------------------

    public function testSecondRunChangesNothingAndDownloadsNothing(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        $before = $this->fixture->snapshot();
        $this->fixture->clearCalls();

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame($before, $this->fixture->snapshot());
        $this->assertNotCalled('^unzip |^curl -fsSL|provision-schema');
        $this->assertCalled('app composer migrate$');
    }

    /** @return array<string, array{string}> */
    public static function stepsThatCanFail(): array
    {
        return [
            'compose up' => ['fail_up'],
            'composer install' => ['fail_composer_install'],
            'development database' => ['fail_provision_dev'],
            'create-admin' => ['fail_create_admin'],
            'npm install' => ['fail_npm_install'],
        ];
    }

    #[DataProvider('stepsThatCanFail')]
    public function testRunAfterAFailedStepSucceeds(string $failure): void
    {
        $this->fixture->set($failure);
        $failed = $this->fixture->run();
        self::assertSame(1, $failed['status'], $failed['all']);
        self::assertStringContainsString('ERROR: ', $failed['err']);
        $this->fixture->unset($failure);

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertStringContainsString('The setup is complete', $result['out']);
    }

    public function testRunAfterAFailedDownloadSucceeds(): void
    {
        $zip = $this->fixture->downloads . '/sendinblue.zip';
        rename($zip, $zip . '.away');
        $failed = $this->fixture->run();
        self::assertSame(1, $failed['status'], $failed['all']);
        self::assertStringContainsString('Cannot download sendinblue', $failed['err']);
        rename($zip . '.away', $zip);

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertTrue($this->fixture->exists('usersc/plugins/sendinblue/install.php'));
    }

    // ------------------------------------------------------------------
    // Check mode
    // ------------------------------------------------------------------

    public function testCheckOnFreshCloneReportsEachGapAndChangesNothing(): void
    {
        $this->fixture->set('running', '');
        $before = $this->fixture->snapshot();

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertSame($before, $this->fixture->snapshot());
        foreach (
            [
                'The file .env.',
                'The file .env.test.local.',
                'UserSpice 6.2.1 (users/).',
                'The plugin sendinblue',
                'The plugin getsettings',
                'The plugin autoassignun',
                'The activation of the plugin hooker',
                'The PHP dependencies',
                'The Node dependencies',
                'The frontend build',
                'The git hooks',
                'The running Docker stack',
            ] as $gap
        ) {
            self::assertStringContainsString("Not set up: {$gap}", $result['out']);
        }
        $this->assertOnlyReadCalls();
    }

    public function testCheckAfterAFullRunFindsNothingMissing(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        $before = $this->fixture->snapshot();
        $this->fixture->clearCalls();

        $result = $this->fixture->run(['--check']);

        self::assertSame(0, $result['status'], $result['all']);
        self::assertStringContainsString('Nothing is missing', $result['out']);
        self::assertSame($before, $this->fixture->snapshot());
        $this->assertCalled('db-state\.php --env-file \.env$');
        $this->assertOnlyReadCalls();
    }

    public function testCheckNamesAFailedComposeListAsItsOwnGap(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        $this->fixture->set('fail_compose_ps');

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('Docker Compose failed', $result['all']);
        self::assertStringNotContainsString('The running Docker stack', $result['all']);
    }

    /** @return array<string, array{string, string, string}> */
    public static function databaseGaps(): array
    {
        return [
            'empty development database' => ['dbstate_dev', 'empty', 'The development database and its admin account'],
            'development migrations' => ['migration_dev', 'behind', 'New migrations in the development database'],
            'test migrations' => ['migration_test', 'behind', 'A current integration test database'],
            'interrupted test rebuild' => ['marker', '', 'A current integration test database'],
            'no admin with data' => ['gaps_dev', "No admin.\n", 'The development database: No admin.'],
            'test plugins' => ['gaps_test', "No row.\n", 'The integration test database: No row.'],
        ];
    }

    #[DataProvider('databaseGaps')]
    public function testCheckReportsADatabaseGap(string $state, string $value, string $gap): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        if ($state === 'marker') {
            $this->fixture->write('users/.setup-test-database', '');
        } else {
            $this->fixture->set($state, $value);
        }
        $before = $this->fixture->snapshot();
        $this->fixture->clearCalls();

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString("Not set up: {$gap}", $result['out']);
        self::assertSame($before, $this->fixture->snapshot());
        $this->assertOnlyReadCalls();
    }

    /** plugins.ini.php has the flags from an earlier activation, so it cannot show this. */
    public function testCheckAfterAFailedPluginActivationIsNotComplete(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        $this->fixture->unset('activated_test');
        $this->fixture->set('fail_activate_test');
        self::assertSame(1, $this->fixture->run()['status']);

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('Not set up: The integration test database: The plugins are not active.', $result['out']);
        self::assertStringNotContainsString('Nothing is missing', $result['out']);
    }

    public function testCheckThatCannotReadThePluginsFails(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        $this->fixture->set('fail_check_dev', 'boom');

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('Cannot check the plugins in the database in .env', $result['err']);
        self::assertStringNotContainsString('Nothing is missing', $result['out']);
    }

    public function testCheckReportsAUserSpiceCopyWithNoCompletionRecord(): void
    {
        self::assertSame(0, $this->fixture->run()['status']);
        unlink($this->fixture->repo . '/users/.setup-userspice');

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('no record of a complete copy', $result['out']);
    }

    public function testCheckWithARemoteDockerDoesNotReadTheDatabases(): void
    {
        $this->fixture->set('endpoint', 'tcp://10.0.0.2:2375');

        $result = $this->fixture->run(['--check']);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('The setup cannot run here', $result['out']);
        $this->assertNotCalled('compose (ps|exec|up)');
    }

    // ------------------------------------------------------------------
    // Platforms, manual steps, bash 3.2
    // ------------------------------------------------------------------

    /** @return array<string, array{string, string, string}> */
    public static function platforms(): array
    {
        return [
            'macOS' => ['Darwin', '', 'brew install unzip'],
            'Linux' => ['Linux', '6.8.0-generic', 'install the package unzip'],
            'WSL2' => ['Linux', '5.15.167.4-microsoft-standard-WSL2', 'install the package unzip'],
        ];
    }

    #[DataProvider('platforms')]
    public function testFullRunSucceedsOnEachPlatformWithoutInput(string $system, string $release, string $hint): void
    {
        $this->fixture->set('uname', $system);
        file_put_contents($this->fixture->root . '/osrelease', $release . "\n");

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);

        $this->fixture->removeTool('unzip');
        $missing = $this->fixture->run();
        self::assertSame(1, $missing['status'], $missing['all']);
        self::assertStringContainsString("unzip. Get it: {$hint}", $missing['err']);
    }

    /** Sources the library, because a test cannot make a folder in /mnt. */
    public function testCloneOnAWindowsDriveIsRefused(): void
    {
        file_put_contents($this->fixture->root . '/osrelease', "5.15-microsoft-standard-WSL2\n");
        $this->fixture->write('source-library.sh', <<<'SH'
            set -euo pipefail
            REPO_ROOT="$1"
            . scripts/lib/setup-preflight.sh
            check_platform
            print_problems

            SH);

        $windows = $this->fixture->run(['/mnt/c/Users/me/registry'], [], 'source-library.sh');
        $linux = $this->fixture->run(['/home/me/registry'], [], 'source-library.sh');

        self::assertStringContainsString('The clone is on a Windows drive (/mnt/c/Users/me/registry)', $windows['out']);
        self::assertSame([0, ''], [$linux['status'], $linux['all']]);
    }

    public function testMissingDockerOnWsl2NamesTheWslIntegration(): void
    {
        file_put_contents($this->fixture->root . '/osrelease', "5.15-microsoft-standard-WSL2\n");
        $this->fixture->removeTool('docker');

        $this->assertStopsWithoutChange([], [], 'turn on the WSL integration');
    }

    public function testFullRunListsEachManualStep(): void
    {
        $this->fixture->set('php_old');

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        $steps = (string) strstr($result['out'], 'Steps that you must do yourself');
        foreach (
            ['do not use a live Brevo key', 'Turnstile', 'Scheduled jobs', 'Git hooks: install PHP 8.5', 'install pre-commit', 'Browser tests']
            as $step
        ) {
            self::assertStringContainsString($step, $steps);
        }
    }

    public function testManualStepsLeaveOutWhatTheMachineHas(): void
    {
        $this->fixture->addPreCommit();

        $result = $this->fixture->run();

        self::assertSame(0, $result['status'], $result['all']);
        self::assertStringNotContainsString('install pre-commit', $result['out']);
        self::assertStringNotContainsString('Git hooks: install PHP', $result['out']);
    }

    public function testManualStepsTellTheTruthAboutMail(): void
    {
        $mock = $this->fixture->run();
        self::assertSame(0, $mock['status'], $mock['all']);
        self::assertStringContainsString('the site sends mail to the local mock', $mock['out']);

        $this->fixture->write('.env', str_replace('BREVO_API_HOST=', '# BREVO_API_HOST=', $this->fixture->read('.env')));
        $real = $this->fixture->run();

        self::assertSame(0, $real['status'], $real['all']);
        self::assertStringNotContainsString('the site sends mail to the local mock', $real['out']);
        self::assertStringContainsString('your .env does not send mail to the local mock', $real['out']);
        self::assertStringContainsString('BREVO_API_HOST=http://mock-brevo:8080/v3', $real['out']);
    }

    public function testManualStepsRepeatTheUserIdsOnlyWhenTheyDoNotMatch(): void
    {
        $this->fixture->set('uid', '1000');
        $this->fixture->set('gid', '1001');
        $matching = $this->fixture->run();
        self::assertSame(0, $matching['status'], $matching['all']);
        self::assertStringNotContainsString('File owner', $matching['out']);

        $this->fixture->set('uid', '1002');
        $different = $this->fixture->run();

        self::assertSame(0, $different['status'], $different['all']);
        $steps = (string) strstr($different['out'], 'Steps that you must do yourself');
        self::assertStringContainsString('set APP_UID=1002 and APP_GID=1001', $steps);
    }

    // ------------------------------------------------------------------
    // Pre-commit hook: groups of the unit tests
    // ------------------------------------------------------------------

    /** @return array<string, array{string, list<string>}> */
    public static function stagedFiles(): array
    {
        return [
            'PHP file' => ['app/page.php', ['known-broken', 'setup-script']],
            'setup script' => ['scripts/setup.sh', ['known-broken']],
            'only a setup library' => ['scripts/lib/setup-new.sh', ['known-broken']],
            'setup PHP helper' => ['scripts/setup/db-state.php', ['known-broken']],
            'git hooks script' => ['scripts/setup-git-hooks.sh', ['known-broken']],
            'schema script' => ['scripts/provision-schema.sh', ['known-broken']],
            'ignore file' => ['.gitignore', ['known-broken']],
            'pre-commit hook' => ['.githooks/pre-commit', ['known-broken']],
            'setup test' => ['tests/unit/system/SetupScriptTest.php', ['known-broken']],
            'setup fixture' => ['tests/Support/SetupFixture.php', ['known-broken']],
            'stub with no extension' => ['tests/fixtures/setup/stubs/new', ['known-broken']],
        ];
    }

    /** @param list<string> $excluded */
    #[DataProvider('stagedFiles')]
    public function testPreCommitHookExcludesOnlyTheGroupsThatDoNotApply(string $file, array $excluded): void
    {
        $this->prepareHook();
        $this->stageChange($file);

        $result = $this->fixture->run([], [], '.githooks/pre-commit');

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame(
            'phpunit --testsuite=Unit --exclude-group ' . implode(' --exclude-group ', $excluded),
            $this->fixture->stateContent('phpunit_call')
        );
    }

    /** @return array<string, array{list<string>}> */
    public static function removedSetupFiles(): array
    {
        return [
            'deleted' => [['rm', '--quiet', 'scripts/provision-schema.sh']],
            'renamed to a path outside the setup files' => [['mv', 'scripts/provision-schema.sh', 'scripts/schema.sh']],
        ];
    }

    /** @param list<string> $gitCommand */
    #[DataProvider('removedSetupFiles')]
    public function testPreCommitHookRunsTheSetupTestsWhenASetupFileGoes(array $gitCommand): void
    {
        $this->prepareHook();
        $this->fixture->git($gitCommand);

        $result = $this->fixture->run([], [], '.githooks/pre-commit');

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame(
            'phpunit --testsuite=Unit --exclude-group known-broken',
            $this->fixture->stateContent('phpunit_call')
        );
    }

    public function testPreCommitHookFailureAdviceNamesTheCommandThatItRan(): void
    {
        $this->prepareHook();
        $this->fixture->write('vendor/bin/phpunit', "#!/bin/sh\nexit 1\n");
        $this->stageChange('app/page.php');

        $result = $this->fixture->run([], [], '.githooks/pre-commit');

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString(
            "Run 'vendor/bin/phpunit --testsuite=Unit --exclude-group known-broken --exclude-group setup-script' to verify.",
            $result['out']
        );
    }

    public function testPreCommitHookRunsNoUnitTestsForAnotherShellScript(): void
    {
        $this->prepareHook();
        $this->stageChange('scripts/other.sh');

        $result = $this->fixture->run([], [], '.githooks/pre-commit');

        self::assertSame(0, $result['status'], $result['all']);
        self::assertNull($this->fixture->stateContent('phpunit_call'));
    }

    /** @return array<string, array{string}> */
    public static function bash4Constructs(): array
    {
        return [
            'associative array' => ['/\b(declare|local|typeset)\s+-[a-zA-Z]*A/'],
            'mapfile or readarray' => ['/(^|[;&|]\s*)\s*(mapfile|readarray)\b/'],
            'case conversion' => ['/\$\{[A-Za-z0-9_]+(\[[^]]*\])?(,,?|\^\^?)\}/'],
            'pipe of stderr' => ['/\|&/'],
            'append of both streams' => ['/&>>/'],
            // With `set -u`, bash 3.2 fails on an empty array without a guard.
            'array with no guard' => ['/^(?!.*(\[@\]\+|print_list)).*"\$\{[A-Za-z_]+\[@\]\}"/'],
        ];
    }

    /**
     * Reads the source, because CI has no bash 3.2 to run the script with. A
     * run on macOS uses /bin/bash, which is 3.2.
     */
    #[DataProvider('bash4Constructs')]
    public function testSetupScriptsUseNoConstructThatBash32Lacks(string $pattern): void
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(["{$root}/scripts/setup.sh"], glob("{$root}/scripts/lib/setup-*.sh") ?: []);
        self::assertGreaterThan(3, count($files));

        foreach ($files as $file) {
            $code = preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($file));
            self::assertSame(
                [],
                preg_grep($pattern, explode("\n", (string) $code)),
                basename($file)
            );
        }
    }

    // ------------------------------------------------------------------
    // setup-migration-state.sh
    // ------------------------------------------------------------------

    /** @return array<string, array{string, list<string>, string}> */
    public static function migrationStates(): array
    {
        return [
            'no phinxlog table' => ['0', [], 'behind'],
            'one migration is not applied' => ['1', ['20260101000000'], 'behind'],
            'each migration is applied' => ['1', ['20260101000000', '20260201000000'], 'current'],
        ];
    }

    /** @param list<string> $applied */
    #[DataProvider('migrationStates')]
    public function testMigrationStateComparesTheFilesWithPhinxlog(string $tables, array $applied, string $expected): void
    {
        $this->prepareMigrationState($tables, implode("\n", $applied));

        $result = $this->fixture->run(['--env-file', '.env'], [], 'scripts/lib/setup-migration-state.sh');

        self::assertSame(0, $result['status'], $result['all']);
        self::assertSame("{$expected}\n", $result['out']);
    }

    /** @return array<string, array{string}> */
    public static function failingQueries(): array
    {
        return [
            'the table lookup' => ['information_schema'],
            'the read of phinxlog' => ['phinxlog WHERE'],
        ];
    }

    /** `behind` rebuilds the test database, so an error must not give it. */
    #[DataProvider('failingQueries')]
    public function testMigrationStateQueryErrorGivesNoAnswer(string $query): void
    {
        $this->prepareMigrationState('1', '');
        $this->fixture->installExecutable('mysql', <<<SH
            #!/bin/sh
            case "\$*" in
                *'{$query}'*) exit 1 ;;
                *) echo 1 ;;
            esac

            SH);

        $result = $this->fixture->run(['--env-file', '.env'], [], 'scripts/lib/setup-migration-state.sh');

        self::assertNotSame(0, $result['status'], $result['all']);
        self::assertSame('', $result['out']);
    }

    public function testMigrationStateRefusesADatabaseNameThatCanChangeTheQuery(): void
    {
        $this->prepareMigrationState('1', '');
        $this->fixture->write('.env', "DB_NAME=x' OR '1\n");

        $result = $this->fixture->run(['--env-file', '.env'], [], 'scripts/lib/setup-migration-state.sh');

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString('can contain only letters', $result['err']);
        self::assertSame([], $this->fixture->calls());
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function prepareMigrationState(string $tables, string $versions): void
    {
        $this->fixture->write('.env', self::ENV);
        $this->fixture->write('database/migrations/20260101000000_first.php', '');
        $this->fixture->write('database/migrations/20260201000000_second.php', '');
        $this->fixture->set('mysql_tables', $tables);
        $this->fixture->set('mysql_versions', $versions);
        $this->fixture->installExecutable('mysql', <<<'SH'
            #!/bin/sh
            echo "mysql $*" >> "$SETUP_STUB_STATE/calls.log"
            case "$*" in
                *information_schema*) cat "$SETUP_STUB_STATE/mysql_tables" ;;
                *) cat "$SETUP_STUB_STATE/mysql_versions" ;;
            esac

            SH);
    }

    private function prepareHook(): void
    {
        $this->fixture->write('composer.json', '{}');
        $this->fixture->write('vendor/bin/phpunit', <<<'SH'
            #!/bin/sh
            printf 'phpunit %s' "$*" > "$SETUP_STUB_STATE/phpunit_call"

            SH);
        chmod($this->fixture->repo . '/vendor/bin/phpunit', 0755);
    }

    /**
     * Appends, because the file can be the hook that the test then runs. The
     * hook ends with no newline, so the added text starts with one.
     */
    private function stageChange(string $file): void
    {
        $content = $this->fixture->exists($file) ? $this->fixture->read($file) : '';
        $this->fixture->write($file, $content . "\n# changed\n");
        $this->fixture->git(['add', '-f', $file]);
    }

    private function writeEnvFiles(): void
    {
        $this->fixture->write('.env', self::ENV);
        $this->fixture->write('.env.test.local', self::TEST_ENV);
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     * @return array{status: int, out: string, err: string, all: string}
     */
    private function assertStopsWithoutChange(array $arguments, array $environment, string $message): array
    {
        $before = $this->fixture->snapshot();

        $result = $this->fixture->run($arguments, $environment);

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString($message, $result['err']);
        self::assertSame($before, $this->fixture->snapshot());
        $this->assertNotCalled('compose (up|exec)|^(npm|composer|unzip) |^curl ');

        return $result;
    }

    private function assertDownloadRefused(string $message): void
    {
        $result = $this->fixture->run();

        self::assertSame(1, $result['status'], $result['all']);
        self::assertStringContainsString($message, $result['err']);
        self::assertFalse($this->fixture->exists('users/includes/user_spice_ver.php'));
        self::assertFalse($this->fixture->exists('users/.setup-userspice'));
        self::assertFalse($this->fixture->exists('users/.setup-work'));
        $this->assertNotCalled('compose up');
    }

    private function assertPasswordStayedPrivate(string $password, string $output): void
    {
        self::assertStringNotContainsString($password, implode("\n", $this->fixture->calls()), 'argv');
        self::assertStringNotContainsString($password, $output);
        self::assertNull($this->fixture->stateContent('leaked_env'));
    }

    private function assertCalled(string $pattern): void
    {
        self::assertNotEmpty(preg_grep("#{$pattern}#", $this->fixture->calls()), "No call matches {$pattern}");
    }

    private function assertNotCalled(string $pattern): void
    {
        self::assertSame([], preg_grep("#{$pattern}#", $this->fixture->calls()), $pattern);
    }

    /** --check can only ask Docker questions and run helpers that read. */
    private function assertOnlyReadCalls(): void
    {
        $allowed = '#^docker (context inspect|compose version|info$|ps -a |volume ls |compose ps|compose exec -T -u www-data app '
            . '(php scripts/setup/db-state\.php|php scripts/setup/activate-plugins\.php --check (site|tests)|bash scripts/lib/setup-migration-state\.sh) )#';
        $calls = $this->fixture->calls();
        self::assertNotEmpty($calls);
        self::assertSame([], preg_grep($allowed, $calls, PREG_GREP_INVERT));
    }

    /** @param list<string> $patterns */
    private function assertCallsInOrder(array $patterns): void
    {
        $calls = $this->fixture->calls();
        $position = 0;
        foreach ($patterns as $pattern) {
            while ($position < count($calls) && preg_match("#{$pattern}#", $calls[$position]) !== 1) {
                $position++;
            }
            self::assertLessThan(count($calls), $position, "No call in order matches {$pattern}\n" . implode("\n", $calls));
            $position++;
        }
    }
}
