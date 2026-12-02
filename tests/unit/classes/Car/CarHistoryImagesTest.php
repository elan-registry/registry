<?php

declare(strict_types=1);

use ElanRegistry\Car\CarHistoryImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for CarHistoryImages (#1817).
 *
 * Uses a real temporary directory, so is_file() is the real check.
 */
#[Group('fast')]
#[Group('unit')]
final class CarHistoryImagesTest extends TestCase
{
    private const CAR_ID = 42;
    private const SIZE = 100;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/car_hist_images_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/' . self::CAR_ID, 0777, true);
    }

    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    /** Create the resized file that the page requests for a stored name. */
    private function createThumbnail(string $storedName, int $carId = self::CAR_ID): void
    {
        $dot = strrpos($storedName, '.');
        $file = substr($storedName, 0, $dot) . '-resized-' . self::SIZE . '.' . substr($storedName, $dot + 1);
        if (!is_dir($this->root . '/' . $carId)) {
            mkdir($this->root . '/' . $carId, 0777, true);
        }
        file_put_contents($this->root . '/' . $carId . '/' . $file, 'x');
    }

    /** @return list<string> */
    private function missing(?string $imageData): array
    {
        return CarHistoryImages::missingFilenames($imageData, self::CAR_ID, $this->root . '/', self::SIZE);
    }

    public function testAllPresentReturnsEmpty(): void
    {
        $this->createThumbnail('a.jpg');
        $this->createThumbnail('b.png');

        $this->assertSame([], $this->missing('["a.jpg","b.png"]'));
    }

    public function testOneMissingIsReportedInStoredOrder(): void
    {
        $this->createThumbnail('a.jpg');
        $this->createThumbnail('c.jpg');

        $this->assertSame(['b.jpg', 'd.jpg'], $this->missing('["a.jpg","b.jpg","c.jpg","d.jpg"]'));
    }

    public function testCsvFormatIsDecoded(): void
    {
        $this->createThumbnail('a.jpg');

        $this->assertSame(['b.jpg'], $this->missing('a.jpg,b.jpg'));
    }

    public function testImageDirWithoutTrailingSlashWorks(): void
    {
        $this->createThumbnail('a.jpg');

        $this->assertSame([], CarHistoryImages::missingFilenames('["a.jpg"]', self::CAR_ID, $this->root, self::SIZE));
    }

    public function testNullAndEmptyReturnEmpty(): void
    {
        $this->assertSame([], $this->missing(null));
        $this->assertSame([], $this->missing(''));
    }

    public function testWrongTypedJsonEntriesAreIgnored(): void
    {
        $this->createThumbnail('a.jpg');

        $this->assertSame([], $this->missing('["a.jpg",5,null,["x.jpg"],""]'));
    }

    /**
     * Each case pairs an unsafe name with a file in the car's folder that the
     * name would hit if the guard were missing.
     *
     * @return array<string, array{string, string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'slash'     => ['../x.jpg', '../x-resized-100.jpg'],
            'subfolder' => ['sub/x.jpg', 'sub/x-resized-100.jpg'],
            'dot dot'   => ['..', '.-resized-100.'],
            'dot'       => ['.', '-resized-100.'],
            'backslash' => ['a\\b.jpg', 'a\\b-resized-100.jpg'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function testUnsafeNamesCountAsMissing(string $name, string $trapFile): void
    {
        $dir = $this->root . '/' . self::CAR_ID . '/';
        if (!is_dir($dir . dirname($trapFile))) {
            mkdir($dir . dirname($trapFile), 0777, true);
        }
        file_put_contents($dir . $trapFile, 'x');
        file_put_contents($this->root . '/x-resized-' . self::SIZE . '.jpg', 'x');

        $this->assertSame([$name], $this->missing(json_encode([$name], JSON_THROW_ON_ERROR)));
    }

    public function testNulByteNameCountsAsMissing(): void
    {
        $this->createThumbnail('a.jpg');

        $this->assertSame(["a\0.jpg"], $this->missing(json_encode(["a\0.jpg"], JSON_THROW_ON_ERROR)));
    }

    /** @return array<string, array{string}> */
    public static function legacyNames(): array
    {
        return [
            'parentheses' => ['x(2).jpg'],
            'plus'        => ['a+b.jpg'],
            'jpeg'        => ['photo.jpeg'],
            'leading dot' => ['.jpeg'],
        ];
    }

    #[DataProvider('legacyNames')]
    public function testLegacyNamesAreFoundWhenFileExists(string $name): void
    {
        $this->createThumbnail($name);

        $this->assertSame([], $this->missing(json_encode([$name], JSON_THROW_ON_ERROR)));
    }

    public function testFileInAnotherCarsFolderDoesNotCount(): void
    {
        $this->createThumbnail('a.jpg', 99);

        $this->assertSame(['a.jpg'], $this->missing('["a.jpg"]'));
    }

    public function testOriginalFileWithoutResizedFileIsMissing(): void
    {
        file_put_contents($this->root . '/' . self::CAR_ID . '/a.jpg', 'x');

        $this->assertSame(['a.jpg'], $this->missing('["a.jpg"]'));
    }
}
