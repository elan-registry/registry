<?php

declare(strict_types=1);

require_once __DIR__ . '/SetupDbStateTest.php';

use ElanRegistry\ChassisValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * database/4-sample-data.sql on a fresh setup (#2919), where `noowner` has
 * users.id 2 after scripts/setup/create-admin.php.
 */
#[Group('integration')]
final class SampleDataSeedTest extends TestCase
{
    use SetupHelperProcess;

    public static function setUpBeforeClass(): void
    {
        (new MigrationSandbox())->sweepStale();
    }

    public function testSampleDataFreshSetupChangesNoExistingRow(): void
    {
        $this->freshSetup();
        $before = $this->seededTables();

        $this->loadSampleData();

        $after = $this->seededTables();
        foreach ($before as $table => $rows) {
            self::assertSame($rows, array_intersect_key($after[$table], $rows), $table);
        }
    }

    public function testSampleDataFreshSetupGivesSampleUserAPasswordProfilePermissionAndCars(): void
    {
        $this->freshSetup();

        $this->loadSampleData();

        $user = $this->rows("SELECT id, password FROM users WHERE username = 'sample_user'");
        self::assertCount(1, $user);
        self::assertTrue(password_verify('password123', (string) $user[0]['password']));
        $id = $user[0]['id'];
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM profiles WHERE user_id = ?', [$id]));
        self::assertSame(
            [['permission_id' => 1]],
            $this->rows('SELECT permission_id FROM user_permission_matches WHERE user_id = ?', [$id])
        );
        self::assertSame(
            [['id' => 1], ['id' => 2]],
            $this->rows('SELECT id FROM cars WHERE user_id = ? ORDER BY id', [$id])
        );
    }

    public function testSampleDataCarsPassChassisValidationAndNameNoImage(): void
    {
        $this->freshSetup();

        $this->loadSampleData();

        $cars = $this->rows('SELECT id, chassis, year, model, image FROM cars ORDER BY id');
        self::assertCount(2, $cars);
        foreach ($cars as $car) {
            $result = (new ChassisValidator())->validate($car['chassis'], (int) $car['year'], $car['model']);
            self::assertTrue($result['valid'], "Car {$car['id']}: {$result['error_reason']}");
            // Git does not track the image files, so a fresh clone has none to show.
            self::assertSame('', $car['image'], "Car {$car['id']}");
        }
    }

    public function testSampleDataSecondLoadKeepsEditsAndAddsNoAccountOrCarRow(): void
    {
        $this->freshSetup();
        $this->loadSampleData();
        // A reload must not put the seed values back over a developer's edits.
        $this->pdo()->exec("UPDATE users SET fname = 'Edited', password = 'edited' WHERE username = 'sample_user'");
        $this->pdo()->exec("UPDATE profiles SET city = 'Edited' WHERE city = 'Portland'");
        $this->pdo()->exec("UPDATE cars SET color = 'Edited' WHERE id IN (1, 2)");
        $first = $this->seededTables();

        $this->loadSampleData();

        self::assertSame($first, $this->seededTables());
    }

    public function testSampleDataCarIdInUseKeepsThatCar(): void
    {
        $this->freshSetup();
        $this->pdo()->exec("INSERT INTO cars (id, model, series, variant, type, chassis, user_id)
                            VALUES (1, 'S4|SE|DHC', 'S4', 'SE', '45', '7001010001', 1)");
        $before = $this->rows('SELECT * FROM cars WHERE id = 1');

        $this->loadSampleData();

        self::assertSame($before, $this->rows('SELECT * FROM cars WHERE id = 1'));
        self::assertSame(
            'sample_user',
            $this->value('SELECT u.username FROM cars c JOIN users u ON u.id = c.user_id WHERE c.id = 2')
        );
    }

    private function freshSetup(): void
    {
        $this->newSandbox();
        $result = $this->helper('create-admin.php', ['--env-file', $this->envFile()]);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(2, (int) $this->value("SELECT id FROM users WHERE username = 'noowner'"));
    }

    private function loadSampleData(): void
    {
        $sql = (string) file_get_contents(self::repo('database/4-sample-data.sql'));
        // A new connection for each load, as each run of the mysql client has.
        $statement = MigrationSandbox::defaultPdoFactory()($this->sandbox?->name())->query($sql);
        self::assertNotFalse($statement);
        // An error in a later statement throws only when its result set is read.
        while ($statement->nextRowset()) {
            continue;
        }
    }

    /** @return array<string, array<int, array<string, mixed>>> Rows of each table, by row id */
    private function seededTables(): array
    {
        $tables = [];
        foreach (['users', 'profiles', 'user_permission_matches', 'cars'] as $table) {
            $tables[$table] = array_column($this->rows("SELECT * FROM `{$table}` ORDER BY id"), null, 'id');
        }

        return $tables;
    }
}
