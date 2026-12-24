<?php

declare(strict_types=1);

require_once __DIR__ . '/MigrationSandboxTestCase.php';

use PHPUnit\Framework\Attributes\Group;

/**
 * Migration 20261224000000_align_password_length_limits (#2814).
 *
 * Temporary: delete this class one release after the migration deploys to production.
 */
#[Group('integration')]
#[Group('migration')]
final class AlignPasswordLengthLimitsSandboxTest extends MigrationSandboxTestCase
{
    private const FILE = '20261224000000_align_password_length_limits.php';

    protected static function targetVersion(): int
    {
        return 20261117000000;
    }

    /**
     * One method, because each step starts from the state that the step before left.
     */
    public function testUpInsertsAMissingRowAndUpdatesAnExistingRow(): void
    {
        $this->assertSame(0, $this->scalar('SELECT COUNT(*) FROM us_password_strength'));
        $settingsBefore = $this->row('settings');

        // A provisioned schema has no checklist row.
        $this->runUp(self::FILE);
        $inserted = $this->row('us_password_strength');
        $this->assertSame([6, 64], [(int) $inserted['min_length'], (int) $inserted['max_length']]);
        $this->assertSame([1, 1], [(int) $inserted['enforce_rules'], (int) $inserted['meter_active']]);
        $this->assertSame(75, (int) $inserted['min_score']);
        $this->assertEquals(
            array_merge($settingsBefore, ['min_pw' => 6, 'max_pw' => 64]),
            $this->row('settings'),
            'Only min_pw and max_pw may change in settings'
        );

        // Production has a row with other values. An operator's rule choices must stay.
        $this->pdo()->exec(
            'UPDATE us_password_strength SET min_length = 8, max_length = 150, enforce_rules = 0, min_score = 50'
        );
        $this->pdo()->exec('UPDATE settings SET min_pw = 5, max_pw = 32');
        $checklistBefore = $this->row('us_password_strength');

        $this->runUp(self::FILE);
        $expectedChecklist = array_merge($checklistBefore, ['min_length' => 6, 'max_length' => 64]);
        $this->assertEquals($expectedChecklist, $this->row('us_password_strength'));
        $this->assertSame([6, 64], [(int) $this->row('settings')['min_pw'], (int) $this->row('settings')['max_pw']]);

        // A second run changes nothing.
        $this->runUp(self::FILE);
        $this->assertEquals($expectedChecklist, $this->row('us_password_strength'));
        $this->assertSame(1, $this->scalar('SELECT COUNT(*) FROM us_password_strength'));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $table): array
    {
        $statement = $this->pdo()->query("SELECT * FROM {$table} WHERE id = 1");
        $this->assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row, "{$table} row id = 1 must exist");

        return $row;
    }
}
