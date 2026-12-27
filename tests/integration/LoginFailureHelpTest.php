<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\UserscPageClient;

/**
 * #2831: a failed sign-in shows help text with a Forgot password link. The text
 * must be the same for every account state. Forgot password must also work for
 * an unverified account that has no password.
 *
 * Uses Tests\Support\UserscPageClient. The test sends no mail: the test schema
 * has no Brevo key, and each address is at example.com.
 *
 * @see usersc/login.php
 * @see https://github.com/elan-registry/registry/issues/2831
 */
#[Group('integration')]
final class LoginFailureHelpTest extends IntegrationTestCase
{
    use UserscPageClient;

    /** A fixed REMOTE_ADDR gives this class its own 'ip' rate-limit bucket. */
    private const TEST_IP = '203.0.113.11';

    private const FORGOT_PAGE = 'users/forgot_password.php';
    private const RESET_PAGE = 'users/forgot_password_reset.php';
    private const PASSWORD = 'testpass123';
    /**
     * login_attempt user_max is 15. In a development environment,
     * usersc/includes/rate_limits_dev_override.php multiplies it by 100.
     */
    private const FAILURES_TO_LIMIT_ACCOUNT = 1500;

    private bool $seededEmailRow = false;
    private int $logFloor = 0;
    /** @var list<int> */
    private array $accountIds = [];

