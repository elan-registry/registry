<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * SOURCE-WIRING PIN TEST for two git-tracked upstream files that carry
 * project changes: users/cron/cron.php and users/init.php. An upstream update
 * can overwrite them with stock code, and CI must then fail. No behavior test is possible here:
 * CI does not have the rest of upstream users/, so neither file can run.
 *
 * Comments are removed first, so a commented-out line does not pass.
 *
 * @see users/cron/cron.php
 * @see users/init.php
 */
#[Group('fast')]
#[Group('unit')]
#[Group('security')]
final class TrackedUpstreamFilesTest extends TestCase
{
    public function testCronPhpStopsUnlessTheProjectGateAdmitsTheRequest(): void
    {
        $code = $this->codeWithoutComments('users/cron/cron.php');

        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*!\s*\(\s*new\s+\\\\ElanRegistry\\\\Cron\\\\CronRequestGate\s*\(\s*dbi\(\)\s*\)\s*\)\s*->\s*admitAndRecord\s*\([^{]*\{\s*die\s*;/',
            $code,
            'cron.php must stop unless CronRequestGate::admitAndRecord() admits the request'
        );
        $this->assertStringNotContainsString('cronCallerAllowed', $code, 'cron.php has the stock upstream gate again');
    }

    public function testInitPhpSetsStrictSessionModeBeforeTheSessionStarts(): void
    {
        $code = $this->codeWithoutComments('users/init.php');

        $this->assertMatchesRegularExpression(
            "/ini_set\\s*\\(\\s*'session\\.use_strict_mode'\\s*,\\s*'1'\\s*\\).*session_start\\s*\\(/s",
            $code
        );
    }

    public function testInitPhpReadsTheDatabaseSettingsFromTheEnvironment(): void
    {
        $code = $this->codeWithoutComments('users/init.php');

        foreach (['host' => 'DB_HOST', 'username' => 'DB_USER', 'password' => 'DB_PASS', 'db' => 'DB_NAME'] as $key => $variable) {
            $this->assertMatchesRegularExpression(
                "/'{$key}'\\s*=>\\s*\\\$_ENV\\['{$variable}'\\]/",
                $code,
                "The mysql '{$key}' setting must come from \$_ENV['{$variable}']"
            );
        }
    }

    private function codeWithoutComments(string $relativePath): string
    {
        $path = __DIR__ . '/../../../' . $relativePath;
        $this->assertFileExists($path);
        $source = file_get_contents($path);
        $this->assertIsString($source);

        $code = '';
        foreach (PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return $code;
    }
}
