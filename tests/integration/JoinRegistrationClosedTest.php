<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\UserscPageClient;

/**
 * usersc/join.php must process a registration POST only when
 * `settings.registration` is 1. A direct POST with a valid CSRF token must not
 * create a user while registration is closed.
 *
 * The class also covers which passwords this page accepts (#2814).
 *
 * Uses Tests\Support\UserscPageClient, as LoginFailureLoggingTest does. The
 * token comes from a GET while registration is open. The test then closes
 * registration and sends the POST on the same session. The closed page does
 * not render a token, so there is no other way to get one.
 *
 * @see usersc/join.php
 */
#[Group('integration')]
final class JoinRegistrationClosedTest extends IntegrationTestCase
{
    use UserscPageClient;

    /** A fixed REMOTE_ADDR gives this class its own 'ip' rate-limit bucket. */
    private const TEST_IP = '203.0.113.10';

    private ?int $originalRegistration = null;
    private ?int $originalEmailAct = null;
    private string $email = '';
    /** @var list<string> Tables where this test inserted the id = 1 row that join.php reads. */
    private array $seededTables = [];

    public static function tearDownAfterClass(): void
    {
        self::stopPageServer();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDatabase();

        $this->startPageClient('join.php', self::TEST_IP);

        $row = $this->db->query('SELECT registration FROM settings WHERE id = 1')->first();
        $this->originalRegistration = (int) $row->registration;

        // email_act = 0 skips the verification email, so no mail leaves the test.
        // An existing row may have email_act = 1, so set it here and restore it in tearDown().
        $this->seedRowJoinNeeds('email', 'email_act', '0');
        $this->originalEmailAct = (int) $this->db->query('SELECT email_act FROM email WHERE id = 1')->first()->email_act;
        $this->db->query('UPDATE email SET email_act = 0 WHERE id = 1');

        $this->email = 'join-closed-' . uniqid() . '@example.com';
        $this->clearRegistrationRateLimits();
    }

    protected function tearDown(): void
    {
        if ($this->databaseConnected) {
            if ($this->originalRegistration !== null) {
                $this->setRegistration($this->originalRegistration);
            }
            if ($this->originalEmailAct !== null) {
                $this->db->query('UPDATE email SET email_act = ? WHERE id = 1', [$this->originalEmailAct]);
            }
            $this->clearRegistrationRateLimits();
            foreach ($this->seededTables as $table) {
                $this->db->query("DELETE FROM {$table} WHERE id = 1");
            }
            if ($this->email !== '') {
                $this->deleteRegisteredUser();
            }
        }

        $this->stopPageClient();

        parent::tearDown();
    }

    /**
     * join.php reads the `email` row, and this class sets `email_act` on row id = 1.
     * A freshly provisioned test schema does not have the row, so the test adds it
     * when it is missing and removes only what it added.
     * $table and $columns are fixed literals from this class.
     */
    private function seedRowJoinNeeds(string $table, string $columns, string $values): void
    {
        $exists = (int) $this->db->query("SELECT COUNT(*) AS cnt FROM {$table} WHERE id = 1")->first()->cnt;
        if ($exists === 0) {
            $this->db->query("INSERT INTO {$table} (id, {$columns}) VALUES (1, {$values})");
            $this->seededTables[] = $table;
        }
    }

    private function setRegistration(int $value): void
    {
        $this->db->query('UPDATE settings SET registration = ? WHERE id = 1', [$value]);
    }

    /** Deletes only this test's IP bucket. identifier_key matches RateLimit::buildIdentifierKey(). */
    private function clearRegistrationRateLimits(): void
    {
        $this->db->query(
            "DELETE FROM us_rate_limits WHERE action LIKE 'registration%' AND identifier_key = ?",
            [hash('sha256', 'ip::' . self::TEST_IP)]
        );
    }

    /**
     * The open-registration case creates a user and, through
     * usersc/scripts/during_user_creation.php, its profile, a remember-me
     * session, an IP-list row, and log rows. Up to two of those log rows use
     * user_id 0. The test schema has no foreign keys, so nothing cascades.
     */
    private function deleteRegisteredUser(): void
    {
        // first() returns an empty array, not null, when no row matches.
        $row = $this->db->query('SELECT id FROM users WHERE email = ?', [$this->email])->first(true);
        if (!is_array($row) || !isset($row['id'])) {
            return;
        }
        $id = (int) $row['id'];
        foreach (['user_permission_matches', 'profiles', 'users_session', 'us_ip_list', 'logs'] as $table) {
            $this->db->query("DELETE FROM {$table} WHERE user_id = ?", [$id]);
        }
        $this->db->query(
            'DELETE FROM logs WHERE user_id = 0 AND (lognote LIKE ? OR lognote LIKE ?)',
            ["New user {$id}:%", "%user_id={$id}"]
        );
        $this->db->query('DELETE FROM users WHERE id = ?', [$id]);
        $this->deleteDeletedUserAddressRows([$id]);
    }

