<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Source checks for usersc/user_settings.php and the admin owner sync endpoint.
 *
 * The page cannot be included in a unit test, because it runs on load and
 * needs UserSpice and a database. Behavior tests are in
 * tests/integration/UserSettingsAccountChangeEndpointTest.php and
 * UserSettingsResumeVerificationEndpointTest.php. CI does not run those, so
 * this class keeps a source check for some of the rules.
 *
 * @author Elan Registry Development Team
 */
#[Group('fast')]
#[Group('unit')]
#[Group('owner-account')]
final class UserSettingsWiringTest extends TestCase
{
    /** Endpoint path, relative to the repository root. */
    private const USER_SETTINGS_ENDPOINT = 'usersc/user_settings.php';

    /** Owner class path, relative to the repository root. */
    private const OWNER_CLASS_PATH = 'usersc/classes/Owner.php';

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Read an endpoint's source text for wiring assertions.
     *
     * @param string $relativePath Path relative to the repository root
     * @return string The endpoint file contents
     */
    private function readEndpointSource(string $relativePath): string
    {
        $filePath = __DIR__ . '/../../../' . $relativePath;
        $this->assertFileExists($filePath, "Endpoint file must exist: {$relativePath}");

        $content = file_get_contents($filePath);
        $this->assertIsString($content, "Endpoint file must be readable: {$relativePath}");

        return $content;
    }

