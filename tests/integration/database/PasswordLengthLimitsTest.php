<?php

declare(strict_types=1);

require_once __DIR__ . '/../IntegrationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * #2814: UserSpice keeps the password length limits in two tables. The checklist
 * reads `us_password_strength`, and the server rule reads `settings`. They must match.
 *
 * A missing row or an unapplied migration is a failure, not a skip.
 *
 * The User Settings tests run the page in a `php -r` subprocess with a signed-in
 * user, because the page can call exit().
 */
#[Group('integration')]
#[Group('migration')]
final class PasswordLengthLimitsTest extends IntegrationTestCase
{
    private const MIN = 6;
    private const MAX = 64;

    /** Meets each character rule, so only the length decides the result. */
    private const SUFFIX = 'Aa1!';

    private const OLD_PASSWORD = 'Old-Passw0rd-xyz';

    private object $settings;
    private object $checklist;
    private mixed $originalPwSettings = null;
    private ?int $changedMaxPw = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDatabase();

        $this->settings = $this->requireRow('settings');
        $this->checklist = $this->requireRow('us_password_strength');

        // userSpicePasswordStrength() reads this global.
        $this->originalPwSettings = $GLOBALS['pw_settings'] ?? null;
        $GLOBALS['pw_settings'] = $this->checklist;
    }

    protected function tearDown(): void
    {
        $GLOBALS['pw_settings'] = $this->originalPwSettings;
        if ($this->changedMaxPw !== null) {
            $this->db->query('UPDATE settings SET max_pw = ? WHERE id = 1', [$this->changedMaxPw]);
        }

        parent::tearDown();
    }

    /** $table is a fixed literal from this class. */
    private function requireRow(string $table): object
    {
        $row = $this->db->query("SELECT * FROM {$table} WHERE id = 1")->first();
        $this->assertIsObject($row, "{$table} row id = 1 is missing. Run: composer migrate");

        return $row;
    }

    public function testChecklistLimitsEqualServerLimits(): void
    {
        $this->assertSame(
            ['min' => self::MIN, 'max' => self::MAX],
            ['min' => (int) $this->settings->min_pw, 'max' => (int) $this->settings->max_pw],
            'settings has the wrong password limits. Run: composer migrate'
        );
        $this->assertSame(
            ['min' => (int) $this->settings->min_pw, 'max' => (int) $this->settings->max_pw],
            ['min' => (int) $this->checklist->min_length, 'max' => (int) $this->checklist->max_length],
            'The checklist limits (us_password_strength) differ from the server limits (settings)'
        );
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function maximumLengthProvider(): array
    {
        return [
            'at the maximum' => [self::MAX, true],
            'over the maximum' => [self::MAX + 1, false],
        ];
    }

    /**
     * The join, reset and User Settings pages all use this Validate rule. Join and
     * reset also call userSpicePasswordStrength(). This test gives it the raw
     * password. The upstream reset page gives it the HTML-encoded password.
     */
    #[DataProvider('maximumLengthProvider')]
    public function testServerChecksApplyTheMaximumLength(int $length, bool $accepted): void
    {
        $password = str_repeat('a', $length - strlen(self::SUFFIX)) . self::SUFFIX;
        $this->assertSame($length, strlen($password));

        $validation = new Validate();
        $validation->check(['password' => $password], [
            'password' => [
                'display' => 'Password',
                'required' => true,
                'min' => $this->settings->min_pw,
                'max' => $this->settings->max_pw,
            ],
        ]);

        $this->assertSame($accepted, $validation->passed(), 'Validate gave the wrong result');
        $this->assertSame(
            $accepted,
            userSpicePasswordStrength($password)['isValid'],
            'userSpicePasswordStrength() gave the wrong result'
        );
    }

    /**
     * User Settings has no checklist. Its popover states the limits, so it must
     * follow the database and not print fixed numbers.
     */
    public function testUserSettingsPopoverPrintsTheLimitsFromTheDatabase(): void
    {
        $userId = $this->createSettingsUser();
        $this->changedMaxPw = (int) $this->settings->max_pw;
        $this->db->query('UPDATE settings SET max_pw = 63 WHERE id = 1');

        $page = $this->runUserSettings($userId, []);

        $this->assertStringContainsString('data-bs-content="' . self::MIN . ' char min, 63 max."', $page);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function newPasswordProvider(): array
    {
        $atMaximum = str_repeat('a', self::MAX - strlen(self::SUFFIX)) . self::SUFFIX;

        return [
            'at the maximum' => [$atMaximum, true],
            'over the maximum' => ['a' . $atMaximum, false],
            'not valid UTF-8' => ["Str0ng-Passw0rd\xFF", false],
        ];
    }

    #[DataProvider('newPasswordProvider')]
    public function testUserSettingsChangesThePasswordOnlyWhenItIsAccepted(string $password, bool $accepted): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->passwordHash($userId);

        $this->runUserSettings($userId, ['password' => $password, 'confirm' => $password, 'old' => self::OLD_PASSWORD]);

        $after = $this->passwordHash($userId);
        if ($accepted) {
            $this->assertTrue(password_verify($password, $after), 'The new password must be stored');
        } else {
            $this->assertSame($before, $after, 'A rejected password must not change the stored hash');
        }
    }

    /** A signed-in Member with a profiles row and a known password. */
    private function createSettingsUser(): int
    {
        $userId = $this->createTestUser([
            'permissions' => 1,
            'password' => password_hash(self::OLD_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ], true);
        $this->grantTestPermission($userId, 1);

        return $userId;
    }

    private function passwordHash(int $userId): string
    {
        return (string) $this->db->query('SELECT password FROM users WHERE id = ?', [$userId])->first()->password;
    }

    /**
     * Runs usersc/user_settings.php as $userId and returns its output. An empty
     * $post is a GET. Values travel as base64, because escapeshellarg() drops
     * bytes that are not valid UTF-8.
     *
     * @param array<string, string> $post
     */
    private function runUserSettings(int $userId, array $post): string
    {
        $root = dirname(__DIR__, 3);
        $page = $root . '/usersc/user_settings.php';

        if ($post !== []) {
            $user = $this->db->query('SELECT username, fname, lname, email FROM users WHERE id = ?', [$userId])->first(true);
            $post += $user;
        }

        $postSnippet = '';
        foreach ($post as $key => $value) {
            $postSnippet .= sprintf('$_POST[%s] = base64_decode(%s); ', var_export($key, true), var_export(base64_encode((string) $value), true));
        }

        $script = sprintf(
            '$_SERVER["SCRIPT_FILENAME"] = %1$s; require %2$s . "/vendor/autoload.php"; '
            . '\Dotenv\Dotenv::createMutable(%2$s, ".env.test.local")->load(); '
            . '$_SERVER["DOCUMENT_ROOT"] = %2$s; $_SERVER["REQUEST_METHOD"] = %3$s; '
            . 'chdir(%2$s . "/usersc"); require_once %2$s . "/users/init.php"; '
            . '%4$s $u = new User(); $u->find(%5$d); '
            . '(new ReflectionClass($u))->getProperty("_isLoggedIn")->setValue($u, true); '
            . '$user = $u; %6$s require %1$s;',
            var_export($page, true),
            var_export($root, true),
            var_export($post === [] ? 'GET' : 'POST', true),
            $post === [] ? '' : '$_POST["csrf"] = \Token::generate();',
            $userId,
            $postSnippet
        );

        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $var) {
            $value = $_ENV[$var] ?? getenv($var);
            if ($value !== false && $value !== '') {
                putenv("{$var}={$value}");
            }
        }

        try {
            return (string) shell_exec('php -r ' . escapeshellarg($script) . ' 2>&1');
        } finally {
            foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $var) {
                putenv($var);
            }
        }
    }
}