    public static function tearDownAfterClass(): void
    {
        self::stopPageServer();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDatabase();

        $this->startPageClient('login.php', self::TEST_IP, [self::FORGOT_PAGE, self::RESET_PAGE]);
        $this->seedEmailRow();

        foreach (['login_attempt', 'password_reset_request', 'password_reset_submit'] as $action) {
            $this->trackNewRateLimitRows($action);
        }
        $this->logFloor = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) AS id FROM logs')->first()->id;
    }

    protected function tearDown(): void
    {
        if ($this->databaseConnected) {
            // A sign-in and a reset write rows that no fixture owns. In logs, user_id 0 is an
            // unknown account. Each delete takes only rows that this test can have written.
            $logIds = [0, ...$this->accountIds];
            $marks = implode(',', array_fill(0, count($logIds), '?'));
            $this->db->query("DELETE FROM logs WHERE user_id IN ({$marks}) AND id > {$this->logFloor}", $logIds);
            foreach ($this->accountIds as $accountId) {
                $this->db->query('DELETE FROM users_session WHERE user_id = ?', [$accountId]);
            }
            $this->db->query('DELETE FROM us_ip_list WHERE ip = ?', [self::TEST_IP]);
            if ($this->seededEmailRow) {
                $this->db->query('DELETE FROM email WHERE id = 1');
            }
        }

        $this->stopPageClient();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * login.php hides the Forgot Password link when the `email` row has no mail
     * settings, and the test schema has no row. The values are fake. isSMTP = 1
     * sends core email() to port 1 on the local host, which refuses a connection.
     */
    private function seedEmailRow(): void
    {
        $exists = (int) $this->db->query('SELECT COUNT(*) AS cnt FROM email WHERE id = 1')->first()->cnt;
        if ($exists !== 0) {
            return;
        }
        $this->assertTrue($this->db->insert('email', [
            'id' => 1,
            'website_name' => 'Test',
            'smtp_server' => '127.0.0.1',
            'smtp_port' => 1,
            'isSMTP' => 1,
            'email_login' => 'sender@example.com',
            'email_pass' => 'not-a-real-password',
            'from_name' => 'Test',
            'from_email' => 'sender@example.com',
            'transport' => 'tls',
            'verify_url' => 'http://localhost/',
            'email_act' => 0,
        ]), 'Could not seed the email row: ' . $this->db->errorString());
        $this->seededEmailRow = true;
    }

    /**
     * @return array{id: int, email: string}
     */
    private function createAccount(bool $withPassword): array
    {
        $email = 'signin-help-' . uniqid() . '@example.com';
        $data = ['email' => $email, 'email_verified' => $withPassword ? 1 : 0];
        if (!$withPassword) {
            $data['password'] = null;
        }
        $id = $this->createTestUser($data);
        $this->accountIds[] = $id;

        $row = $this->db->query('SELECT password FROM users WHERE id = ?', [$id])->first();
        $this->assertSame($withPassword, $row->password !== null, 'The fixture must have the requested password state');

        return ['id' => $id, 'email' => $email];
    }

    private function unknownEmail(): string
    {
        return 'nobody-' . uniqid() . '@example.com';
    }

    private function userRow(int $userId): object
    {
        return $this->db->query('SELECT * FROM users WHERE id = ?', [$userId])->first();
    }

    /**
     * Writes failed attempts for one account, in the form RateLimit writes them.
     * One INSERT is much faster than that number of sign-ins.
     */
    private function exhaustLoginLimit(int $userId): void
    {
        $row = [hash('sha256', 'user::' . $userId), 'login_attempt', 0, date('Y-m-d H:i:s'), '[]'];
        $this->db->query(
            'INSERT INTO us_rate_limits (identifier_key, action, success, attempt_time, metadata) VALUES '
                . implode(',', array_fill(0, self::FAILURES_TO_LIMIT_ACCOUNT, '(?, ?, ?, ?, ?)')),
            array_merge(...array_fill(0, self::FAILURES_TO_LIMIT_ACCOUNT, $row))
        );
        $this->assertFalse($this->db->error(), 'Could not seed rate-limit rows: ' . $this->db->errorString());
    }

    // ------------------------------------------------------------------
    // Page helpers
    // ------------------------------------------------------------------

    private function csrfFrom(string $body): string
    {
        $matched = preg_match(
            '/value=[\'"]([0-9a-f]{64})[\'"]\s+name=[\'"]csrf[\'"]|name=[\'"]csrf[\'"]\s+value=[\'"]([0-9a-f]{64})[\'"]/',
            $body,
            $m
        );
        $this->assertSame(1, $matched, 'Could not find a csrf field on the page');

        return $m[1] !== '' ? $m[1] : $m[2];
    }

    private function fetchCsrfToken(?string $path = null): string
    {
        $result = $this->request('GET', null, $path);
        $this->assertSame(200, $result['status'], 'GET must succeed to obtain a CSRF token');

        return $this->csrfFrom($result['body']);
    }

    /**
     * @return array{status: int, body: string}
     */
    private function postLogin(string $username, string $password, ?string $csrf = null): array
    {
        return $this->request('POST', http_build_query([
            'csrf' => $csrf ?? $this->fetchCsrfToken(),
            'username' => $username,
            'password' => $password,
        ]));
    }

    /** Inner HTML of the help box, or '' when the page has no box. */
    private function helpBox(string $body): string
    {
        return preg_match('/<div[^>]*data-testid="signin-help"[^>]*>(.*?)<\/div>/s', $body, $m) === 1 ? trim($m[1]) : '';
    }

    /** Text of the error toasts, which the page holds as JSON strings. */
    private function errorToast(string $body): string
    {
        preg_match_all('/userSpiceMessage\(("(?:[^"\\\\]|\\\\.)*"),\s*\'danger\'\)/', $body, $m);

        return implode("\n", array_map(
            static fn (string $json): string => (string) json_decode($json, false, 512, JSON_THROW_ON_ERROR),
            $m[1]
        ));
    }

    private function assertHasHelpBoxWithLink(string $body): void
    {
        $box = $this->helpBox($body);
        $this->assertNotSame('', $box, 'A failed sign-in must show the help box');
        $this->assertMatchesRegularExpression('/<a href="[^"]*users\/forgot_password\.php">/', $box);
        $this->assertStringContainsString('Forgot password', $box);
    }

    // ------------------------------------------------------------------
    // Criterion 1: every failed sign-in shows the help text
    // ------------------------------------------------------------------

    /**
     * The pattern proves that the intended failure happened. The page can show a
     * lang() key in place of the English text, so each pattern allows both.
     *
     * @return array<string, array{string, string}>
     */
    public static function failedSignInProvider(): array
    {
        $badCredentials = '/SIGNIN_FAIL|FAILED LOGIN/';

        return [
            'wrong password' => ['wrong password', $badCredentials],
            'unknown account' => ['unknown account', $badCredentials],
            'unverified account with no password' => ['no password', $badCredentials],
            'empty password' => ['empty password', '/(GEN_PASS|Password)\b.*(GEN_REQ|is required)/i'],
            'wrong CSRF token' => ['wrong csrf', '/CSRF Error/'],
            'rate-limited account' => ['rate limited', '/RATE_LIMIT_LOGIN|Too many login attempts/'],
        ];
    }

    #[DataProvider('failedSignInProvider')]
    public function testFailedSignInShowsHelpBoxWithForgotPasswordLink(string $case, string $expectedError): void
    {
        $account = $this->createAccount($case !== 'no password');
        $username = $case === 'unknown account' ? $this->unknownEmail() : $account['email'];
        $password = match ($case) {
            'empty password' => '',
            // The correct password proves that the rate limit refused the sign-in.
            'rate limited', 'wrong csrf' => self::PASSWORD,
            default => 'not-the-password',
        };
        if ($case === 'rate limited') {
            $this->exhaustLoginLimit($account['id']);
        }
        $csrf = $this->fetchCsrfToken();
        if ($case === 'wrong csrf') {
            $csrf = str_repeat('0', 64);
        }

        $result = $this->postLogin($username, $password, $csrf);

        $this->assertSame(200, $result['status'], 'A failed sign-in must render the page, not redirect');
        $this->assertMatchesRegularExpression($expectedError, $this->errorToast($result['body']));
        $this->assertHasHelpBoxWithLink($result['body']);
    }

    public function testPlainGetShowsNoHelpBox(): void
    {
        $result = $this->request('GET', null);

        $this->assertSame(200, $result['status']);
        // Without these, an error page or a hidden Forgot link would also have no box.
        $this->assertStringContainsString('id="login-form"', $result['body']);
        $this->assertStringContainsString('users/forgot_password.php', $result['body']);
        $this->assertStringNotContainsString('data-testid="signin-help"', $result['body']);
    }

    /** The page must not link to a password reset that the site hides. */
    public function testNoHelpBoxWhenTheSiteHidesTheForgotPasswordLink(): void
    {
        $account = $this->createAccount(true);
        $original = (string) $this->db->query('SELECT email_pass FROM email WHERE id = 1')->first()->email_pass;
        // '1234' is the UserSpice placeholder, so login.php treats mail as not set up.
        $this->db->query("UPDATE email SET email_pass = '1234' WHERE id = 1");

        try {
            $result = $this->postLogin($account['email'], 'not-the-password');
        } finally {
            $this->db->query('UPDATE email SET email_pass = ? WHERE id = 1', [$original]);
        }

        $this->assertSame(200, $result['status']);
        $this->assertMatchesRegularExpression('/SIGNIN_FAIL|FAILED LOGIN/', $this->errorToast($result['body']));
        $this->assertStringContainsString('id="login-form"', $result['body']);
        $this->assertStringNotContainsString('data-testid="signin-help"', $result['body']);
    }

    // ------------------------------------------------------------------
    // Criterion 2: the response does not show if an account exists
    // ------------------------------------------------------------------

    public function testFailedSignInTextIsIdenticalForEveryAccountState(): void
    {
        $usernames = [
            'account with a password' => $this->createAccount(true)['email'],
            'account with no password' => $this->createAccount(false)['email'],
            'unknown account' => $this->unknownEmail(),
        ];

        $boxes = [];
        $toasts = [];
        foreach ($usernames as $state => $username) {
            $result = $this->postLogin($username, 'not-the-password');
            $this->assertSame(200, $result['status'], $state);
            $boxes[$state] = $this->helpBox($result['body']);
            $toasts[$state] = $this->errorToast($result['body']);
            $this->assertNotSame('', $boxes[$state], "{$state}: no help box");
            $this->assertNotSame('', $toasts[$state], "{$state}: no error toast");
        }

        foreach (['account with no password', 'unknown account'] as $state) {
            $this->assertSame($boxes['account with a password'], $boxes[$state], "Help box differs: {$state}");
            $this->assertSame($toasts['account with a password'], $toasts[$state], "Error toast differs: {$state}");
        }
    }

    // ------------------------------------------------------------------
    // Criterion 3: Forgot password works for an account with no password
    // ------------------------------------------------------------------

    public function testForgotPasswordLetsUnverifiedAccountWithNoPasswordSetOneAndSignIn(): void
    {
        $account = $this->createAccount(false);
        $newPassword = 'Str0ng-Passw0rd-Reset-2831!';
        // With a key, the reset request would send real mail.
        $this->assertSame(
            0,
            (int) $this->db->query("SELECT COUNT(*) AS cnt FROM plg_sendinblue WHERE `key` <> ''")->first()->cnt,
            'The test schema must have no Brevo API key'
        );

        $requested = $this->request('POST', http_build_query([
            'csrf' => $this->fetchCsrfToken(self::FORGOT_PAGE),
            'email' => $account['email'],
            'forgotten_password' => '1',
        ]), self::FORGOT_PAGE);

        $this->assertSame(200, $requested['status']);
        $row = $this->userRow($account['id']);
        $this->assertNotEmpty($row->vericode, 'The reset request must store a new code');
        $this->assertGreaterThan(time(), strtotime((string) $row->vericode_expiry), 'The code must expire in the future');

        // The page stores only a hash of the emailed code, so store a known one.
        $code = 'signinhelp' . bin2hex(random_bytes(5));
        $this->db->update('users', $account['id'], ['vericode' => hashVericode($code)]);

        $link = self::RESET_PAGE . '?' . http_build_query([
            'reset' => 1,
            'email' => $account['email'],
            'vericode' => $code,
            'user_id' => $account['id'],
        ]);
        $reset = $this->request('POST', http_build_query([
            'csrf' => $this->fetchCsrfToken($link),
            'email' => $account['email'],
            'vericode' => $code,
            'password' => $newPassword,
            'confirm' => $newPassword,
            'resetPassword' => 'Reset',
        ]), $link);

        $this->assertSame(200, $reset['status'], 'The reset page must accept the new password, not redirect');
        $row = $this->userRow($account['id']);
        $this->assertTrue(password_verify($newPassword, (string) $row->password), 'The new password must be stored');
        $this->assertSame(1, (int) $row->email_verified);

        $loginsBefore = (int) $row->logins;
        $signIn = $this->postLogin($account['email'], $newPassword);

        $this->assertSame(302, $signIn['status'], 'A sign-in with the new password must redirect');
        $this->assertSame($loginsBefore + 1, (int) $this->userRow($account['id'])->logins);
    }
}
