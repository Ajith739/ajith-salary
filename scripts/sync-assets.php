<?php
/**
 * Syncs authoritative frontend assets from public/assets/ to assets/.
 * Usage: php scripts/sync-assets.php
 */
$src = dirname(__DIR__) . '/public/assets';
$dst = dirname(__DIR__) . '/assets';

if (!is_dir($src)) {
    fwrite(STDERR, "Source directory not found: {$src}\n");
    exit(1);
}

$removeDir = function (string $dir) use (&$removeDir): void {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        is_dir($path) ? $removeDir($path) : unlink($path);
    }
    rmdir($dir);
};

$copyDir = function (string $from, string $to) use (&$copyDir): void {
    if (!is_dir($to)) {
        mkdir($to, 0755, true);
    }
    foreach (scandir($from) as $item) {
        if ($item === '.' || $item === '..') continue;
        $srcPath = $from . DIRECTORY_SEPARATOR . $item;
        $dstPath = $to . DIRECTORY_SEPARATOR . $item;
        if (is_dir($srcPath)) {
            $copyDir($srcPath, $dstPath);
        } else {
            copy($srcPath, $dstPath);
        }
    }
};

$removeDir($dst);
$copyDir($src, $dst);
echo "Synced public/assets -> assets successfully.\n";
