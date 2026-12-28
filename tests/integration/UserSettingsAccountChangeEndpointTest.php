<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * #2853, #2376, #2368: the account change POST of usersc/user_settings.php,
 * which is the upstream UserSpice page plus marked custom parts.
 *
 * Each request runs in a subprocess (Redirect::to() calls exit()), and the
 * tests assert on the database and the session flash messages.
 */
#[Group('integration')]
final class UserSettingsAccountChangeEndpointTest extends IntegrationTestCase
{
    private const PAGE = 'usersc/user_settings.php';

    private const OLD_PASSWORD = 'Old-Passw0rd-xyz';

    /** Passes each character rule and the min_score of the default strength rules. */
    private const STRONG_PASSWORD = 'Str0ng!Passw0rd-xyz';

    /** Of legal length, but fails the default character rules and min_score. */
    private const WEAK_PASSWORD = 'abcdefgh';

    /** lang('VER_SUC') and lang('VER_FAIL'), which users/verify.php shows. */
    private const LINK_ACCEPTED = 'Your Email has been verified!';

    private const LINK_REFUSED = 'We were unable to verify your account.';

    /** @var array<string, int> "table.column" => value before the test */
    private array $originalSettings = [];

    private bool $insertedEmailRow = false;

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<int> Users that may own a users_session row */
    private array $sessionUserIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDatabase();

        $this->originalSettings = [];
        $this->insertedEmailRow = false;
        $this->tempFiles = [];
        $this->sessionUserIds = [];

