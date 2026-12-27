<?php

declare(strict_types=1);

namespace Tests\Unit\Classes;

use ElanRegistry\AccountContactSaver;
use ElanRegistry\LogCategories;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDatabase;

/**
 * Unit tests for {@see AccountContactSaver}, the owner contact save rules of
 * the account settings page.
 *
 * The saver runs against a real Owner. Only the database is a double, so each
 * test reads what reached the users, profiles, and cars tables.
 */
#[Group('unit')]
#[Group('owner-account')]
final class AccountContactSaverTest extends TestCase
{
    private const OWNER_ID = 42;
    private const PROFILE_ID = 9;

    private const PARTIAL_SAVE =
        'Some of your changes may not be saved or copied to your cars. Check your details and contact support.';
    private const TEXT_ONLY_LOCATION =
        'Location text updated. Use the location picker to add coordinates for map display.';
    private const SCHEME_ERROR = 'Website URL must use http:// or https:// (e.g. https://example.com)';
    private const URL_ERROR = 'Website URL must start with http:// or https:// (e.g. https://example.com)';

    protected function setUp(): void
    {
        $GLOBALS['mockLang'] = [
            'GEN_FNAME' => 'First Name',
            'GEN_LNAME' => 'Last Name',
            'GEN_REQ'   => 'required',
            'GEN_MAX'   => 'max',
            'GEN_CHAR'  => 'char',
        ];
        $GLOBALS['mockLogEntries'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['mockLang'], $GLOBALS['mockLogEntries']);
    }

    // -------------------------------------------------------------------
    // Name length
    // -------------------------------------------------------------------

    public function testNameErrorsSixtyMultibyteCharactersReturnsNoError(): void
    {
        $name = str_repeat('é', 60);

        $this->assertSame([], AccountContactSaver::nameErrors($this->sessionUser(), $name, $name));
    }

    /** @return array<string, array{0: string|null, 1: string|null, 2: array<string, string>}> */
    public static function nameLengthProvider(): array
    {
        $long = str_repeat('é', 61);
        $first = 'First Name must be 60 characters or less.';
        $last = 'Last Name must be 60 characters or less.';

        return [
            'first name over the limit' => [$long, 'Smith', ['fname' => $first]],
            'last name over the limit'  => ['Mary', $long, ['lname' => $last]],
            'both over the limit'       => [$long, $long, ['fname' => $first, 'lname' => $last]],
            'absent names'              => [null, null, []],
        ];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('nameLengthProvider')]
    public function testNameErrorsSubmittedNamesReturnsErrorsByField(?string $fname, ?string $lname, array $expected): void
    {
        $this->assertSame($expected, AccountContactSaver::nameErrors($this->sessionUser(), $fname, $lname));
    }

    public function testNameErrorsUnchangedLongStoredNameReturnsNoError(): void
    {
        $long = str_repeat('a', 70);
        $user = $this->sessionUser(['fname' => $long, 'lname' => $long]);

        $this->assertSame([], AccountContactSaver::nameErrors($user, $long, $long));
    }

    // -------------------------------------------------------------------
    // Names and email that upstream changed
    // -------------------------------------------------------------------

    public function testSaveNameStoredEncodedByUpstreamWritesTheRawText(): void
    {
        $db = $this->database(stored: ['lname' => 'O&#039;Brien']);

        $this->save($db, ['lname' => "O'Brien"]);

        $this->assertSame([['users', self::OWNER_ID, ['lname' => "O'Brien"]]], $db->updates);
    }

    public function testSaveChangedNamesAndEmailWritesTrimmedCapitalizedNamesAndTheEmail(): void
    {
        $db = $this->database(stored: ['fname' => 'x', 'lname' => 'x', 'email' => 'new@example.com']);

        $this->save($db, ['fname' => '  jane ', 'lname' => ' doe ', 'email' => ' new@example.com ']);

        $this->assertSame(
            [['users', self::OWNER_ID, ['fname' => 'Jane', 'lname' => 'Doe', 'email' => 'new@example.com']]],
            $db->updates
        );
    }

