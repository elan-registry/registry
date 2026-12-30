<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for Issue #2919: a contributor had no single page that goes
 * from a fresh clone to a pull request.
 *
 * Reads document text: a document has no behavior to run.
 * The dead-link rule of scripts/check-docs.php reads only docs/, so the link test
 * here is the only link check for CONTRIBUTING.md.
 *
 * @issue 2919
 * @link https://github.com/elan-registry/registry/issues/2919
 * @category regression
 */
#[Group('regression')]
final class Issue2919RegressionTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const PAGE = 'CONTRIBUTING.md';

    public function testContributingHasOneSectionForEachTopicInOrder(): void
    {
        $headings = [];
        foreach ($this->headings($this->read(self::PAGE)) as [$level, $text]) {
            if ($level === 2) {
                $headings[] = (string) preg_replace('/^\d+\.\s+/', '', $text);
            }
        }

        $this->assertSame([
            'Tools to install',
            'Get the code',
            'Run the setup script',
            'Sign in and check the settings',
            'Email',
            'Test',
            'Push and send a pull request',
            'Optional',
            'Troubleshooting',
        ], $headings);
    }

    public function testContributingHasNoWikiLink(): void
    {
        $this->assertStringNotContainsStringIgnoringCase(
            'github.com/elan-registry/registry/wiki',
            $this->read(self::PAGE)
        );
    }

    public function testContributingRelativeLinksResolveToFileAndHeading(): void
    {
        // Code blocks and code spans can show link syntax that is not a link.
        $text = (string) preg_replace('/`[^`\n]*`/', '', $this->withoutFences($this->read(self::PAGE)));
        preg_match_all('/\]\(\s*<?([^)\s>]+)>?[^)]*\)|^ {0,3}\[[^\]]+\]:\s*<?([^\s>]+)/m', $text, $matches, PREG_SET_ORDER);

        $links = [];
        foreach ($matches as $match) {
            $link = $match[2] ?? $match[1];
            if (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $link)) {
                $links[] = $link;
            }
        }
        $this->assertNotEmpty($links, self::PAGE . ' has no relative link to check');

        $broken = [];
        foreach ($links as $link) {
            [$path, $anchor] = array_pad(explode('#', $link, 2), 2, null);
            $target = $path === '' ? self::PAGE : ltrim(rawurldecode($path), '/');

            if (!file_exists(self::ROOT . '/' . $target)) {
                $broken[] = "{$link}: no file";
            } elseif ($anchor !== null && !in_array($anchor, $this->anchors($this->read($target)), true)) {
                $broken[] = "{$link}: no heading";
            }
        }

        $this->assertSame([], $broken, 'broken relative links in ' . self::PAGE);
    }

    /**
     * All patterns of one set must match in the same paragraph or list block, so
     * two unrelated words far apart do not count as the fact.
     *
     * @return array<string, array{0: list<string>}>
     */
    public static function requiredFactProvider(): array
    {
        return [
            'open the site at localhost, not 127.0.0.1' => [['/localhost/', '/127\.0\.0\.1/', '/\bnot\b/i']],
            'cron_ip is off locally' => [['/\bcron_ip\b/', '/\boff\b/']],
            'mock Brevo host' => [['/\bBREVO_API_HOST\b/', '#http://mock-brevo:8080/v3#']],
            'sendinblue plugin version' => [['/sendinblue/i', '/\b1\.8\.0\s+(or\s+(later|newer|higher)|and\s+later)\b/i']],
            'dummy key' => [['/\bdummy\b[^.]*\bkey\b/i']],
            'never a live key' => [['/\b(never|not)\b[^.]{0,60}\blive\b[^.]{0,30}\bkey\b/i']],
        ];
    }

    /**
     * @param list<string> $patterns
     */
    #[DataProvider('requiredFactProvider')]
    public function testContributingStatesFact(array $patterns): void
    {
        $blocks = preg_split('/\n\s*\n/', $this->read(self::PAGE)) ?: [];
        foreach ($patterns as $pattern) {
            // Join wrapped lines, so a line break does not split a phrase.
            $blocks = array_filter(
                $blocks,
                static fn (string $block): bool => preg_match($pattern, (string) preg_replace('/\s+/', ' ', $block)) === 1
            );
        }

        $this->assertNotEmpty($blocks, 'no block of ' . self::PAGE . ' matches all of: ' . implode(' ', $patterns));
    }

    public function testContributingSetsMockBrevoHostBeforeTheKeyStep(): void
    {
        $email = $this->section('Email');

        $host = strpos($email, 'BREVO_API_HOST');
        $this->assertIsInt($host, 'the Email section must name BREVO_API_HOST');
        $key = stripos($email, 'dummy');
        $this->assertIsInt($key, 'the Email section must tell the reader to use a dummy key');

        $this->assertLessThan($key, $host, 'set BREVO_API_HOST before the step that saves a Brevo key');
    }

    public function testContributingSetupSectionRunsTheSetupScript(): void
    {
        $this->assertMatchesRegularExpression(
            '#^[ \t]*(\./)?scripts/setup\.sh[ \t]*(\#.*)?$#m',
            $this->section('Run the setup script'),
            'the setup section must give scripts/setup.sh as a command line'
        );
    }

    public function testContributingOptionalSectionLoadsTheSampleData(): void
    {
        $this->assertMatchesRegularExpression(
            '#^docker compose exec -T db .*< database/4-sample-data\.sql$#m',
            $this->section('Optional'),
            'the Optional section must give the sample data load as a command line'
        );
    }

    public function testEnvironmentDocHasNoManualSetupSteps(): void
    {
        $doc = $this->read('docs/development/ENVIRONMENT.md');

        $this->assertDoesNotMatchRegularExpression('/^#{2,4} Development Setup\s*$/m', $doc);
        $this->assertDoesNotMatchRegularExpression('/^\s*cp \.env\.example \.env\s*$/m', $doc);
        // An indented command line is a step in a list. Prose may name the script.
        $this->assertDoesNotMatchRegularExpression('/^ {2,}docker compose exec .*provision-schema\.sh\s*$/m', $doc);
    }

    public function testReadmeLinksToContributing(): void
    {
        $this->assertMatchesRegularExpression('/\]\((\.\/)?CONTRIBUTING\.md(#[^)]*)?\)/', $this->read('README.md'));
    }

    /**
     * @link https://github.com/elan-registry/registry/issues/2920
     */
    public function testReadmeLinksToProductionInstallPage(): void
    {
        $this->assertMatchesRegularExpression(
            '#\]\(https://github\.com/elan-registry/registry/wiki/Registry-Installation-Production\)#',
            $this->read('README.md')
        );
    }

    public function testReadmeDoesNotNameOldPhpVersion(): void
    {
        $this->assertDoesNotMatchRegularExpression('/PHP\s*8\.2/i', $this->read('README.md'));
    }

    private function read(string $path): string
    {
        $this->assertFileExists(self::ROOT . '/' . $path);
        $contents = file_get_contents(self::ROOT . '/' . $path);
        $this->assertIsString($contents, "{$path} must be readable");

        return $contents;
    }

    /**
     * The text under one `## ` heading of the page, up to the next one.
     */
    private function section(string $heading): string
    {
        $found = preg_match(
            '/^## (?:\d+\.\s+)?' . preg_quote($heading, '/') . '[ \t]*\n(.*?)(?=^## |\z)/ms',
            $this->read(self::PAGE),
            $match
        );
        $this->assertSame(1, $found, self::PAGE . " must have a \"{$heading}\" section");

        return $match[1];
    }

    /**
     * A `#` line in a code block is a shell comment, not a heading.
     */
    private function withoutFences(string $markdown): string
    {
        return (string) preg_replace('/^[ \t]*(```|~~~).*?^[ \t]*\1[ \t]*$/ms', '', $markdown);
    }

    /**
     * @return list<array{0: int, 1: string}> level and text of each heading
     */
    private function headings(string $markdown): array
    {
        preg_match_all('/^(#{1,6})[ \t]+(.+?)[ \t]*$/m', $this->withoutFences($markdown), $matches, PREG_SET_ORDER);

        return array_map(static fn (array $m): array => [strlen($m[1]), $m[2]], $matches);
    }

    /**
     * Heading anchors by the GitHub rules: lower case, punctuation removed,
     * each space to a hyphen, and a number suffix for a repeated heading.
     *
     * @return list<string>
     */
    private function anchors(string $markdown): array
    {
        $seen = [];
        $anchors = [];
        foreach ($this->headings($markdown) as [, $text]) {
            $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $text);
            $slug = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{M}\p{N} _-]/u', '', mb_strtolower($text)));
            $count = $seen[$slug] ?? 0;
            $seen[$slug] = $count + 1;
            $anchors[] = $count === 0 ? $slug : "{$slug}-{$count}";
        }

        return $anchors;
    }
}
