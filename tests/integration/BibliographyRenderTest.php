<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PhpBuiltinServer;

/**
 * Render docs/reference/bibliography.php under `php -S` and check it.
 *
 * The bibliography page owns the book data. The pages that cite a book link to
 * bibliography.php#<id> and carry no ISBN, publisher or store link of their own.
 */
#[Group('integration')]
#[Group('page-metadata')]
final class BibliographyRenderTest extends IntegrationTestCase
{
    /** @var list<string> */
    private const DB_ENV_VARS = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'];

    private const BIBLIOGRAPHY_PATH = '/docs/reference/bibliography.php';
    private const PAGE_KEY = 'docs/reference/bibliography.php';
    private const ISBN = '0-947981-95-0';

    private static ?PhpBuiltinServer $server = null;
    private static string $projectRoot = '';

    private bool $addedPageRow = false;

    /** @var array{status: int, body: string}|null One render, shared by the tests of a class run */
    private static ?array $bibliographyResponse = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$projectRoot = dirname(__DIR__, 2);
    }

    public static function tearDownAfterClass(): void
    {
        self::$bibliographyResponse = null;
        self::$server?->stop();
        self::$server = null;

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDatabase();

        $this->exposeTestDatabaseToEnvironment();
        self::$server ??= PhpBuiltinServer::start(self::$projectRoot, self::routerBody());

        // The page must be public. A page without a pages row is private.
        $existing = $this->db->query('SELECT id FROM pages WHERE page = ?', [self::PAGE_KEY])->first();
        if (!is_object($existing)) {
            $this->db->insert('pages', ['page' => self::PAGE_KEY, 'private' => 0]);
            $this->assertFalse($this->db->error(), 'Test setup: ' . $this->db->errorString());
            $this->addedPageRow = true;
        }
    }

    protected function tearDown(): void
    {
        if ($this->databaseConnected && $this->addedPageRow) {
            $this->db->query('DELETE FROM pages WHERE page = ?', [self::PAGE_KEY]);
        }

        foreach (self::DB_ENV_VARS as $var) {
            putenv($var);
        }

        parent::tearDown();
    }

    private static function routerBody(): string
    {
        $root = var_export(self::$projectRoot, true);
        $pages = var_export([self::BIBLIOGRAPHY_PATH], true);

        return <<<PHP
        require {$root} . '/vendor/autoload.php';
        \\Dotenv\\Dotenv::createMutable({$root}, '.env.test.local')->load();
        \$routerPath = (string) parse_url((string) (\$_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (!in_array(\$routerPath, {$pages}, true)) {
            http_response_code(404);
            return;
        }
        chdir(dirname({$root} . \$routerPath));
        require {$root} . \$routerPath;
        PHP;
    }

    private function exposeTestDatabaseToEnvironment(): void
    {
        foreach (self::DB_ENV_VARS as $var) {
            $value = $_ENV[$var] ?? getenv($var);
            if ($value !== false && $value !== '') {
                putenv("$var=$value");
            }
        }
    }

    /**
     * @return array{status: int, body: string}
     */
    private function get(string $path): array
    {
        $ch = curl_init(self::$server->url($path));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Host: localhost:' . self::$server->port()],
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            throw new RuntimeException('curl request to ' . $path . ' failed: ' . curl_error($ch));
        }

        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return ['status' => $status, 'body' => substr((string) $response, $headerSize)];
    }

    /**
     * @return array{status: int, body: string}
     */
    private function bibliography(): array
    {
        return self::$bibliographyResponse ??= $this->get(self::BIBLIOGRAPHY_PATH);
    }

    /**
     * Read a source file of the project. The citing pages need a full DB-backed
     * page to render, so the tests that use this check the link and string text
     * in their source.
     */
    private function source(string $relativePath): string
    {
        $contents = file_get_contents(self::$projectRoot . '/' . $relativePath);
        $this->assertIsString($contents, 'Test setup: cannot read ' . $relativePath);

        return $contents;
    }

    /**
     * Read the `$name = '...';` string that a page sets.
     */
    private function pageVariable(string $name): string
    {
        $source = $this->source('docs/reference/bibliography.php');
        $found = preg_match('~^\$' . $name . " = '((?:[^'\\\\]|\\\\.)*)';~m", $source, $m);
        $this->assertSame(1, $found, 'bibliography.php must set $' . $name);

        return stripslashes($m[1]);
    }

    /**
     * @return list<string> The fragments of each bibliography.php#<id> link in a source text
     */
    private function bibliographyFragments(string $source): array
    {
        preg_match_all('~bibliography\.php#([A-Za-z0-9_-]+)~', $source, $matches);

        return $matches[1];
    }

    /**
     * @return list<string> The id attribute values in rendered HTML
     */
    private function elementIds(string $html): array
    {
        preg_match_all('~\sid="([^"]+)"~', $html, $matches);

        return $matches[1];
    }

    /**
     * Return the card of one entry, from its id attribute to the next card id or the end.
     */
    private function entryMarkup(string $html, string $id): string
    {
        $start = strpos($html, 'id="' . $id . '"');
        $this->assertNotFalse($start, 'The page must have an entry with id ' . $id);
        $end = strpos($html, '<div class="card border-left-primary', $start + 1);

        return $end === false ? substr($html, $start) : substr($html, $start, $end - $start);
    }

    // ------------------------------------------------------------------
    // The entries
    // ------------------------------------------------------------------

    public function testBibliographyRendersEachEntryWithIdAuthorsCiteTitlePublisherAndYear(): void
    {
        $response = $this->bibliography();

        $this->assertSame(200, $response['status'], 'The bibliography page must render');
        $entry = $this->entryMarkup($response['body'], 'robinshaw-ross');
        $this->assertStringContainsString('Robinshaw, Paul, and Christopher Ross', $entry);
        $this->assertMatchesRegularExpression(
            '~<cite>Authentic Lotus Elan &amp; Plus 2 1962-1974</cite>~',
            $entry
        );
        $this->assertStringContainsString('Motor Racing Publications', $entry);
        $this->assertStringContainsString('1995', $entry);
        $this->assertStringContainsString('ISBN ' . self::ISBN, $entry);
    }

    // ------------------------------------------------------------------
    // Head metadata
    // ------------------------------------------------------------------

    public function testBibliographyTitleAndMetaDescriptionMatchThePageVariables(): void
    {
        $html = $this->bibliography()['body'];

        $this->assertSame(1, preg_match('~<title>(.*?)</title>~s', $html, $title), 'The page must have a <title>');
        $this->assertSame(
            1,
            preg_match('~<meta name="description" content="([^"]*)">~', $html, $description),
            'The page must have a meta description'
        );
        $this->assertStringContainsString(
            $this->pageVariable('pageTitle'),
            html_entity_decode(trim($title[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
        $this->assertSame(
            $this->pageVariable('pageDescription'),
            html_entity_decode($description[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
    }

    // ------------------------------------------------------------------
    // The pages that link to or cite the bibliography
    // ------------------------------------------------------------------

    public function testReferenceIndexLinksToTheBibliography(): void
    {
        $this->assertMatchesRegularExpression(
            "~'url'\s*=>\s*'bibliography\.php'~",
            $this->source('docs/reference/index.php')
        );
    }

    public function testChassisValidationLinksToTheEntryAndCarriesNoBookDetails(): void
    {
        $source = $this->source('docs/reference/chassis-validation.php');

        $this->assertContains('robinshaw-ross', $this->bibliographyFragments($source));
        $this->assertStringNotContainsString(self::ISBN, $source);
        $this->assertStringNotContainsString('Motor Racing Publications', $source);
        $this->assertStringNotContainsString('ref-robinshaw-ross', $source);
    }

    public function testRootIndexLinksToTheEntryAndHasNoStoreLink(): void
    {
        $source = $this->source('index.php');

        $this->assertContains('robinshaw-ross', $this->bibliographyFragments($source));
        $this->assertStringNotContainsString('dp/0947981950', $source);
    }

    // ------------------------------------------------------------------
    // Links resolve to an entry id
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function citingPageProvider(): array
    {
        return [
            'chassis-validation' => ['docs/reference/chassis-validation.php'],
            'home page' => ['index.php'],
        ];
    }

    #[DataProvider('citingPageProvider')]
    public function testEveryBibliographyLinkOnACitingPageResolvesToAnEntryId(string $page): void
    {
        $ids = $this->elementIds($this->bibliography()['body']);
        $fragments = $this->bibliographyFragments($this->source($page));

        $this->assertNotEmpty($fragments, $page . ' must link to the bibliography');
        foreach ($fragments as $fragment) {
            $this->assertContains($fragment, $ids, $page . ' links to a missing entry: ' . $fragment);
        }
    }
}