    /**
     * A staged email change leaves users.email as it was. The submitted
     * address is not confirmed, so it must not reach users or cars.
     */
    public function testSaveStagedEmailChangeWritesNothing(): void
    {
        $db = $this->database();

        $this->save($db, ['fname' => 'jane', 'email' => 'unconfirmed@example.com']);

        $this->assertSame([], $db->updates);
        $this->assertSame([], $db->carWrites);
    }

    // -------------------------------------------------------------------
    // Location
    // -------------------------------------------------------------------

    /** @return array<string, array{0: array<string, string|null>}> */
    public static function noLocationChangeProvider(): array
    {
        return [
            'empty city and country keep the stored value' => [['city' => '', 'state' => 'Ohio', 'country' => '']],
            'blank city and country keep the stored value' => [['city' => '  ', 'state' => '', 'country' => '  ']],
            'unchanged location' => [['city' => 'Portland', 'state' => 'Oregon', 'country' => 'United States']],
            'unchanged after trim' => [['city' => ' Portland ', 'state' => 'Oregon ', 'country' => ' United States']],
            'all fields absent' => [[]],
        ];
    }

    /** @param array<string, string|null> $input */
    #[DataProvider('noLocationChangeProvider')]
    public function testSaveNoNewLocationWritesNothing(array $input): void
    {
        $db = $this->database();

        $result = $this->save($db, $input);

        $this->assertSame(['successes' => [], 'errors' => []], $result);
        $this->assertSame([], $db->updates);
        $this->assertSame([], $db->carWrites);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function oneLocationPartProvider(): array
    {
        return [
            'city only' => ['city', 'Salem'],
            'state only' => ['state', 'Washington'],
            'country only' => ['country', 'Canada'],
        ];
    }

    #[DataProvider('oneLocationPartProvider')]
    public function testSaveOneChangedLocationPartWritesTheLocation(string $part, string $value): void
    {
        $db = $this->database();
        $location = array_merge(
            ['city' => 'Portland', 'state' => 'Oregon', 'country' => 'United States'],
            [$part => $value]
        );

        $this->save($db, $location);

        $this->assertSame($location, $this->profileWrite($db));
    }

    /** @return array<string, array{0: array<string, string|null>, 1: list<string>}> */
    public static function invalidLocationProvider(): array
    {
        $ok = ['city' => 'Salem', 'state' => 'Oregon', 'country' => 'United States'];
        // 51 characters, 102 bytes: the limit counts bytes.
        $multibyte = str_repeat('é', 51);

        return [
            'empty state' => [['state' => ''] + $ok, ['State required']],
            'absent state' => [['state' => null] + $ok, ['State required']],
            'absent city (an array value reads as absent)' => [['city' => null] + $ok, ['City required']],
            'country only' => [
                ['city' => '', 'state' => '', 'country' => 'Canada'],
                ['City required', 'State required'],
            ],
            'city of 101 bytes' => [['city' => str_repeat('a', 101)] + $ok, ['City max 100 char required']],
            'state over in bytes only' => [['state' => $multibyte] + $ok, ['State max 100 char required']],
            'country over with its spaces' => [
                ['country' => ' ' . str_repeat('a', 99) . ' '] + $ok,
                ['Country max 100 char required'],
            ],
        ];
    }

    /**
     * @param array<string, string|null> $input
     * @param list<string>               $errors
     */
    #[DataProvider('invalidLocationProvider')]
    public function testSaveInvalidLocationReturnsErrorsAndWritesNothing(array $input, array $errors): void
    {
        $db = $this->database();

        $result = $this->save($db, $input);

        $this->assertSame(['successes' => [], 'errors' => $errors], $result);
        $this->assertSame([], $db->updates);
    }

    public function testSaveLocationOfOneHundredBytesIsWritten(): void
    {
        $db = $this->database();
        $city = str_repeat('A', 100);

        $result = $this->save($db, ['city' => $city, 'state' => 'Oregon', 'country' => 'United States']);

        $this->assertSame([], $result['errors']);
        $this->assertSame($city, $this->profileWrite($db)['city']);
    }

    public function testSaveLocationWithCoordinatesWritesTrimmedCapitalizedValues(): void
    {
        $db = $this->database();

        $result = $this->save($db, [
            'city' => ' salem ',
            'state' => ' oregon ',
            'country' => ' canada ',
            'lat' => ' 44.5 ',
            'lon' => ' -123 ',
        ]);

        $this->assertSame(
            ['city' => 'Salem', 'state' => 'Oregon', 'country' => 'Canada', 'lat' => 44.5, 'lon' => -123.0],
            $this->profileWrite($db)
        );
        $this->assertSame(
            ['successes' => ['Location updated successfully.', 'Owner details synchronized to 2 car(s).'], 'errors' => []],
            $result
        );
    }

    /** @return array<string, array{0: string|null, 1: string|null}> */
    public static function missingCoordinatesProvider(): array
    {
        return [
            'both absent' => [null, null],
            'only latitude' => ['44.5', ''],
            'only longitude' => ['', '-123'],
            'blank latitude' => ['  ', '-123'],
            'blank longitude' => ['44.5', '  '],
        ];
    }

    #[DataProvider('missingCoordinatesProvider')]
    public function testSaveLocationWithoutBothCoordinatesWritesTextOnly(?string $lat, ?string $lon): void
    {
        $db = $this->database();

        $result = $this->save($db, [
            'city' => 'Salem', 'state' => 'Oregon', 'country' => 'United States', 'lat' => $lat, 'lon' => $lon,
        ]);

        $this->assertSame(['city' => 'Salem', 'state' => 'Oregon', 'country' => 'United States'], $this->profileWrite($db));
        $this->assertSame(
            [self::TEXT_ONLY_LOCATION, 'Owner details synchronized to 2 car(s).'],
            $result['successes']
        );
    }

    public function testSaveProfileWithNullColumnsWritesTheNewLocation(): void
    {
        $db = $this->database();
        $profile = $this->profile(['city' => null, 'state' => null, 'country' => null, 'website' => null]);

        $result = $this->save($db, ['city' => 'Salem', 'state' => 'Oregon', 'country' => 'Canada'], $profile);

        $this->assertSame(['city' => 'Salem', 'state' => 'Oregon', 'country' => 'Canada'], $this->profileWrite($db));
        $this->assertSame([], $result['errors']);
    }

    public function testSaveProfileWithNullColumnsAndEmptyInputWritesNothing(): void
    {
        $db = $this->database();
        $profile = $this->profile(['city' => null, 'state' => null, 'country' => null, 'website' => null]);

        $result = $this->save($db, ['city' => '', 'state' => '', 'country' => '', 'website' => ''], $profile);

        $this->assertSame(['successes' => [], 'errors' => []], $result);
        $this->assertSame([], $db->updates);
    }

    // -------------------------------------------------------------------
    // Website
    // -------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function validWebsiteProvider(): array
    {
        $hundred = 'https://example.com/' . str_repeat('a', 80);

        return [
            'https URL' => ['https://new.example.com', 'https://new.example.com'],
            'upper-case scheme' => ['HTTP://new.example.com', 'HTTP://new.example.com'],
            'illegal characters removed' => [' https://exa mple.com/<é>x ', 'https://example.com/x'],
            '100 characters' => [$hundred, $hundred],
        ];
    }

    #[DataProvider('validWebsiteProvider')]
    public function testSaveValidWebsiteWritesTheFilteredUrl(string $input, string $written): void
    {
        $db = $this->database();

        $result = $this->save($db, ['website' => $input]);

        $this->assertSame(['website' => $written], $this->profileWrite($db));
        $this->assertSame(
            ['successes' => ['Website updated.', 'Owner details synchronized to 2 car(s).'], 'errors' => []],
            $result
        );
    }

    /** @return array<string, array{0: string, 1: string, 2: string|null}> */
    public static function rejectedWebsiteProvider(): array
    {
        $validation = LogCategories::LOG_CATEGORY_VALIDATION_ERROR;
        $security = LogCategories::LOG_CATEGORY_SECURITY;

        return [
            '101 characters' => [
                'https://example.com/' . str_repeat('a', 81),
                'Website URL must be 100 characters or less.',
                null,
            ],
            'not a URL' => ['my website', self::URL_ERROR, $validation],
            'non-Latin text' => ['пример', self::URL_ERROR, $validation],
            'javascript scheme' => ['javascript://example.com/%0Aalert(1)', self::SCHEME_ERROR, $security],
            'ftp scheme' => ['ftp://example.com', self::SCHEME_ERROR, $security],
        ];
    }

    #[DataProvider('rejectedWebsiteProvider')]
    public function testSaveRejectedWebsiteReturnsErrorAndWritesNothing(string $input, string $error, ?string $category): void
    {
        $db = $this->database();

        $result = $this->save($db, ['website' => $input]);

        $this->assertSame(['successes' => [], 'errors' => [$error]], $result);
        $this->assertSame([], $db->updates);
        $this->assertSame($category === null ? [] : [$category], array_column($GLOBALS['mockLogEntries'], 'category'));
    }

    /** @return array<string, array{0: string}> */
    public static function emptyWebsiteProvider(): array
    {
        return ['empty' => [''], 'spaces' => ['   ']];
    }

    #[DataProvider('emptyWebsiteProvider')]
    public function testSaveEmptyWebsiteClearsItAndSyncsTheCars(string $input): void
    {
        $db = $this->database();

        $result = $this->save($db, ['website' => $input]);

        $this->assertSame([['profiles', self::PROFILE_ID, ['website' => '']]], $db->updates);
        $this->assertSame([1, 2], $db->carWrites);
        $this->assertSame(
            ['successes' => ['Website removed.', 'Owner details synchronized to 2 car(s).'], 'errors' => []],
            $result
        );
        $this->assertContains(LogCategories::LOG_CATEGORY_USER, array_column($GLOBALS['mockLogEntries'], 'category'));
    }

    /** @return array<string, array{0: string|null}> */
    public static function unchangedWebsiteProvider(): array
    {
        return ['absent' => [null], 'same as stored' => ['https://example.com'], 'same after trim' => [' https://example.com ']];
    }

    #[DataProvider('unchangedWebsiteProvider')]
    public function testSaveAbsentOrUnchangedWebsiteKeepsIt(?string $input): void
    {
        $db = $this->database();

        $result = $this->save($db, ['website' => $input]);

        $this->assertSame(['successes' => [], 'errors' => []], $result);
        $this->assertSame([], $db->updates);
    }

    public function testSaveFailedWebsiteClearReturnsErrorAndDoesNotSync(): void
    {
        $db = $this->database(failClear: true);

        $result = $this->save($db, ['website' => '']);

        $this->assertSame(
            ['successes' => [], 'errors' => ['Failed to remove website. Please try again.']],
            $result
        );
        $this->assertSame([], $db->carWrites);
        $this->assertSame(
            [LogCategories::LOG_CATEGORY_DATABASE_ERROR],
            array_column($GLOBALS['mockLogEntries'], 'category')
        );
    }

    public function testSaveFailedOwnerWriteDoesNotClearTheWebsite(): void
    {
        $db = $this->database(failProfileWrite: true);

        $result = $this->save($db, [
            'city' => 'Salem', 'state' => 'Oregon', 'country' => 'Canada', 'website' => '',
        ]);

        $this->assertSame([], $result['successes']);
        $this->assertNotContains(['profiles', self::PROFILE_ID, ['website' => '']], $db->updates);
    }

    public function testSaveLocationAndWebsiteClearReportsBothAndOneSyncLine(): void
    {
        $db = $this->database();

        $result = $this->save($db, [
            'city' => 'Salem', 'state' => 'Oregon', 'country' => 'Canada', 'website' => '',
        ]);

        $this->assertSame(
            [self::TEXT_ONLY_LOCATION, 'Website removed.', 'Owner details synchronized to 2 car(s).'],
            $result['successes']
        );
    }

    public function testSaveInvalidLocationAndWebsiteReturnsLocationErrorFirstAndStillWritesTheName(): void
    {
        $db = $this->database(stored: ['fname' => 'x']);

        $result = $this->save($db, ['fname' => 'jane', 'city' => 'Salem', 'website' => 'ftp://example.com']);

        $this->assertSame(['State required', 'Country required', self::SCHEME_ERROR], $result['errors']);
        $this->assertSame([['users', self::OWNER_ID, ['fname' => 'Jane']]], $db->updates);
    }

    // -------------------------------------------------------------------
    // Car sync messages
    // -------------------------------------------------------------------

    /**
     * @return array<string, array{0: int, 1: list<int>, 2: list<int>, 3: list<string>, 4: list<string>}>
     *         car count, failing cars, cars that left the owner, successes after the field message, errors
     */
    public static function syncOutcomeProvider(): array
    {
        return [
            'all cars' => [2, [], [], ['Owner details synchronized to 2 car(s).'], []],
            'no cars' => [0, [], [], [], []],
            'one car failed' => [
                2, [2], [], [],
                ['Owner details saved, but synchronized to only 1 of 2 car(s). Car 2 could not be updated. '
                    . 'Please contact support.'],
            ],
            'one failed and one skipped' => [
                3, [2], [3], [],
                ['Owner details saved, but synchronized to only 1 of 3 car(s). Car 2 could not be updated. '
                    . 'Car 3 no longer owned; not updated. Please contact support.'],
            ],
            'one car skipped' => [2, [], [2], ['Owner details synchronized to 1 car(s).'], []],
            'only car skipped' => [1, [], [1], [], []],
        ];
    }

    /**
     * @param list<int>    $failing
     * @param list<int>    $gone
     * @param list<string> $syncSuccesses
     * @param list<string> $errors
     */
    #[DataProvider('syncOutcomeProvider')]
    public function testSaveCarSyncOutcomeReportsMessages(
        int $cars,
        array $failing,
        array $gone,
        array $syncSuccesses,
        array $errors
    ): void {
        $db = $this->database(cars: $cars, failHistoryFor: $failing, goneCars: $gone);

        $result = $this->save($db, ['website' => 'https://new.example.com']);

        $this->assertSame(
            ['successes' => array_merge(['Website updated.'], $syncSuccesses), 'errors' => $errors],
            $result
        );
    }

    // -------------------------------------------------------------------
    // Rejected writes and database failures
    // -------------------------------------------------------------------

    public function testSaveRejectedWriteWithoutNameOrEmailReturnsTheOwnerMessage(): void
    {
        $db = $this->database(failProfileWrite: true);

        $result = $this->save($db, ['website' => 'https://new.example.com']);

        $this->assertSame(
            ['successes' => [], 'errors' => ['Failed to update owner profile. Please try again.']],
            $result
        );
        $this->assertStringContainsString('owner profile update failed', $this->lastLog()['message']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function upstreamSavedFieldProvider(): array
    {
        return [
            'first name' => ['fname', 'Jane'],
            'last name' => ['lname', 'Doe'],
            'email' => ['email', 'new@example.com'],
        ];
    }

    #[DataProvider('upstreamSavedFieldProvider')]
    public function testSaveRejectedWriteAfterUpstreamSavedAFieldReturnsPartlySavedMessage(string $field, string $value): void
    {
        $db = $this->database(stored: [$field => $value], failProfileWrite: true);

        $result = $this->save($db, [$field => $value, 'website' => 'https://new.example.com']);

        $this->assertSame(['successes' => [], 'errors' => [self::PARTIAL_SAVE]], $result);
    }

    public function testSaveFieldThatOwnerRejectsReturnsTheOwnerMessage(): void
    {
        $db = $this->database();

        $result = $this->save($db, [
            'city' => 'Salem', 'state' => 'Oregon', 'country' => 'Canada', 'lat' => '91', 'lon' => '0',
        ]);

        $this->assertSame(['successes' => [], 'errors' => ['Invalid coordinate value.']], $result);
        $this->assertSame([], $db->updates);
    }

    /** @return array<string, array{0: string}> SQL prefix that fails */
    public static function databaseFailureProvider(): array
    {
        return [
            'owner load (OwnerDatabaseException)' => ['SELECT u.*'],
            'car list (OwnerDatabaseException)' => ['SELECT c.* FROM cars'],
            'car update (CarDatabaseException)' => ['UPDATE cars SET'],
        ];
    }

    #[DataProvider('databaseFailureProvider')]
    public function testSaveDatabaseFailureLogsAndReturnsPartlySavedMessage(string $failingSql): void
    {
        $db = $this->database(failSql: $failingSql);

        $result = $this->save($db, ['website' => 'https://new.example.com']);

        $this->assertSame([self::PARTIAL_SAVE], $result['errors']);
        $log = $this->lastLog();
        $this->assertSame(LogCategories::LOG_CATEGORY_DATABASE_ERROR, $log['category']);
        $this->assertStringContainsString('owner load or car sync failed', $log['message']);
    }

    // -------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------

    /** @param array<string, string> $overrides */
    private function sessionUser(array $overrides = []): object
    {
        return (object) ($overrides + ['fname' => 'Mary', 'lname' => 'Smith', 'email' => 'mary@example.com']);
    }

    /** @param array<string, string|null> $overrides */
    private function profile(array $overrides = []): object
    {
        return (object) array_merge([
            // The database can return the id as a string.
            'id' => (string) self::PROFILE_ID,
            'city' => 'Portland',
            'state' => 'Oregon',
            'country' => 'United States',
            'website' => 'https://example.com',
        ], $overrides);
    }

    /**
     * @param array<string, string|null> $input Submitted values; the rest are absent
     * @return array{successes: list<string>, errors: list<string>}
     */
    private function save(FakeDatabase $db, array $input, ?object $profile = null): array
    {
        $input += array_fill_keys(
            ['fname', 'lname', 'email', 'city', 'state', 'country', 'lat', 'lon', 'website'],
            null
        );

        return (new AccountContactSaver($db))->save(
            self::OWNER_ID,
            $this->sessionUser(),
            $profile ?? $this->profile(),
            $input
        );
    }

    /**
     * @param FakeDatabase&object{updates: list<array{0: string, 1: mixed, 2: array<string, mixed>}>} $db
     * @return array<string, mixed> Columns that Owner wrote to profiles
     */
    private function profileWrite(FakeDatabase $db): array
    {
        foreach ($db->updates as [$table, $id, $fields]) {
            // Owner writes by user_id; the website clear writes by profile id.
            if ($table === 'profiles' && is_array($id)) {
                return $fields;
            }
        }

        return [];
    }

    /** @return array{category: mixed, message: string} */
    private function lastLog(): array
    {
        $this->assertNotEmpty($GLOBALS['mockLogEntries']);

        return $GLOBALS['mockLogEntries'][array_key_last($GLOBALS['mockLogEntries'])];
    }

    /**
     * An owner with $cars cars. The users row equals the session user unless
     * $stored says that upstream changed it.
     *
     * @param array<string, string> $stored         users columns after the upstream save
     * @param list<int>             $failHistoryFor Cars whose history insert fails
     * @param list<int>             $goneCars       Cars that left the owner during the sync
     * @param string|null           $failSql        Prefix of the query that reports a database error
     * @return FakeDatabase&object{updates: list<array{0: string, 1: mixed, 2: array<string, mixed>}>, carWrites: list<int>}
     */
    private function database(
        array $stored = [],
        int $cars = 2,
        array $failHistoryFor = [],
        array $goneCars = [],
        bool $failProfileWrite = false,
        bool $failClear = false,
        ?string $failSql = null
    ): FakeDatabase {
        $storedUser = $this->sessionUser($stored);

        return new class ($storedUser, $cars, $failHistoryFor, $goneCars, $failProfileWrite, $failClear, $failSql) extends FakeDatabase {
            private string $sql = '';

            /** @var array<mixed> */
            private array $params = [];

            private bool $inTransaction = false;

            /** @var list<array{0: string, 1: mixed, 2: array<string, mixed>}> */
            public array $updates = [];

            /** @var list<int> Car IDs that got an UPDATE */
            public array $carWrites = [];

            /**
             * @param list<int> $failHistoryFor
             * @param list<int> $goneCars
             */
            public function __construct(
                private object $storedUser,
                private int $cars,
                private array $failHistoryFor,
                private array $goneCars,
                private bool $failProfileWrite,
                private bool $failClear,
                private ?string $failSql
            ) {
            }

            public function query(string $sql, array $params = []): self
            {
                $this->sql = $sql;
                $this->params = array_values($params);
                if (str_starts_with($sql, 'UPDATE cars SET')) {
                    $this->carWrites[] = (int) $this->params[count($this->params) - 2];
                }
                return $this;
            }

            public function error(): bool
            {
                return $this->failSql !== null && str_starts_with($this->sql, $this->failSql);
            }

            // @phpstan-ignore impureMethod.pure
            public function errorString(): string
            {
                return 'simulated database error';
            }

            public function count(): int
            {
                if (str_starts_with($this->sql, 'SELECT u.*')) {
                    return 1;
                }
                if (str_starts_with($this->sql, 'SELECT c.* FROM cars')) {
                    return $this->cars;
                }
                if (str_starts_with($this->sql, 'UPDATE cars SET')) {
                    return in_array($this->carWrites[count($this->carWrites) - 1], $this->goneCars, true) ? 0 : 1;
                }
                // Includes the ownership check of a car that changed no row.
                return 0;
            }

            public function first(bool $assoc = false): object
            {
                if (str_starts_with($this->sql, 'SELECT fname, lname, email FROM users')) {
                    return $this->storedUser;
                }
                return (object) [
                    'id' => 42,
                    'fname' => 'Mary',
                    'lname' => 'Smith',
                    'email' => 'mary@example.com',
                    'city' => 'Portland',
                    'state' => 'Oregon',
                    'country' => 'United States',
                    'lat' => 45.5,
                    'lon' => -122.6,
                    'website' => 'https://example.com',
                ];
            }

            /** @return list<object> */
            // @phpstan-ignore impureMethod.pure
            public function results(bool $assoc = false): array
            {
                $rows = [];
                for ($id = 1; $id <= $this->cars; $id++) {
                    $rows[] = (object) ['id' => $id];
                }
                return $rows;
            }

            public function update(string $table, array|int $id, array $fields): bool
            {
                $this->updates[] = [$table, $id, $fields];
                if ($table !== 'profiles') {
                    return true;
                }
                return is_array($id) ? !$this->failProfileWrite : !$this->failClear;
            }

            public function insert(string $table, array $fields = [], bool $update = false): bool
            {
                return !in_array($fields['car_id'] ?? null, $this->failHistoryFor, true);
            }

            public function beginTransaction(): bool
            {
                $this->inTransaction = true;
                return true;
            }

            // Tracks real state, which PHPStan reads as a pure getter.
            // @phpstan-ignore impureMethod.pure
            public function inTransaction(): bool
            {
                return $this->inTransaction;
            }

            public function commit(): bool
            {
                $this->inTransaction = false;
                return true;
            }

            public function rollBack(): bool
            {
                $this->inTransaction = false;
                return true;
            }
        };
    }
}
