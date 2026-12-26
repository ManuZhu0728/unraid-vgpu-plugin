<?php
declare(strict_types=1);

namespace Vgpu;

/** Run from the native post-hook, after Unraid has registered the new PLG. */
final class PluginPackageCleanup
{
    private static function version(string $filename): ?string
    {
        if (!preg_match('/^unraid-vgpu-manager-(([0-9]{4})\.([0-9]{2})\.([0-9]{2})\.[1-9][0-9]*)-noarch-1\.txz$/D', $filename, $parts) ||
            !checkdate((int)$parts[3], (int)$parts[4], (int)$parts[2])) return null;
        return $parts[1];
    }

    public static function run(Paths $paths): int
    {
        $directory = $paths->configDir;
        $definition = $directory . '.plg';
        $registration = $paths->path('/var/log/plugins/unraid-vgpu-manager.plg');
        $records = glob($paths->path('/var/lib/pkgtools/packages/unraid-vgpu-manager-*-noarch-1'));
        if (realpath($directory) !== $directory || !is_dir($directory) ||
            !is_file($definition) || is_link($definition) || @readlink($registration) !== $definition ||
            !$records || count($records) !== 1 || is_link($records[0]) || !is_file($records[0])) {
            throw new \RuntimeException('Cannot confirm the installed plugin');
        }

        // An empty hook error alone does not prove that the flash copy was updated.
        // Match the exact FILE and MD5 emitted by both variants of build-plugin.py.
        $name = basename($records[0]) . '.txz';
        $current = self::version($name);
        $file = $directory . '/' . $name;
        $plg = @file_get_contents($definition);
        if ($current === null || $plg === false || !str_ends_with(rtrim($plg), '</PLUGIN>') ||
            !str_contains($plg, ' version="' . $current . '"') ||
            !str_contains($plg, '<FILE Name="/boot/config/plugins/unraid-vgpu-manager/' . $name . '"') ||
            is_link($file) || !is_file($file) || ($md5 = @md5_file($file)) === false ||
            !str_contains($plg, '<MD5>' . $md5 . '</MD5>')) {
            throw new \RuntimeException('Plugin definition and installed package do not match');
        }

        $removed = 0;
        foreach (new \FilesystemIterator($directory) as $entry) {
            $version = self::version($entry->getFilename());
            if ($version === null || !version_compare($version, $current, '<') ||
                $entry->isLink() || !$entry->isFile()) continue;
            if (!@unlink($entry->getPathname())) throw new \RuntimeException('Cannot remove old plugin package');
            ++$removed;
        }
        return $removed;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/Paths.php';
    try {
        $removed = PluginPackageCleanup::run(new Paths());
        if ($removed) echo "unraid-vgpu-manager: removed $removed old plugin package(s).\n";
    } catch (\Throwable) {
        exit(1);
    }
}