    private function countUsersWithEmail(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) AS cnt FROM users WHERE email = ?', [$this->email])->first()->cnt;
    }

    private function countRegistrationLogs(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) AS cnt FROM logs WHERE lognote LIKE 'join.php: Registration%'")->first()->cnt;
    }

    /** Fresh session while registration is open; returns the session-bound CSRF token. */
    private function fetchCsrfToken(): string
    {
        $this->setRegistration(1);
        $result = $this->request('GET', null);
        $this->assertSame(200, $result['status'], 'GET join.php must succeed to obtain a CSRF token');

        $matched = preg_match('/name="csrf"/', $result['body']) === 1
            ? preg_match('/value="([0-9a-f]{64})"\s+name="csrf"|name="csrf"\s+value="([0-9a-f]{64})"/', $result['body'], $m)
            : 0;
        $this->assertSame(1, $matched, 'Could not find a 64-char hex csrf hidden field on the open join page');

        $token = $m[1] !== '' ? $m[1] : $m[2];
        $this->assertNotSame('', $token);

        return $token;
    }

    /**
     * @return array{status: int, body: string}
     */
    private function postValidRegistration(string $csrf, string $password = 'Aa1!Aa1!Aa1!Aa1!'): array
    {
        return $this->request('POST', http_build_query([
            'csrf' => $csrf,
            'username' => 'joinclosed' . substr(uniqid(), -8),
            'fname' => 'Join',
            'lname' => 'Closed',
            'email' => $this->email,
            'password' => $password,
            'confirm' => $password,
        ]));
    }

    public function testValidPostWithValidCsrfCreatesNoUserWhileRegistrationIsClosed(): void
    {
        $csrf = $this->fetchCsrfToken();
        $this->setRegistration(0);
        $logsBefore = $this->countRegistrationLogs();

        $result = $this->postValidRegistration($csrf);

        // Without these, a fatal or an early redirect would also leave the user count at 0.
        $this->assertSame(200, $result['status'], 'A closed registration must render the closed page, not redirect');
        // The built-in server may render the lang() key instead of the English text.
        $this->assertMatchesRegularExpression(
            '/JOIN_CLOSED|registration is disabled/',
            $result['body'],
            'A closed registration must render the closed-registration page'
        );
        $this->assertSame(0, $this->countUsersWithEmail(), 'A closed registration must not create a user');
        $this->assertSame(
            $logsBefore,
            $this->countRegistrationLogs(),
            'A closed registration must not reach the CSRF, rate-limit or validation logs'
        );
    }

    public function testValidPostWithValidCsrfCreatesUserWhileRegistrationIsOpen(): void
    {
        $csrf = $this->fetchCsrfToken();

        $this->postValidRegistration($csrf);

        $this->assertSame(
            1,
            $this->countUsersWithEmail(),
            'Control case: the same POST must create a user when registration is open'
        );
    }

    /**
     * The `&` matters. UserSpice encodes it to 5 characters, and a length check on
     * the encoded value rejects this password.
     */
    public function testPasswordAtTheMaximumLengthCreatesUser(): void
    {
        // With the rules off, join.php makes no strength check and this test proves nothing.
        $rules = $this->db->query('SELECT meter_active, enforce_rules FROM us_password_strength WHERE id = 1')->first();
        $this->assertSame([1, 1], [(int) $rules->meter_active, (int) $rules->enforce_rules]);
        $password = str_repeat('a', 60) . 'Aa1&';
        $this->assertSame(64, strlen($password));
        $csrf = $this->fetchCsrfToken();

        $this->postValidRegistration($csrf, $password);

        $this->assertSame(1, $this->countUsersWithEmail(), 'A 64-character password must be accepted');
        $hash = (string) $this->db->query('SELECT password FROM users WHERE email = ?', [$this->email])->first()->password;
        // login.php and the old-password check on User Settings verify the encoded value.
        $this->assertTrue(
            password_verify(htmlspecialchars($password, ENT_QUOTES, 'UTF-8'), $hash),
            'The stored hash must match the value that login.php verifies'
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedPasswordProvider(): array
    {
        return [
            'over the maximum length' => [str_repeat('a', 61) . 'Aa1!'],
            'not valid UTF-8' => ["Str0ng-Passw0rd-xyz\xFF"],
        ];
    }

    #[DataProvider('rejectedPasswordProvider')]
    public function testRejectedPasswordCreatesNoUser(string $password): void
    {
        $csrf = $this->fetchCsrfToken();
        $lastLogId = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) AS id FROM logs')->first()->id;

        $this->postValidRegistration($csrf, $password);

        // A CSRF or rate-limit refusal also creates no user. This log row proves that validation refused it.
        $where = "id > ? AND lognote LIKE 'join.php: Registration failed%validation error(s)'";
        $rejections = (int) $this->db->query("SELECT COUNT(*) AS cnt FROM logs WHERE {$where}", [$lastLogId])->first()->cnt;
        $this->db->query("DELETE FROM logs WHERE {$where}", [$lastLogId]);

        $this->assertSame(1, $rejections, 'Validation must reject the password');
        $this->assertSame(0, $this->countUsersWithEmail(), 'A rejected password must create no user');
    }

    public function testChecklistScriptReceivesTheServerMaximum(): void
    {
        $this->setRegistration(1);
        $maximum = (int) $this->db->query('SELECT max_pw FROM settings WHERE id = 1')->first()->max_pw;

        $result = $this->request('GET', null);

        $this->assertSame(200, $result['status']);
        $this->assertSame(
            1,
            preg_match('/"max_length":"?(\d+)"?[,}]/', $result['body'], $m),
            'The join page must send max_length to the checklist script'
        );
        $this->assertSame($maximum, (int) $m[1], 'The checklist script must get the server maximum');
    }
}