        $this->ensureEmailRow();
        $this->changeSetting('email', 'email_act', 1);
        $this->changeSetting('us_password_strength', 'meter_active', 1);
        $this->changeSetting('us_password_strength', 'enforce_rules', 1);
        // The 16-minute case needs the default grace window.
        $this->changeSetting('settings', 'reauth_timeout', 15);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalSettings as $name => $value) {
            [$table, $column] = explode('.', $name);
            $this->db->query("UPDATE {$table} SET {$column} = ?", [$value]);
            // Report, do not assert: this runs in tearDown(), after the test result.
            if ($this->db->error()) {
                fwrite(STDERR, "NOTE: tearDown() could not restore {$name}: {$this->db->errorString()}\n");
            }
        }
        if ($this->insertedEmailRow) {
            $this->db->query('DELETE FROM email');
        }
        foreach ($this->sessionUserIds as $userId) {
            $this->db->query('DELETE FROM users_session WHERE user_id = ?', [$userId]);
        }
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    /** @return array<string, array{?int}> */
    public static function staleReauthProvider(): array
    {
        return [
            'no stamp' => [null],
            'a 16 minute old stamp' => [16],
        ];
    }

    #[DataProvider('staleReauthProvider')]
    public function testPostWithoutFreshReauthChangesNothing(?int $ageMinutes): void
    {
        $this->changeSetting('email', 'email_act', 0);
        $userId = $this->createSettingsUser();
        $changes = [
            'fname' => 'Changed',
            'lname' => 'Person',
            'email' => "changed_{$userId}@example.invalid",
            'password' => self::STRONG_PASSWORD,
            'confirm' => self::STRONG_PASSWORD,
        ];
        $before = $this->userRow($userId);

        $this->postSettings($userId, $changes, $ageMinutes === null ? [] : ['reauthAgeMinutes' => $ageMinutes]);

        $this->assertSame($before, $this->userRow($userId), 'A POST without a fresh reauth must not write');

        // The same POST works with a fresh stamp, so the refusal above is the reauth.
        $this->postSettings($userId, $changes, ['reauthAgeMinutes' => 0]);

        $after = $this->userRow($userId);
        $this->assertSame(
            ['Changed', 'Person', "changed_{$userId}@example.invalid"],
            [$after['fname'], $after['lname'], $after['email']]
        );
        $this->assertTrue(password_verify(self::STRONG_PASSWORD, (string) $after['password']));
    }

    public function testPostWithABadCsrfTokenChangesNothing(): void
    {
        $this->changeSetting('email', 'email_act', 0);
        $userId = $this->createSettingsUser();
        $changes = ['fname' => 'Changed', 'email' => "changed_{$userId}@example.invalid"]
            + $this->newPassword(self::STRONG_PASSWORD);
        $before = $this->userRow($userId);

        $this->postSettings($userId, $changes, csrfMode: 'invalid');

        $this->assertSame($before, $this->userRow($userId), 'A POST with a bad CSRF token must not write');

        // The same POST works with a valid token, so the refusal above is the token.
        $this->postSettings($userId, $changes);

        $this->assertSame('Changed', $this->userRow($userId)['fname']);
    }

    public function testEmailChangeWithEmailActAndNoFreshReauthStagesNothing(): void
    {
        // Let the send of the positive control succeed against mock-brevo.
        $this->saveBrevoTestKey();
        $userId = $this->createSettingsUser();
        $changes = ['email' => "new_{$userId}@example.invalid"];
        // The env keeps a send away from the real API.
        $env = ['US_ENVIRONMENT' => 'development', 'BREVO_API_HOST' => 'http://mock-brevo:8080/v3'];
        $before = $this->userRow($userId);

        $this->postSettings($userId, $changes, ['env' => $env]);

        $after = $this->userRow($userId);
        $this->assertSame(
            [$before['email'], $before['email_new'], $before['vericode']],
            [$after['email'], $after['email_new'], $after['vericode']]
        );

        // The same POST works with a fresh stamp, so the refusal above is the reauth.
        $this->postSettings($userId, $changes, ['reauthAgeMinutes' => 0, 'env' => $env]);

        $this->assertSame($changes['email'], $this->userRow($userId)['email_new']);
    }

    public function testCloakedPostWithoutReauthChangesThePassword(): void
    {
        $userId = $this->createSettingsUser();

        $this->postSettings($userId, $this->newPassword(self::STRONG_PASSWORD), ['cloaked' => true]);

        $this->assertTrue(password_verify(self::STRONG_PASSWORD, $this->passwordHash($userId)));
    }

    public function testPasswordChangeUsesTheUpstreamBcryptCost(): void
    {
        // Read the upstream page, so the test follows a core upgrade.
        $upstream = (string) file_get_contents(dirname(__DIR__, 2) . '/users/user_settings.php');
        $this->assertSame(
            1,
            preg_match('/PASSWORD_BCRYPT,\s*\[\s*\'cost\'\s*=>\s*(\d+)/', $upstream, $match),
            'The bcrypt cost was not found in users/user_settings.php'
        );
        $userId = $this->createSettingsUser();

        $this->postSettings($userId, $this->newPassword(self::STRONG_PASSWORD));

        $hash = $this->passwordHash($userId);
        $this->assertTrue(password_verify(self::STRONG_PASSWORD, $hash));
        $this->assertSame((int) $match[1], password_get_info($hash)['options']['cost'] ?? null);
    }

    public function testStrengthRulesOnRejectAWeakPasswordWithAnError(): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->passwordHash($userId);

        $result = $this->postSettings($userId, $this->newPassword(self::WEAK_PASSWORD));

        $this->assertSame($before, $this->passwordHash($userId));
        $this->assertStringContainsString('Your password is invalid', implode(' ', $result['flash']['error']));
    }

    public function testStrengthRulesOnStoreAStrongPassword(): void
    {
        $userId = $this->createSettingsUser();

        $result = $this->postSettings($userId, $this->newPassword(self::STRONG_PASSWORD));

        $this->assertSame([], $result['flash']['error']);
        $this->assertTrue(password_verify(self::STRONG_PASSWORD, $this->passwordHash($userId)));
    }

    /** The strength check reads the text as typed, like join.php. `&amp;` is 5 characters. */
    public function testStrengthRulesCountAnAmpersandAsOneCharacter(): void
    {
        $userId = $this->createSettingsUser();
        $this->changeSetting('us_password_strength', 'max_length', 64);
        // 64 characters, which is the maximum.
        $password = str_pad('Str0ng!&', 64, 'x');

        $result = $this->postSettings($userId, $this->newPassword($password));

        $this->assertSame([], $result['flash']['error']);
        // The stored hash is of the encoded text, which the login form verifies.
        $this->assertTrue(password_verify(htmlspecialchars($password, ENT_QUOTES, 'UTF-8'), $this->passwordHash($userId)));
    }

    /** The letters of `&amp;` are not lowercase letters that the person typed. */
    public function testStrengthRulesDoNotCountTheLettersOfAnEncodedAmpersand(): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->passwordHash($userId);

        $result = $this->postSettings($userId, $this->newPassword('STR0NG!&PASSW0RD-XYZ')); // ggignore: test password, not a credential

        $this->assertSame($before, $this->passwordHash($userId));
        $this->assertStringContainsString('Your password is invalid', implode(' ', $result['flash']['error']));
    }

    /** @return array<string, array{string}> */
    public static function disabledRuleProvider(): array
    {
        return [
            'meter_active off' => ['meter_active'],
            'enforce_rules off' => ['enforce_rules'],
        ];
    }

    #[DataProvider('disabledRuleProvider')]
    public function testStrengthRulesOffAcceptAWeakPassword(string $setting): void
    {
        $this->changeSetting('us_password_strength', $setting, 0);
        $userId = $this->createSettingsUser();

        $result = $this->postSettings($userId, $this->newPassword(self::WEAK_PASSWORD));

        $this->assertSame([], $result['flash']['error']);
        $this->assertTrue(password_verify(self::WEAK_PASSWORD, $this->passwordHash($userId)));
    }

    /**
     * The limits are 6 and 64 (#2814).
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function invalidPasswordProvider(): array
    {
        $cases = [];
        foreach (['meter_active', 'enforce_rules'] as $setting) {
            $cases["{$setting} off, too short"] = [$setting, 'abcde', 'abcde', 'min 6 char'];
            $cases["{$setting} off, too long"] = [$setting, str_repeat('a', 65), str_repeat('a', 65), 'max 64 char'];
            $cases["{$setting} off, unequal"] = [$setting, 'abcdefgh', 'abcdefgi', 'must be the same'];
        }

        return $cases;
    }

    #[DataProvider('invalidPasswordProvider')]
    public function testStrengthRulesOffStillRejectAnInvalidPassword(string $setting, string $password, string $confirm, string $error): void
    {
        $this->changeSetting('us_password_strength', $setting, 0);
        $userId = $this->createSettingsUser();
        $before = $this->passwordHash($userId);

        $result = $this->postSettings($userId, ['password' => $password, 'confirm' => $confirm]);

        $this->assertSame($before, $this->passwordHash($userId));
        $this->assertStringContainsString($error, implode(' ', $result['flash']['error']));
    }

    public function testPasswordChangeDeletesTheRememberMeSession(): void
    {
        $userId = $this->createSettingsUser();
        $otherUserId = $this->createSettingsUser();
        foreach ([$userId, $otherUserId] as $id) {
            $this->sessionUserIds[] = $id;
            $this->db->insert('users_session', ['user_id' => $id, 'hash' => bin2hex(random_bytes(32)), 'uagent' => 'test']);
            $this->assertSame(1, $this->rememberMeRows($id), 'Test setup: no users_session row');
        }

        $this->postSettings($userId, $this->newPassword(self::STRONG_PASSWORD));

        $this->assertSame(0, $this->rememberMeRows($userId));
        $this->assertSame(1, $this->rememberMeRows($otherUserId), 'Another user keeps the session');
    }

    /** @return array<string, array{string}> */
    public static function newAddressProvider(): array
    {
        return [
            'plain address' => ['new'],
            'address that HTML encoding changes' => ["o'neil"],
        ];
    }

    #[DataProvider('newAddressProvider')]
    public function testEmailOnlyChangeWithEmailActIsConfirmedByTheLink(string $localPart): void
    {
        $userId = $this->createSettingsUser();
        $oldEmail = (string) $this->userRow($userId)['email'];
        $newEmail = "{$localPart}_{$userId}@example.invalid";

        ['result' => $result, 'mail' => $mail] = $this->postSettingsAndCaptureMail($userId, ['email' => $newEmail]);

        $this->assertSame([], $result['flash']['error'], 'The send to mock-brevo must succeed');
        $this->assertStringContainsString('Email request received', implode(' ', $result['flash']['success']));
        $row = $this->userRow($userId);
        $this->assertSame($newEmail, $row['email_new']);
        $this->assertSame($oldEmail, $row['email']);

        $this->assertStringContainsString(self::LINK_ACCEPTED, $this->openConfirmationLink($mail));

        $row = $this->userRow($userId);
        $this->assertSame($newEmail, $row['email']);
        $this->assertNull($row['email_new']);
    }

    /** #2853: the password change must not replace the code in the emailed link. */
    public function testEmailAndPasswordInOneSubmitChangeBoth(): void
    {
        $userId = $this->createSettingsUser();
        $newEmail = "new_{$userId}@example.invalid";

        ['result' => $result, 'mail' => $mail] = $this->postSettingsAndCaptureMail(
            $userId,
            ['email' => $newEmail] + $this->newPassword(self::STRONG_PASSWORD)
        );

        $this->assertSame([], $result['flash']['error']);
        $this->assertSame([], $result['flash']['message'], 'The staged change is not cancelled');
        $this->assertTrue(password_verify(self::STRONG_PASSWORD, $this->passwordHash($userId)));

        $this->assertStringContainsString(self::LINK_ACCEPTED, $this->openConfirmationLink($mail));

        $row = $this->userRow($userId);
        $this->assertSame($newEmail, $row['email']);
        $this->assertNull($row['email_new']);
    }

    /** A password change cancels an email change of an earlier request. */
    public function testLaterPasswordChangeCancelsTheEarlierEmailChange(): void
    {
        $userId = $this->createSettingsUser();
        $oldEmail = (string) $this->userRow($userId)['email'];
        ['mail' => $mail] = $this->postSettingsAndCaptureMail($userId, ['email' => "new_{$userId}@example.invalid"]);
        $this->assertNotNull($this->userRow($userId)['email_new'], 'Test setup: no staged email change');

        $result = $this->postSettings($userId, $this->newPassword(self::STRONG_PASSWORD));

        $this->assertStringContainsString('email change is cancelled', implode(' ', $result['flash']['message']));
        $this->assertTrue(password_verify(self::STRONG_PASSWORD, $this->passwordHash($userId)));
        $this->assertNull($this->userRow($userId)['email_new']);

        // With email_new NULL the address cannot change. Only the page text shows that the code is dead.
        $this->assertStringContainsString(self::LINK_REFUSED, $this->openConfirmationLink($mail));

        $this->assertSame($oldEmail, $this->userRow($userId)['email'], 'The old link must not change the address');
    }

    /** The stored address has a character that HTML encoding changes. It is not an email change. */
    public function testPasswordOnlyChangeStagesNoEmailAndShowsNoCancelMessage(): void
    {
        $userId = $this->createSettingsUser();
        $email = "o'neil_{$userId}@example.invalid";
        $this->db->query('UPDATE users SET email = ? WHERE id = ?', [$email, $userId]);

        ['result' => $result, 'mail' => $mail] = $this->postSettingsAndCaptureMail(
            $userId,
            $this->newPassword(self::STRONG_PASSWORD)
        );

        $this->assertSame([], $result['flash']['error']);
        $this->assertSame([], $result['flash']['message']);
        $this->assertNull($mail, 'No confirmation email');
        $row = $this->userRow($userId);
        $this->assertSame($email, $row['email']);
        $this->assertNull($row['email_new']);
        $this->assertTrue(password_verify(self::STRONG_PASSWORD, (string) $row['password']));
    }

    /**
     * The post, and the values that profiles, users and cars must then hold.
     *
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    public static function ownerContactProvider(): array
    {
        return [
            'name' => [['fname' => 'Colin', 'lname' => 'Chapman'], ['fname' => 'Colin', 'lname' => 'Chapman']],
            'name with an apostrophe is stored raw' => [['lname' => "O'Brien"], ['lname' => "O'Brien"]],
            'location' => [
                ['city' => "L'Aquila", 'state' => 'Abruzzo', 'country' => 'Italy', 'lat' => '42.35', 'lon' => '13.4'],
                ['city' => "L'Aquila", 'state' => 'Abruzzo', 'country' => 'Italy', 'lat' => '42.35', 'lon' => '13.4'],
            ],
            'website' => [['website' => 'https://new.example.com/a'], ['website' => 'https://new.example.com/a']],
            'cleared website' => [['website' => ''], ['website' => '']],
            'cleared website and a name' => [['website' => '', 'fname' => 'Colin'], ['website' => '', 'fname' => 'Colin']],
        ];
    }

    /**
     * @param array<string, string> $changes
     * @param array<string, string> $expected
     */
    #[DataProvider('ownerContactProvider')]
    public function testOwnerContactChangeReachesTheProfileAndTheCars(array $changes, array $expected): void
    {
        $userId = $this->createSettingsUser();
        $this->db->query("UPDATE profiles SET website = 'https://old.example.com' WHERE user_id = ?", [$userId]);
        $carId = $this->createTestCar($userId, ['website' => 'https://old.example.com']);

        $result = $this->postSettings($userId, $changes);

        $this->assertSame([], $result['flash']['error']);
        // Each provider row changes a value of the one car that the user owns.
        $this->assertStringContainsString('Owner details synchronized to 1 car(s).', implode(' ', $result['flash']['success']));
        $owner = $this->ownerRow($userId);
        $car = $this->carRow($carId);
        foreach ($expected as $column => $value) {
            $this->assertEquals($value, $owner[$column], "Owner {$column}");
            $this->assertEquals($value, $car[$column], "Car {$column}");
        }
    }

    /**
     * Each name is over 25 characters, and at most 60 bytes, which is what upstream Validate counts.
     *
     * @return array<string, array{string, string}>
     */
    public static function unchangedLongNameProvider(): array
    {
        return [
            'apostrophe' => ["Bartholomew Montgomery O'Shaughnessy", "Featherstonehaugh-D'Arcy Cholmondeley"],
            'ampersand' => ['Bartholomew Montgomery & Wilhelmina', 'Featherstonehaugh & Cholmondeley-Warner'],
            'lowercase first letter' => ['bartholomew maximilian montgomery', 'featherstonehaugh-cholmondeley-warner'],
        ];
    }

    /** #2892: a post that changes only the website must not cut the stored names. */
    #[DataProvider('unchangedLongNameProvider')]
    public function testWebsiteOnlyChangeKeepsTheFullStoredNames(string $fname, string $lname): void
    {
        $userId = $this->createSettingsUser();
        $this->db->query('UPDATE users SET fname = ?, lname = ? WHERE id = ?', [$fname, $lname, $userId]);
        $carId = $this->createTestCar($userId, ['fname' => 'Before', 'lname' => 'Before']);

        $result = $this->postSettings($userId, ['website' => 'https://new.example.com/a']);

        $this->assertSame([], $result['flash']['error']);
        $owner = $this->ownerRow($userId);
        $car = $this->carRow($carId);
        // A save makes the first letter a capital.
        $expected = [ucfirst($fname), ucfirst($lname), 'https://new.example.com/a'];
        $this->assertSame($expected, [$owner['fname'], $owner['lname'], $owner['website']], 'Owner');
        $this->assertSame($expected, [$car['fname'], $car['lname'], $car['website']], 'Car');
        // A lowercase first letter is a real change, so only the other names give no name message.
        if ($fname === ucfirst($fname)) {
            $this->assertSame(['Website updated.', 'Owner details synchronized to 1 car(s).'], $result['flash']['success']);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function encodedNameProvider(): array
    {
        return [
            'apostrophe' => ['Miles', "O'Brien"],
            'ampersand' => ['Colin & Hazel', 'Chapman'],
        ];
    }

    /** HTML encoding changes these names. A save with no change must write no name. */
    #[DataProvider('encodedNameProvider')]
    public function testUnchangedNameThatHtmlEncodingChangesIsNotAChange(string $fname, string $lname): void
    {
        $userId = $this->createSettingsUser();
        $this->db->query('UPDATE users SET fname = ?, lname = ? WHERE id = ?', [$fname, $lname, $userId]);
        // A car sync would replace these values.
        $carId = $this->createTestCar($userId, ['fname' => 'Before', 'lname' => 'Before']);

        $result = $this->postSettings($userId, []);

        $this->assertSame([], $result['flash']['error']);
        $this->assertSame([], $result['flash']['success']);
        $car = $this->carRow($carId);
        $this->assertSame(['Before', 'Before'], [$car['fname'], $car['lname']], 'No car sync');
        $logs = $this->db->query(
            "SELECT id FROM logs WHERE user_id = ? AND (lognote LIKE 'Changed fname%' OR lognote LIKE 'Changed lname%')",
            [$userId]
        );
        $this->assertSame(0, $logs->count(), 'No name change in the log');
    }

    /** The location picker leaves its fields empty when it cannot show the stored location. */
    public function testEmptyLocationFieldsKeepTheStoredLocation(): void
    {
        $userId = $this->createSettingsUser();
        $this->db->query("UPDATE profiles SET city = 'Hethel', state = 'Norfolk', country = 'UK' WHERE user_id = ?", [$userId]);

        $result = $this->postSettings($userId, ['fname' => 'Colin', 'city' => '', 'state' => '', 'country' => '', 'lat' => '', 'lon' => '']);

        $this->assertSame([], $result['flash']['error']);
        $owner = $this->ownerRow($userId);
        $this->assertSame(['Colin', 'Hethel', 'Norfolk', 'UK'], [$owner['fname'], $owner['city'], $owner['state'], $owner['country']]);
    }

    /** A website is shown as a link to other members, so only http and https are allowed. */
    public function testWebsiteWithAnotherSchemeIsRejected(): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->ownerRow($userId)['website'];
        $carId = $this->createTestCar($userId, ['fname' => 'Before']);

        $result = $this->postSettings($userId, ['website' => 'javascript://example.com/%0aalert(1)', 'fname' => 'Colin']);

        $this->assertStringContainsString('must use http:// or https://', implode(' ', $result['flash']['error']));
        $this->assertSame($before, $this->ownerRow($userId)['website']);
        $this->assertSame('Colin', $this->carRow($carId)['fname'], 'The other changes must still reach the cars');
    }

    public function testDirectEmailChangeReachesTheCarsAndRecordsTheAddress(): void
    {
        $this->changeSetting('email', 'email_act', 0);
        $userId = $this->createSettingsUser();
        $carId = $this->createTestCar($userId, ['email' => 'before@example.invalid']);
        $this->db->query("UPDATE profiles SET email_address_seen = 'before@example.invalid', email_address_since = '2020-01-01 00:00:00' WHERE user_id = ?", [$userId]);
        $newEmail = "o'neil_{$userId}@example.invalid";

        $result = $this->postSettings($userId, ['email' => $newEmail]);

        $this->assertSame([], $result['flash']['error']);
        $owner = $this->ownerRow($userId);
        $this->assertSame($newEmail, $owner['email']);
        $this->assertSame($newEmail, $this->carRow($carId)['email']);
        $this->assertSame($newEmail, $owner['email_address_seen']);
        $this->assertGreaterThan('2020-01-01 00:00:00', (string) $owner['email_address_since']);
    }

    public function testStagedEmailChangeKeepsTheOldAddressOnTheCars(): void
    {
        $this->saveBrevoTestKey();
        $userId = $this->createSettingsUser();
        $oldEmail = (string) $this->userRow($userId)['email'];
        $carId = $this->createTestCar($userId, ['email' => $oldEmail]);

        // The name change makes the car sync run.
        $this->postSettings($userId, ['email' => "new_{$userId}@example.invalid", 'fname' => 'Colin'], [
            'reauthAgeMinutes' => 0,
            'env' => ['US_ENVIRONMENT' => 'development', 'BREVO_API_HOST' => 'http://mock-brevo:8080/v3'],
        ]);

        $this->assertSame("new_{$userId}@example.invalid", $this->userRow($userId)['email_new']);
        $car = $this->carRow($carId);
        $this->assertSame(['Colin', $oldEmail], [$car['fname'], $car['email']]);
    }

    /** @return array<string, array{string}> */
    public static function unreadablePasswordProvider(): array
    {
        return [
            'not valid UTF-8' => ["abcdefgh\xB1\x31"],
            'spaces only' => ['        '],
        ];
    }

    /** Input::get() returns '' for these, so upstream would store the hash of an empty password. */
    #[DataProvider('unreadablePasswordProvider')]
    public function testUnreadablePasswordIsRejectedWithTheStrengthRulesOff(string $password): void
    {
        $this->changeSetting('us_password_strength', 'enforce_rules', 0);
        $userId = $this->createSettingsUser();
        $before = $this->passwordHash($userId);

        $result = $this->postSettings($userId, $this->newPassword($password));

        $this->assertStringContainsString('Your password is invalid', implode(' ', $result['flash']['error']));
        $this->assertSame($before, $this->passwordHash($userId));
    }

    /** A user with no profiles row is corrupt data. The page must stop before it writes. */
    public function testMissingProfileRowStopsThePageBeforeAnyWrite(): void
    {
        $userId = $this->createSettingsUser();
        $this->db->query('DELETE FROM profiles WHERE user_id = ?', [$userId]);
        $before = $this->userRow($userId);

        $result = $this->postSettings($userId, ['fname' => 'Colin']);

        $this->assertStringContainsString('An error occurred loading your account.', $result['raw']);
        $this->assertSame($before, $this->userRow($userId));
    }

    /** The limit is 60 characters (#2892). The page must reject a longer name, not cut it. */
    public function testNameOver60CharactersIsRejectedAndThePasswordStillChanges(): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->ownerRow($userId)['fname'];
        $carId = $this->createTestCar($userId, ['fname' => 'Before']);
        $hash = $this->passwordHash($userId);

        $result = $this->postSettings($userId, ['fname' => str_repeat('a', 61)] + $this->newPassword('Str0ng!Passw0rd#2853'));

        $this->assertStringContainsString('must be 60 characters or less', implode(' ', $result['flash']['error']));
        $this->assertSame($before, $this->ownerRow($userId)['fname']);
        $this->assertSame('Before', $this->carRow($carId)['fname']);
        $this->assertNotSame($hash, $this->passwordHash($userId));
    }

    /** Only the filtered text is empty here, so the stored website must stay. */
    public function testWebsiteWithNoUrlCharacterIsRejectedAndNotRemoved(): void
    {
        $userId = $this->createSettingsUser();
        $this->db->query("UPDATE profiles SET website = 'https://old.example.com' WHERE user_id = ?", [$userId]);

        $result = $this->postSettings($userId, ['website' => 'сайт']);

        $this->assertNotSame([], $result['flash']['error']);
        $this->assertSame('https://old.example.com', $this->ownerRow($userId)['website']);
    }

    /** Upstream saved the name before Owner rejected the latitude, so "not saved" would be false. */
    public function testRejectedOwnerWriteAfterANameChangeDoesNotSayNothingWasSaved(): void
    {
        $userId = $this->createSettingsUser();

        $result = $this->postSettings($userId, ['fname' => 'Colin', 'city' => 'Hethel', 'state' => 'Norfolk', 'country' => 'UK', 'lat' => '91', 'lon' => '0']);

        $this->assertStringContainsString('may not be saved or copied to your cars', implode(' ', $result['flash']['error']));
    }

    /** #1954: a car that cannot be written is reported, and no success line counts it. */
    public function testPartialCarSyncNamesTheShortfall(): void
    {
        $userId = $this->createSettingsUser();
        $this->createTestCar($userId);
        $failingCarId = $this->createTestCar($userId);
        $trigger = 'trg_2853_sync_fail_' . $failingCarId;
        $this->db->query("CREATE TRIGGER {$trigger} BEFORE INSERT ON cars_hist FOR EACH ROW "
            . "BEGIN IF NEW.car_id = {$failingCarId} AND NEW.operation = 'OWNER_SYNC' THEN "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated sync failure'; END IF; END");

        try {
            $result = $this->postSettings($userId, ['fname' => 'Colin']);
        } finally {
            $this->db->query("DROP TRIGGER IF EXISTS {$trigger}");
        }

        $this->assertStringContainsString('synchronized to only 1 of 2 car(s)', implode(' ', $result['flash']['error']));
        $this->assertStringNotContainsString('synchronized to 1 car', implode(' ', $result['flash']['success']));
    }

    /** The page has no username field. A forged or absent one must do nothing, also when username changes are on. */
    public function testUsernameIsNeverChangedWithUsernameChangesOn(): void
    {
        $this->changeSetting('settings', 'change_un', 1);
        $userId = $this->createSettingsUser();
        $before = $this->userRow($userId)['username'];

        $result = $this->postSettings($userId, ['username' => '', 'fname' => 'Colin']);
        $this->postSettings($userId, ['username' => "forged_{$userId}"]);

        $this->assertSame([], $result['flash']['error']);
        $this->assertSame($before, $this->userRow($userId)['username']);
    }

    /** #2891: a link must not be able to set the location of the person who saves. */
    public function testLocationInTheQueryStringIsNotSaved(): void
    {
        $userId = $this->createSettingsUser();
        $before = $this->db->query('SELECT city, state, country FROM profiles WHERE user_id = ?', [$userId])->first();
        $row = $this->userRow($userId);
        $post = [
            'username' => (string) $row['username'],
            'fname' => (string) $row['fname'],
            'lname' => (string) $row['lname'],
            'email' => (string) $row['email'],
            'password' => '',
            'confirm' => '',
            // Positive control: the same code that reads the location saves the website.
            'website' => 'https://new.example.com/a',
        ];
        $query = ['city' => 'Hethel', 'state' => 'Norfolk', 'country' => 'England'];

        $result = $this->invokeEndpoint(self::PAGE, $post, $userId, 'valid', $query, options: ['reauthAgeMinutes' => 0, 'language' => true]);

        $this->assertSame(0, $result['exitCode'], $result['raw']);
        $this->assertSame([], $result['flash']['error']);
        $this->assertSame('https://new.example.com/a', $this->ownerRow($userId)['website']);
        $this->assertEquals($before, $this->db->query('SELECT city, state, country FROM profiles WHERE user_id = ?', [$userId])->first());
    }

    /** #2891: account-location-picker.js reads the stored location from this attribute. */
    public function testSettingsPageGivesTheLocationPickerTheStoredLocation(): void
    {
        $userId = $this->createSettingsUser();
        // Characters that can end the attribute or open a tag if the page does not escape them.
        $city = 'L\'Aquila "Old" <Town>';
        $this->db->query(
            "UPDATE profiles SET city = ?, state = 'Abruzzo', country = 'Italy', lat = 0, lon = 13.4 WHERE user_id = ?",
            [$city, $userId]
        );
        $this->assertFalse($this->db->error(), $this->db->errorString());

        $result = $this->invokeEndpoint(self::PAGE, [], $userId, 'omit', method: 'GET', options: ['reauthAgeMinutes' => 0, 'language' => true]);

        $this->assertSame(0, $result['exitCode'], $result['raw']);
        // Not assertNoPhpErrorText(): the page footer has "TypeError" in a comment.
        $this->assertStringNotContainsString('PHP Warning:', $result['raw']);
        $this->assertStringNotContainsString('Fatal error', $result['raw']);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($result['raw']);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $container = $document->getElementById('location-picker-settings');
        $this->assertNotNull($container, 'The page has no location picker container');
        $data = json_decode($container->getAttribute('data-picker'), true);
        $this->assertIsArray($data, 'data-picker is not a complete JSON object');

        $this->assertNotEmpty($data['csrfToken']);
        $this->assertStringStartsWith('/', $data['urlRoot']);
        $this->assertStringEndsWith('/', $data['urlRoot']);
        $this->assertSame([$city, 'Abruzzo', 'Italy'], [$data['city'], $data['state'], $data['country']]);
        // Strings: the script reads the number 0 as no coordinate.
        $this->assertSame(['0', '13.4'], [$data['lat'], $data['lon']]);

        $sources = [];
        foreach ($document->getElementsByTagName('script') as $script) {
            $sources[] = $script->getAttribute('src');
        }
        $this->assertContains(
            $data['urlRoot'] . 'app/assets/js/account-location-picker.min.js?v=' . ASSET_VERSION,
            $sources
        );
    }

    /** The test schema can lack the `email` row that the page reads email_act from. */
    private function ensureEmailRow(): void
    {
        if ($this->db->query('SELECT id FROM email')->count() > 0) {
            return;
        }

        $fields = [];
        foreach ($this->db->query('SHOW COLUMNS FROM email')->results(true) as $column) {
            if ($column['Field'] !== 'id' && $column['Null'] === 'NO' && $column['Default'] === null) {
                $fields[$column['Field']] = str_contains($column['Type'], 'int') ? 0 : '';
            }
        }
        $this->db->insert('email', $fields);
        $this->assertFalse($this->db->error(), $this->db->errorString());
        $this->insertedEmailRow = true;
    }

    /** $table and $column are fixed literals from this class. Each table has one row. */
    private function changeSetting(string $table, string $column, int $value): void
    {
        $name = "{$table}.{$column}";
        if (!array_key_exists($name, $this->originalSettings)) {
            $row = $this->db->query("SELECT {$column} AS v FROM {$table}")->first();
            $this->assertIsObject($row, "{$table} has no row. Run: composer migrate");
            $this->originalSettings[$name] = (int) $row->v;
        }
        $this->db->query("UPDATE {$table} SET {$column} = ?", [$value]);
        $this->assertFalse($this->db->error(), $this->db->errorString());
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

    /** @return array{password: string, confirm: string} */
    private function newPassword(string $password): array
    {
        return ['password' => $password, 'confirm' => $password];
    }

    /**
     * Post every field that the page reads, with the stored value for each one
     * that $changes does not name.
     *
     * @param array<string, string> $changes
     * @param array{reauthAgeMinutes?: int, cloaked?: bool, env?: array<string, string>, preload?: string} $options
     * @param string $csrfMode See invokeEndpoint()
     * @return array{exitCode: int, raw: string, flash: array{error: list<string>, success: list<string>, message: list<string>}}
     */
    private function postSettings(int $userId, array $changes, array $options = ['reauthAgeMinutes' => 0], string $csrfMode = 'valid'): array
    {
        $row = $this->userRow($userId);
        $post = $changes + [
            'username' => (string) $row['username'],
            'fname' => (string) $row['fname'],
            'lname' => (string) $row['lname'],
            'email' => (string) $row['email'],
            'password' => '',
            'confirm' => '',
        ];

        $result = $this->invokeEndpoint(self::PAGE, $post, $userId, $csrfMode, options: $options + ['language' => true]);

        $this->assertSame(0, $result['exitCode'], $result['raw']);
        $this->assertNoPhpErrorText($result['raw']);

        return $result;
    }

    /**
     * Post the page with a send that works, and return the options of the
     * confirmation email that it built. `mail` is null when it built none.
     *
     * @param array<string, string> $changes
     * @return array{result: array{exitCode: int, raw: string, flash: array{error: list<string>, success: list<string>, message: list<string>}}, mail: array<string, mixed>|null}
     */
    private function postSettingsAndCaptureMail(int $userId, array $changes): array
    {
        // The send must succeed against mock-brevo, or the page reports an error.
        $this->saveBrevoTestKey();
        $capture = $this->tempFile();
        $preload = $this->tempFile();
        // UserSpice defines email_body() only when it is absent. This one records the emailed code.
        file_put_contents($preload, sprintf(
            '<?php function email_body(string $template, array $options = [], bool $security_override = false): string '
            . '{ file_put_contents(%s, json_encode($options)); return "Verification test body"; }',
            var_export($capture, true)
        ));

        $result = $this->postSettings($userId, $changes, [
            'reauthAgeMinutes' => 0,
            'preload' => $preload,
            'env' => ['US_ENVIRONMENT' => 'development', 'BREVO_API_HOST' => 'http://mock-brevo:8080/v3'],
        ]);
        $mail = json_decode((string) file_get_contents($capture), true);

        return ['result' => $result, 'mail' => is_array($mail) ? $mail : null];
    }

    /**
     * Open the link of _email_template_verify_new.php, signed out, and return the page.
     *
     * @param array<string, mixed>|null $mail From postSettingsAndCaptureMail()
     */
    private function openConfirmationLink(?array $mail): string
    {
        $this->assertNotNull($mail, 'The page did not build the confirmation email');
        $result = $this->invokeEndpoint('users/verify.php', [], null, 'omit', [
            'new' => '1',
            // The page encodes the address for the link, so decode it as a web server does.
            'email' => rawurldecode((string) $mail['email']),
            'vericode' => (string) $mail['vericode'],
            'user_id' => (string) $mail['user_id'],
        ], 'GET', options: ['language' => true]);

        $this->assertSame(0, $result['exitCode'], $result['raw']);
        // Not assertNoPhpErrorText(): the page footer has "TypeError" in a comment.
        $this->assertStringNotContainsString('PHP Warning:', $result['raw']);

        return $result['raw'];
    }

    /** @return array<string, mixed> */
    private function userRow(int $userId): array
    {
        $row = $this->db->query('SELECT * FROM users WHERE id = ?', [$userId])->first();
        $this->assertIsObject($row, "Test setup: no users row {$userId}");

        return (array) $row;
    }

    /** @return array<string, mixed> The profile row, with the name and email of the user */
    private function ownerRow(int $userId): array
    {
        $row = $this->db->query(
            'SELECT p.*, u.fname, u.lname, u.email FROM profiles p JOIN users u ON u.id = p.user_id WHERE p.user_id = ?',
            [$userId]
        )->first();
        $this->assertIsObject($row, "Test setup: no profiles row for user {$userId}");

        return (array) $row;
    }

    /** @return array<string, mixed> */
    private function carRow(int $carId): array
    {
        $row = $this->db->query('SELECT * FROM cars WHERE id = ?', [$carId])->first();
        $this->assertIsObject($row, "Test setup: no cars row {$carId}");

        return (array) $row;
    }

    private function passwordHash(int $userId): string
    {
        return (string) $this->userRow($userId)['password'];
    }

    private function rememberMeRows(int $userId): int
    {
        return (int) $this->db->query('SELECT COUNT(*) AS c FROM users_session WHERE user_id = ?', [$userId])->first()->c;
    }

    private function tempFile(): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'user-settings-');
        $this->tempFiles[] = $file;

        return $file;
    }
}
