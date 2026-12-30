<?php

/**
 * unzip stub for SetupScriptTest, because the app container has no unzip.
 * It supports only the two calls of scripts/setup.sh:
 *   unzip -Z1 <zip>
 *   unzip -qo <zip> [-x <pattern>] -d <dir>
 */

declare(strict_types=1);

$args = array_slice($_SERVER['argv'], 1);
file_put_contents(getenv('SETUP_STUB_STATE') . '/calls.log', 'unzip ' . implode(' ', $args) . "\n", FILE_APPEND);

$zip = new ZipArchive();
if ($zip->open($args[1], ZipArchive::RDONLY) !== true) {
    fwrite(STDERR, "unzip: cannot find the central directory\n");
    exit(9);
}

$exclude = null;
$target = '';
for ($i = 2; $i < count($args); $i += 2) {
    if ($args[$i] === '-x') {
        $exclude = $args[$i + 1];
    } elseif ($args[$i] === '-d') {
        $target = $args[$i + 1];
    }
}

for ($index = 0; $index < $zip->numFiles; $index++) {
    $name = (string) $zip->getNameIndex($index);
    if ($args[0] === '-Z1') {
        echo $name, "\n";
        continue;
    }
    if (($exclude !== null && fnmatch($exclude, $name)) || str_ends_with($name, '/')) {
        continue;
    }
    $path = $target . '/' . $name;
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    $system = 0;
    $attributes = 0;
    $zip->getExternalAttributesIndex($index, $system, $attributes);
    if ($system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
        symlink((string) $zip->getFromIndex($index), $path);
        continue;
    }
    file_put_contents($path, (string) $zip->getFromIndex($index));
}
