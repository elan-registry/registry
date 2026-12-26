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
 * The User Settings test posts to the page with invokeEndpoint(), because the
 * page calls exit().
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDatabase();

        $this->settings = $this->requireRow('settings');
        $this->checklist = $this->requireRow('us_password_strength');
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
     * The second value is a part of the error that User Settings shows for a
     * rejected password.
     *
     * @return array<string, array{string, ?string}>
     */
    public static function newPasswordProvider(): array
    {
        $atMaximum = str_repeat('a', self::MAX - strlen(self::SUFFIX)) . self::SUFFIX;

        return [
            'at the maximum' => [$atMaximum, null],
            'over the maximum' => ['a' . $atMaximum, 'max ' . self::MAX . ' char'],
        ];
    }

    #[DataProvider('newPasswordProvider')]
    public function testUserSettingsChangesThePasswordOnlyWhenItIsAccepted(string $password, ?string $error): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->passwordHash($userId);

        $user = $this->db->query('SELECT username, fname, lname, email FROM users WHERE id = ?', [$userId])->first(true);
        $result = $this->invokeEndpoint(
            'usersc/user_settings.php',
            ['password' => $password, 'confirm' => $password] + $user,
            $userId,
            options: ['reauthAgeMinutes' => 0, 'language' => true]
        );
        $this->assertSame(0, $result['exitCode'], $result['raw']);

        $after = $this->passwordHash($userId);
        if ($error === null) {
            $this->assertTrue(password_verify($password, $after), 'The new password must be stored');
        } else {
            $this->assertSame($before, $after, 'A rejected password must not change the stored hash');
            // The unchanged hash alone also passes when the page fails to run.
            $this->assertStringContainsString($error, implode(' ', $result['flash']['error']));
        }
    }

    /** Create a Member with a profiles row and a known password. It does not sign in. */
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
}