    /**
     * Regression guard for #1879: every project-owned vericode write must go
     * through hashVericode() rather than storing a plaintext value that
     * users/verify.php's hash-only comparison can never match.
     *
     * The hashVericode()/hash_equals() contract itself is pinned by real-DB
     * round-trip tests in tests/integration/CarVerificationTest.php, which do
     * not execute these source files, so they cannot fail if one of these lines is
     * ever reverted back to plaintext. This source-inspection test is what
     * actually goes red on a regression, following the same pattern as this
     * file's other tests.
     */
    public function testAllProjectOwnedVericodeWritesAreHashed(): void
    {
        $userSettings = $this->readEndpointSource(self::USER_SETTINGS_ENDPOINT);

        // Scope to each DB-write call individually ($db->update(...) /
        // ->update(...)), not the whole file — the email-options array at
        // line ~371 legitimately passes the raw plaintext $vericode so the
        // recipient can use it, and must NOT be flagged as a violation.
        // Checking each call's own body independently (rather than a single
        // file-wide regex) is what makes this discriminate correctly: a
        // regression in either call is caught on its own, not masked by the
        // other call still being correct.
        preg_match_all('/->update\(([^;]*)\);/s', $userSettings, $updateCalls);
        $this->assertNotEmpty($updateCalls[1], 'Could not locate any ->update() DB write calls to inspect');
        $vericodeUpdateCallsChecked = 0;
        foreach ($updateCalls[1] as $updateCallBody) {
            if (!str_contains($updateCallBody, 'vericode')) {
                continue;
            }
            $vericodeUpdateCallsChecked++;
            $this->assertMatchesRegularExpression(
                '/[\'"]vericode[\'"]\s*=>\s*hashVericode\(/',
                $updateCallBody,
                self::USER_SETTINGS_ENDPOINT . ' must hash every vericode written via ->update() (#1879): ' . $updateCallBody
            );
        }
        $this->assertSame(
            2,
            $vericodeUpdateCallsChecked,
            'Expected exactly 2 ->update() calls touching vericode (email-change + password-reset); '
            . 'a different count means this test is no longer checking what it claims to'
        );

        $ownerClass = $this->readEndpointSource(self::OWNER_CLASS_PATH);

        $this->assertMatchesRegularExpression(
            '/[\'"]vericode[\'"]\]\s*=\s*hashVericode\(/',
            $ownerClass,
            self::OWNER_CLASS_PATH . ' must hash the vericode it generates on owner creation (#1879)'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/[\'"]vericode[\'"]\]\s*=\s*randomString\(\d+\)(?!\s*\))/i',
            $ownerClass,
            self::OWNER_CLASS_PATH . ' must not store a bare randomString() result unhashed (#1879)'
        );
    }

    // =========================================================================
    // user_settings.php — source checks
    // =========================================================================

    /**
     * With passwords disabled, a new address must be confirmed by email even
     * when email_act is 0, so the direct change also requires that passwords
     * are allowed. Source pin: the page cannot be included in a unit test.
     */
    public function testDirectEmailChangeRequiresPasswordsAllowed(): void
    {
        $this->assertStringContainsString(
            'if ($emailR->email_act == 0 && $allowPasswords) {',
            $this->readEndpointSource('usersc/user_settings.php')
        );
    }

    /**
     * The admin sync endpoint's catch ladder must stay ordered specific-to-general,
     * ending in \Throwable (#1873).
     *
     * Three silent regressions this pins, none of which PHP reports as an error:
     *  - narrowing the final catch back to \Exception would let a TypeError from
     *    syncOwnerFieldsToCars()'s untyped $_data bundle escape, ending an AJAX
     *    request as an uncaught fatal — HTML to the client instead of JSON, and no
     *    row in `logs` at all
     *  - moving \Throwable above the sibling OwnerDatabaseException|CarDatabaseException
     *    clause would make that handler dead code, silently dropping its tailored
     *    "some cars may already have been updated; retrying is safe" message
     *  - dropping either sibling from the combined clause: they are siblings under
     *    ElanRegistryException, not parent and child, so both must be named
     */
    public function testAdminSyncEndpointCatchLadderOrdering(): void
    {
        $content = $this->readEndpointSource('app/admin/includes/process-owner-sync-location.php');

        preg_match_all('/catch\s*\(([^)]+?)\s*\$e\s*\)/', $content, $matches);
        $caught = array_map('trim', $matches[1]);

        $this->assertSame(
            [
                'LocationServiceException',
                'AdminOperationException',
                'OwnerDatabaseException | CarDatabaseException',
                '\\Throwable',
            ],
            $caught,
            'The catch ladder must run specific-to-general and end in \\Throwable. '
            . 'PHP does not flag an unreachable catch, so a reordering here fails silently.'
        );
    }

    // =========================================================================
    // Skipped-vs-failed scoping of the partial-sync message (#1954)
    // =========================================================================

    /**
     * Brace-balance forward from an opening `{` at or after $start, returning
     * the index of its matching close brace.
     *
     * Indentation-anchored delimiters encode a nesting depth rather than a
     * structural relationship, so a dedent silently truncates the extracted
     * body and makes the assertions against it vacuous.
     *
     * @param string $content Source text
     * @param int    $start   Index of (or before) the block's opening brace
     * @return int|null Index of the matching close brace, or null if unbalanced
     */
    private function matchingBraceEnd(string $content, int $start): ?int
    {
        $depth = 0;
        $seenOpen = false;
        for ($i = $start, $len = strlen($content); $i < $len; $i++) {
            if ($content[$i] === '{') {
                $depth++;
                $seenOpen = true;
            } elseif ($content[$i] === '}') {
                $depth--;
                if ($seenOpen && $depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * The admin sync endpoint must return error(500) only for real failures,
     * with skipped cars reported through the success path (#1954).
     *
     * A skip means the car left this owner mid-sync — expected behavior, not an
     * error. The error(500) response therefore has to stay inside the
     * !isCompleteSuccess() guard, and the informational skip reporting
     * (->withData('cars_skipped', ...) and the success message) has to live
     * after that guard closes. The success message itself is built by
     * OwnerSyncResult::successMessage(), not inlined here — its skip-only
     * wording ("No cars were synchronized." vs "...to 0 car(s).") is covered
     * by runtime unit tests in OwnerSyncResultTest, since this endpoint calls
     * send()/exit and cannot be included directly in PHPUnit.
     */
    public function testAdminSyncEndpointReportsSkipsOutsideTheErrorGuard(): void
    {
        $content = $this->readEndpointSource('app/admin/includes/process-owner-sync-location.php');

        $marker = 'if (!$syncResult->isCompleteSuccess()) {';
        $guardStart = strpos($content, $marker);
        $this->assertNotFalse($guardStart, 'The endpoint must still guard its failure response on !isCompleteSuccess()');

        $guardEnd = $this->matchingBraceEnd($content, $guardStart);
        $this->assertNotNull($guardEnd, 'Could not brace-balance the end of the !isCompleteSuccess() guard');
        $guardBody = substr($content, $guardStart, $guardEnd - $guardStart + 1);
        $afterGuard = substr($content, $guardEnd + 1);

        $this->assertStringContainsString(
            'ApiResponse::error(',
            $guardBody,
            'The partial-sync failure response must be inside the !isCompleteSuccess() guard'
        );
        $this->assertStringContainsString(
            '500',
            $guardBody,
            'The partial-sync failure response must be a 500, inside the guard'
        );
        $this->assertStringNotContainsString(
            'ApiResponse::error(',
            $afterGuard,
            'Nothing after the guard may return a partial-sync error — a skip-only outcome '
            . 'must not be reported as a failure (#1954)'
        );

        $this->assertStringContainsString(
            '$syncResult->successMessage()',
            $afterGuard,
            'The success path after the guard must delegate its message to '
            . 'OwnerSyncResult::successMessage(), which handles the skip-only wording (#1954)'
        );
        $this->assertStringContainsString(
            "->withData('cars_skipped'",
            $afterGuard,
            'The success response must still carry the skipped car IDs for the caller'
        );
    }

    /**
     * A direct email change (email_act == 0) clears no flag (#2356). Only a
     * confirmed change does, through the verifySuccess hook. The readers
     * ignore a flag stored for an old address, so a change back to that
     * address makes the flag apply again.
     */
    public function testDirectEmailChangeDoesNotClearAnyFlag(): void
    {
        $content = $this->readEndpointSource(self::USER_SETTINGS_ENDPOINT);

        foreach (
            [
                'clearBouncedForEmailChange',
                'clearFlagsForConfirmedEmailChange',
                'clearBouncedForUser',
                'clearBouncedForNewEmail',
                'directNewEmail',
            ] as $removed
        ) {
            $this->assertStringNotContainsString(
                $removed,
                $content,
                "user_settings.php must not clear flags on the email_act == 0 path ({$removed})"
            );
        }
    }

    /** The confirmed-change hook is the only caller of the clear. */
    public function testConfirmedChangeHookCallsOneManagerMethod(): void
    {
        $hook = $this->readEndpointSource('usersc/plugins/hooker/hooks/sync_owner_email_on_verify.php');

        $this->assertSame(1, substr_count($hook, '->clearFlagsForConfirmedEmailChange($userId, $userId)'));
        $this->assertStringNotContainsString('clearBouncedForEmailChange', $hook);
        $this->assertStringNotContainsString('clearBouncedForUser(', $hook);
    }

    /**
     * A database failure in the owner load or the car sync must reach the
     * owner as a message, because the profile can be saved already. Source
     * check: a request cannot cause this failure on demand.
     */
    public function testOwnerDatabaseFailureIsLoggedAndReported(): void
    {
        $block = $this->ownerContactBlock();
        $header = 'catch (OwnerDatabaseException | CarDatabaseException $e) {';
        $start = strpos($block, $header);
        $this->assertIsInt($start, 'The block must catch both database exceptions. They are siblings.');
        $end = $this->matchingBraceEnd($block, $start);
        $this->assertIsInt($end, 'Could not find the end of the catch block');
        $catchBody = substr($block, $start, $end - $start);

        $this->assertStringContainsString('LOG_CATEGORY_DATABASE_ERROR', $catchBody);
        $this->assertStringContainsString('$errors[] = ', $catchBody);
        $this->assertStringNotContainsString('Throwable', $block, 'Catch only the typed exceptions');
    }

    /** The source of the marked block that writes the owner contact fields. */
    private function ownerContactBlock(): string
    {
        $content = $this->readEndpointSource(self::USER_SETTINGS_ENDPOINT);
        $start = strpos($content, '// ELAN: start owner contact');
        $end = strpos($content, '// ELAN: end owner contact');
        $this->assertIsInt($start, 'The owner contact block has no start marker');
        $this->assertIsInt($end, 'The owner contact block has no end marker');

        return substr($content, $start, $end - $start);
    }
}
