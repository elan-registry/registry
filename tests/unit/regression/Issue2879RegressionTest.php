<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for Issue #2879: UserSpice 6.2 moved the AI prompts into
 * core, so the project prompts moved to `usersc/ai/` and the plugin that held
 * them is retired. A reference to the old folder sends a reader to a path
 * that does not exist.
 *
 * A stale path in docs or config has no runtime behavior, so these tests read
 * the tracked files. The plugin folder test reads the local disk, so it can
 * fail only on a machine that still has the untracked plugin files.
 *
 * Needs `git`. When git cannot run, the test fails. It does not skip.
 *
 * @issue 2879
 * @link https://github.com/elan-registry/registry/issues/2879
 * @category regression
 */
#[Group('regression')]
final class Issue2879RegressionTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const PLUGIN = 'ai_prompts';

    /** Release notes are history. */
    private const REFERENCE_EXCEPTIONS = [':!docs/releases/'];

    public function testProjectPromptsAreTrackedInUserscAi(): void
    {
        [$exitCode, $tracked] = $this->git(['ls-files', '--', 'usersc/ai/']);

        $this->assertSame(0, $exitCode, implode("\n", $tracked));
        foreach (['classes', 'database', 'directories', 'overrides'] as $name) {
            $this->assertContains("usersc/ai/elanregistry_{$name}.md.php", $tracked);
        }
    }

    public function testNoTrackedFileNamesTheOldPromptPaths(): void
    {
        [$exitCode, $hits] = $this->git([
            'grep', '-nIF',
            '-e', 'plugins/' . self::PLUGIN,
            '-e', self::PLUGIN . '/custom_prompts',
            '--', '.', ...self::REFERENCE_EXCEPTIONS,
        ]);

        // git grep exits 1 for "no match" and above 1 for an error.
        $this->assertSame(1, $exitCode, "Use usersc/ai/ or users/ai/ in:\n" . implode("\n", $hits));
    }

    public function testDeployignoreListsUserscAi(): void
    {
        $lines = file(self::ROOT . '/.deployignore', FILE_IGNORE_NEW_LINES);

        $this->assertIsArray($lines);
        $this->assertContains('usersc/ai/', $lines);
    }

    public function testRetiredPluginFolderDoesNotExist(): void
    {
        $this->assertDirectoryDoesNotExist(
            self::ROOT . '/usersc/plugins/' . self::PLUGIN,
            'The AI Prompts plugin is retired. Deactivate it, then delete it, on the local Admin > Plugins page.'
        );
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: list<string>} exit code and output lines
     */
    private function git(array $arguments): array
    {
        $output = [];
        $exitCode = 0;
        $command = implode(' ', array_map(escapeshellarg(...), $arguments));
        exec('cd ' . escapeshellarg(self::ROOT) . " && git {$command} 2>&1", $output, $exitCode);

        return [$exitCode, $output];
    }
}
