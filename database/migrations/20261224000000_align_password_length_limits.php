<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Issue #2814: make the password length limits equal in the two tables that
 * hold them. The checklist reads `us_password_strength` (6 to 150), and the
 * server rule reads `settings` (5 to 32). So an owner could meet the checklist
 * and still get a rejection.
 *
 * The maximum is 64. NIST SP 800-63B says to allow at least 64 characters.
 * bcrypt reads only 72 bytes, and UserSpice hashes the HTML-encoded password.
 * So bcrypt ignores the end of a long password with many characters such as `&`.
 *
 * A schema from scripts/provision-schema.sh has no `us_password_strength` row,
 * because the vendored dump holds structure only. Without a row, the UPDATE
 * changes nothing and usersc/join.php fails. So this migration inserts the row,
 * with the rules that production uses. The per-character score columns keep
 * their vendor defaults.
 *
 * On an existing row, only the two lengths change.
 */
final class AlignPasswordLengthLimits extends AbstractMigration
{
    public function up(): void
    {
        $adapter = $this->getAdapter();
        $adapter->beginTransaction();

        if ($this->fetchRow('SELECT id FROM `us_password_strength` WHERE id = 1') === false) {
            $this->execute(
                'INSERT INTO `us_password_strength`
                    (id, enforce_rules, meter_active, min_length, max_length, require_lowercase,
                     require_uppercase, require_numbers, require_symbols, min_score)
                 VALUES (1, 1, 1, 6, 64, 1, 1, 1, 1, 75)'
            );
        }

        $this->execute('UPDATE `us_password_strength` SET `min_length` = 6, `max_length` = 64 WHERE `id` = 1');
        $this->execute('UPDATE `settings` SET `min_pw` = 6, `max_pw` = 64 WHERE `id` = 1');

        $adapter->commitTransaction();
    }

    public function down(): void
    {
        // Intentionally a no-op. The old values are the defect, so a rollback must
        // not restore them. See database/migrations/README.md.
    }
}
