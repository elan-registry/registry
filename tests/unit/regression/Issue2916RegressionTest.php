<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for Issue #2916: a fresh clone on Linux or WSL2 did not work.
 * The Docker build always used the macOS IDs (501:20), and Git for Windows
 * (core.autocrlf=true) wrote shell scripts with CRLF line endings.
 *
 * Needs `git` and `sh`. The host, CI, and the Docker app image have them. When
 * git cannot run, the test fails. It does not skip.
 *
 * @issue 2916
 * @link https://github.com/elan-registry/registry/issues/2916
 * @category regression
 */
#[Group('regression')]
final class Issue2916RegressionTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /**
     * @return array<string, array{0: string}>
     */
    public static function composeBuildArgProvider(): array
    {
        return [
            'UID comes from .env, default 501' => ['APP_UID: "${APP_UID:-501}"'],
            'GID comes from .env, default 20' => ['APP_GID: "${APP_GID:-20}"'],
        ];
    }

    /**
     * Reads the file text: the app container has no Docker CLI, so the test
     * cannot run `docker compose config`.
     */
    #[DataProvider('composeBuildArgProvider')]
    public function testComposeAppServiceTakesBuildArgFromEnvironment(string $buildArg): void
    {
        $found = preg_match('/^  app:\n(?:(?:    .*)?\n)+/m', $this->read('docker-compose.yml'), $service);
        $this->assertSame(1, $found, 'docker-compose.yml must have an `app` service');

        $this->assertMatchesRegularExpression('/^ +' . preg_quote($buildArg, '/') . '$/m', $service[0]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function dockerfileArgProvider(): array
    {
        return [
            'UID default' => ['ARG APP_UID=501'],
            'GID default' => ['ARG APP_GID=20'],
        ];
    }

    /**
     * Reads the file text: only an image build can show an ARG default, and a
     * unit test cannot build the image.
     */
    #[DataProvider('dockerfileArgProvider')]
    public function testDockerfileKeepsMacosDefault(string $arg): void
    {
        $this->assertMatchesRegularExpression(
            '/^' . preg_quote($arg, '/') . '$/m',
            $this->read('docker/Dockerfile')
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     *         APP_UID, APP_GID, expected exit status of the guard
     */
    public static function idGuardProvider(): array
    {
        return [
            'UID 0 is refused' => ['0', '20', 1],
            'GID 0 is refused' => ['501', '0', 1],
            'root (0:0) is refused' => ['0', '0', 1],
            'Linux IDs are accepted' => ['1000', '1000', 0],
            'macOS IDs are accepted' => ['501', '20', 0],
        ];
    }

    /**
     * Runs the guard from the Dockerfile RUN block in `sh`, without a build.
     */
    #[DataProvider('idGuardProvider')]
    public function testDockerfileRunBlockRefusesIdZero(string $uid, string $gid, int $expectedExit): void
    {
        // Docker drops comment lines and joins continued lines.
        $dockerfile = (string) preg_replace('/^\s*#.*\n/m', '', $this->read('docker/Dockerfile'));
        $script = str_replace("\\\n", '', $dockerfile);

        // The guard must come before the first command that uses the IDs.
        $firstUse = strpos($script, 'getent group');
        $this->assertIsInt($firstUse, 'docker/Dockerfile must have the `getent group` step');
        $found = preg_match('/if \[ "\$\{APP_[UG]ID\}" .*?\bfi;/', substr($script, 0, $firstUse), $guard);
        $this->assertSame(1, $found, 'docker/Dockerfile must check APP_UID and APP_GID before it uses them');

        [$exitCode, $output] = $this->runShell(sprintf(
            'APP_UID=%s APP_GID=%s sh -c %s',
            escapeshellarg($uid),
            escapeshellarg($gid),
            escapeshellarg($guard[0])
        ));

        $this->assertSame($expectedExit, $exitCode, $output);
        if ($expectedExit !== 0) {
            $this->assertStringContainsString('must not be 0', $output);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function linuxDocFragmentProvider(): array
    {
        return [
            'the values go in .env' => ['checkout\'s `.env` as `APP_UID`'],
            'UID variable' => ['APP_UID'],
            'GID variable' => ['APP_GID'],
            'command for the UID' => ['`id -u`'],
            'command for the GID' => ['`id -g`'],
            'rebuild flag' => ['--build'],
        ];
    }

    /**
     * Reads the document text: the steps have no behavior to run.
     */
    #[DataProvider('linuxDocFragmentProvider')]
    public function testEnvironmentDocLinuxSectionNamesStep(string $fragment): void
    {
        $found = preg_match(
            '/^#### Linux and WSL2\n(.*?)(?=^#{1,4} |\z)/ms',
            $this->read('docs/development/ENVIRONMENT.md'),
            $section
        );
        $this->assertSame(1, $found, 'ENVIRONMENT.md must have a "Linux and WSL2" section');

        $this->assertStringContainsString($fragment, $section[1]);
    }

    /**
     * Checks out each script as Git for Windows does (core.autocrlf=true).
     * checkout-index writes the index content. It applies the working tree
     * .gitattributes, or the copy in the index when that file is absent.
     */
    public function testScriptsKeepLfWhenCheckedOutWithAutocrlf(): void
    {
        $files = $this->git("ls-files -- '*.sh' '.githooks/*' scripts/server-hooks/post-receive 'tests/fixtures/setup/stubs/*'");
        // Each group must be in the list, or the loop below proves less than it claims.
        $this->assertNotEmpty(preg_grep('/\.sh$/', $files), 'no tracked *.sh file');
        $this->assertNotEmpty(preg_grep('#^\.githooks/#', $files), 'no tracked .githooks/ file');
        $this->assertContains('scripts/server-hooks/post-receive', $files);
        $this->assertNotEmpty(preg_grep('#^tests/fixtures/setup/stubs/#', $files), 'no tracked setup stub');

        $target = sys_get_temp_dir() . '/issue2916-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($target, 0700), "cannot create {$target}");

        try {
            $this->git(
                '-c core.autocrlf=true -c core.eol=crlf checkout-index '
                . escapeshellarg("--prefix={$target}/") . ' -- '
                . implode(' ', array_map('escapeshellarg', $files))
            );

            $crlf = [];
            foreach ($files as $file) {
                $contents = file_get_contents("{$target}/{$file}");
                $this->assertIsString($contents, "checkout-index did not write {$file}");
                if (str_contains($contents, "\r\n")) {
                    $crlf[] = $file;
                }
            }

            $this->assertSame([], $crlf, 'CRLF line endings with core.autocrlf=true; fix .gitattributes');
        } finally {
            $this->runShell('rm -rf ' . escapeshellarg($target));
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function integrationScriptProvider(): array
    {
        return [
            'test:full' => ['test:full'],
            'test:integration' => ['test:integration'],
        ];
    }

    /**
     * The integration suite can take more than 300 seconds on a slow host.
     * Composer stops a script at 300 seconds unless the script disables the limit.
     * Reads composer.json: a behavior test would have to run for 300 seconds.
     */
    #[DataProvider('integrationScriptProvider')]
    public function testIntegrationScriptDisablesComposerTimeoutFirst(string $script): void
    {
        $composer = json_decode($this->read('composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($composer);
        $commands = $composer['scripts'][$script] ?? null;

        $this->assertIsArray($commands, "composer script {$script} must be a list of commands");
        $this->assertSame('Composer\\Config::disableProcessTimeout', $commands[0] ?? null);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(self::ROOT . '/' . $path);
        $this->assertIsString($contents, "{$path} must be readable");

        return $contents;
    }

    /**
     * Runs git from the repo root. Fails the test when git exits non-zero.
     *
     * @return list<string> output lines
     */
    private function git(string $arguments): array
    {
        [$exitCode, $output] = $this->runShell('cd ' . escapeshellarg(self::ROOT) . " && git {$arguments}");
        $this->assertSame(0, $exitCode, "This test needs git. `git {$arguments}` failed: {$output}");

        return $output === '' ? [] : explode("\n", $output);
    }

    /**
     * @return array{0: int, 1: string} exit status, stdout and stderr
     */
    private function runShell(string $command): array
    {
        $output = [];
        $exitCode = 0;
        exec("{ {$command}; } 2>&1", $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
