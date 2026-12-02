<?php

declare(strict_types=1);

namespace ElanRegistry\Car;

/**
 * CarHistoryImages - find history image names whose file is gone (#1817)
 *
 * A `cars_hist.image` snapshot lists photos that existed when the row was
 * written. Some of those files were removed later. The history panel uses
 * this list to show a placeholder in place of a broken image.
 *
 * @package ElanRegistry\Car
 * @see https://github.com/elan-registry/registry/issues/1817
 */
final class CarHistoryImages
{
    /**
     * List the stored image names that have no thumbnail file on disk.
     *
     * The file checked is the one `load_picture()` in imagedisplay.js
     * requests: `<name>-resized-<size>.<ext>`, split at the last dot. A name
     * with no dot cannot be saved (isSafeFilename() needs an extension), so
     * the check for it does not copy the browser's result.
     *
     * A name with a path separator, a NUL byte, or a dot-only name is
     * reported as missing and never reaches the filesystem. This guard is
     * not isSafeFilename(): that check is too strict for legacy names such as
     * `x(2).jpg` or `a+b.jpg`, and those files exist on disk.
     *
     * @param string|null $imageData     Raw `cars_hist.image` value (JSON or CSV).
     * @param int         $carId         Car that owns the photo folder.
     * @param string      $imageDir      Image root, with or without a trailing slash.
     * @param int         $thumbnailSize Thumbnail size the page requests.
     * @return list<string> Missing names as stored, in stored order.
     */
    public static function missingFilenames(
        ?string $imageData,
        int $carId,
        string $imageDir,
        int $thumbnailSize
    ): array {
        $carDir = rtrim($imageDir, '/') . '/' . $carId . '/';
        $missing = [];

        foreach (CarImageProcessor::storedImageFilenames($imageData) as $name) {
            if (!self::isPathSafe($name) || !is_file($carDir . self::thumbnailName($name, $thumbnailSize))) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * Check that a name cannot leave the car's photo folder.
     */
    private static function isPathSafe(string $name): bool
    {
        return $name !== '.'
            && $name !== '..'
            && strpbrk($name, "/\\\0") === false;
    }

    /**
     * Build the resized file name, splitting at the last dot like the browser
     * code. For a name with no dot the browser builds a different name; the
     * page then relies on its error listener.
     */
    private static function thumbnailName(string $name, int $size): string
    {
        $dot = strrpos($name, '.');
        if ($dot === false) {
            return $name . '-resized-' . $size . '.' . $name;
        }

        return substr($name, 0, $dot) . '-resized-' . $size . '.' . substr($name, $dot + 1);
    }
}
