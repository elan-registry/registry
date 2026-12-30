<?php

declare(strict_types=1);

use ElanRegistry\Exceptions\ImageProcessingException;
use ElanRegistry\Resize;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use PHPUnit\Framework\Attributes\Group;

/**
 * EXIF orientation correction and EXIF removal in the Resize class.
 */
class ImageOrientationTest extends TestCase
{
    private $outputDir;

    protected function setUp(): void
    {
        $this->outputDir = __DIR__ . '/output/orientation/';

        // Create output directory if it doesn't exist
        if (!is_dir($this->outputDir)) {
            mkdir($this->outputDir, 0755, true);
        }
    }

    protected function tearDown(): void
    {
        // Clean up output files
        if (is_dir($this->outputDir)) {
            $files = glob($this->outputDir . '*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: bool, 3: string, 4: string}>
     */
    public static function resizeWithoutExifProvider(): array
    {
        return [
            'jpeg with red stripe resizes without EXIF data' => [100, 50, true, 'jpg', 'test_normal'],
            'plain jpeg resizes without EXIF data'           => [100, 100, false, 'jpg', 'no_exif'],
            'png resizes with no EXIF orientation step'      => [100, 100, false, 'png', 'test'],
        ];
    }

    /**
     * Resize must process a synthetic image that has no EXIF data. PNG has no
     * EXIF orientation step, so its row checks that path too.
     */
    #[Group('fast')]
    #[DataProvider('resizeWithoutExifProvider')]
    public function testResizeHandlesImageWithoutExif(
        int $width,
        int $height,
        bool $redStripe,
        string $format,
        string $stem
    ): void {
        $testImage = imagecreate($width, $height);
        $white = imagecolorallocate($testImage, 255, 255, 255);
        imagefill($testImage, 0, 0, $white);
        if ($redStripe) {
            $red = imagecolorallocate($testImage, 255, 0, 0);
            imagefilledrectangle($testImage, 0, 0, 20, $height, $red);
        }

        $testFile = $this->outputDir . $stem . '.' . $format;
        if ($format === 'png') {
            imagepng($testImage, $testFile);
        } else {
            imagejpeg($testImage, $testFile, 90);
        }

        $this->assertFileExists($testFile, 'Test image should be created');

        $resize = new Resize($testFile);
        $resize->resizeImage(intdiv($width, 2), intdiv($height, 2), 'exact');

        $resizedFile = $this->outputDir . $stem . '_resized.' . $format;
        $resize->saveImage($resizedFile, 80);

        $this->assertFileExists($resizedFile, 'Resized image should be created');
    }

    /**
     * Displayed quadrants (top-left, top-right, bottom-left, bottom-right) for
     * each EXIF orientation of a stored image that reads red, green, blue, yellow.
     *
     * @return array<string, array{0: int, 1: list<string>}>
     */
    public static function exifOrientationProvider(): array
    {
        return [
            '1 normal'            => [1, ['red', 'green', 'blue', 'yellow']],
            '2 mirror horizontal' => [2, ['green', 'red', 'yellow', 'blue']],
            '3 rotate 180'        => [3, ['yellow', 'blue', 'green', 'red']],
            '4 mirror vertical'   => [4, ['blue', 'yellow', 'red', 'green']],
            '5 transpose'         => [5, ['red', 'blue', 'green', 'yellow']],
            '6 rotate 90 CW'      => [6, ['blue', 'red', 'yellow', 'green']],
            '7 transverse'        => [7, ['yellow', 'green', 'blue', 'red']],
            '8 rotate 90 CCW'     => [8, ['green', 'yellow', 'red', 'blue']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[Group('fast')]
    #[DataProvider('exifOrientationProvider')]
    public function testExifOrientationIsAppliedAndRemoved(int $orientation, array $expected): void
    {
        $source = $this->writeOrientedJpeg($orientation);
        // Orientations 5 to 8 turn the image by a quarter, so the sides change place.
        [$width, $height] = $orientation >= 5 ? [32, 64] : [64, 32];

        $resize = new Resize($source);
        $resize->resizeImage($width, $height, 'exact');
        $output = $this->outputDir . 'oriented.jpg';
        $resize->saveImage($output, 100);

        $image = imagecreatefromjpeg($output);
        $this->assertSame([$width, $height], [imagesx($image), imagesy($image)]);

        $actual = [];
        foreach ([[1, 1], [3, 1], [1, 3], [3, 3]] as [$x, $y]) {
            $actual[] = $this->colourName($image, intdiv($width * $x, 4), intdiv($height * $y, 4));
        }
        $this->assertSame($expected, $actual);

        $exif = @exif_read_data($output);
        $this->assertArrayNotHasKey('Orientation', $exif ?: [], 'The saved image must not keep EXIF data');
    }

    /** Writes a 64x32 four-colour JPEG with an EXIF APP1 segment for the orientation. */
    private function writeOrientedJpeg(int $orientation): string
    {
        $image = imagecreatetruecolor(64, 32);
        imagefilledrectangle($image, 0, 0, 31, 15, 0xFF0000);
        imagefilledrectangle($image, 32, 0, 63, 15, 0x00FF00);
        imagefilledrectangle($image, 0, 16, 31, 31, 0x0000FF);
        imagefilledrectangle($image, 32, 16, 63, 31, 0xFFFF00);

        ob_start();
        imagejpeg($image, null, 100);
        $jpeg = (string) ob_get_clean();

        // Little-endian TIFF with one IFD entry: tag 0x0112 (Orientation), type SHORT.
        $tiff = 'II' . pack('vVv', 42, 8, 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
        $payload = "Exif\0\0" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        $path = $this->outputDir . "orientation_{$orientation}.jpg";
        file_put_contents($path, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));
        $this->assertSame($orientation, exif_read_data($path)['Orientation'] ?? null, 'Fixture must carry the tag');

        return $path;
    }

    private function colourName(GdImage $image, int $x, int $y): string
    {
        $rgb = imagecolorat($image, $x, $y);
        [$r, $g, $b] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];

        return match (true) {
            $r > 128 && $g > 128 => 'yellow',
            $r > 128             => 'red',
            $g > 128             => 'green',
            $b > 128             => 'blue',
            default              => "rgb($r,$g,$b)",
        };
    }

    /**
     * Test that an unhandled file extension throws ImageProcessingException
     */
    #[Group('fast')]
    public function testUnhandledExtensionThrowsImageProcessingException(): void
    {
        $testFile = $this->outputDir . 'test.webp';
        file_put_contents($testFile, 'not a real image');

        $this->expectException(ImageProcessingException::class);

        new Resize($testFile);
    }

    /**
     * Test that a corrupt file with a recognized extension throws ImageProcessingException
     */
    #[Group('fast')]
    public function testCorruptRecognizedExtensionThrowsImageProcessingException(): void
    {
        $testFile = $this->outputDir . 'corrupt.jpg';
        file_put_contents($testFile, 'this is not valid jpeg data');

        $this->expectException(ImageProcessingException::class);

        new Resize($testFile);
    }
}
