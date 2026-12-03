<?php
namespace EdsUpdater;

use RuntimeException;
use ZipArchive;

final class Package
{
    public static function extract(string $archive, string $destination, string $expectedVersion): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZIP extension is required.');
        }
        Files::directory($destination);
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new RuntimeException('Invalid ZIP archive.');
        }
        $manifest = [];
        $seen = [];
        $top = null;
        $bytes = 0;
        try {
            if ($zip->numFiles > 15000) {
                throw new RuntimeException('Too many files in release archive.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'];
                $trimmed = rtrim($name, '/');
                if (!Files::relative($trimmed) || isset($seen[strtolower($trimmed)])) {
                    throw new RuntimeException('Unsafe or duplicate ZIP path.');
                }
                $seen[strtolower($trimmed)] = true;
                $parts = explode('/', $name, 3);
                $top ??= $parts[0];
                if ($parts[0] !== $top) {
                    throw new RuntimeException('Release must contain one top-level directory.');
                }
                $zip->getExternalAttributesIndex($i, $opsys, $attributes);
                $type = ($attributes >> 16) & 0170000;
                if ($opsys === ZipArchive::OPSYS_UNIX && !in_array($type, [0, 0100000, 0040000], true)) {
                    throw new RuntimeException('ZIP links and special files are not allowed.');
                }
                $bytes += $entry['size'];
                if ($bytes > 256 * 1024 * 1024 || $entry['size'] > 32 * 1024 * 1024) {
                    throw new RuntimeException('Release archive exceeds size limits.');
                }
                if (str_ends_with($name, '/') || ($parts[1] ?? '') !== 'public_html' || empty($parts[2])) {
                    continue;
                }
                $relative = $parts[2];
                $content = $zip->getFromIndex($i);
                if ($content === false || strlen($content) !== $entry['size']) {
                    throw new RuntimeException('Incomplete archive entry.');
                }
                // Parse for the actual host PHP version without executing release code.
                if (str_ends_with($relative, '.php')) {
                    token_get_all($content, TOKEN_PARSE);
                }
                Files::write(Files::artifactPath($destination, $relative), $content);
                $manifest[$relative] = hash('sha256', $content);
            }
        } finally {
            $zip->close();
        }
        foreach (['index.php', 'version.php', 'core/Schema.php', 'core/MigrationManager.php', 'core/ModuleLoader.php', 'config.sample.php', 'lang/en-us.php', '.htaccess'] as $required) {
            if (!isset($manifest[$required])) {
                throw new RuntimeException('Incomplete Motherboard package: ' . $required);
            }
        }
        $versionFile = Files::read($destination . '/version.php');
        if (!preg_match('/\$version\s*=\s*[\'\"]([0-9.]+)[\'\"]\s*;/', $versionFile, $match) || $match[1] !== $expectedVersion) {
            throw new RuntimeException('Archive version does not match the selected release.');
        }
        $index = Files::read($destination . '/index.php');
        if (!preg_match('/version_compare\(PHP_VERSION,\s*[\'\"]([0-9.]+)[\'\"],\s*[\'\"]<[\'\"]\)/', $index, $match)) {
            throw new RuntimeException('Cannot determine PHP requirement; manual review is needed.');
        }
        if (version_compare(PHP_VERSION, $match[1], '<')) {
            throw new RuntimeException('The release requires PHP ' . $match[1] . ' or newer.');
        }
        ksort($manifest);
        return $manifest;
    }

    private static function managed(string $path): bool
    {
        if (in_array($path, ['config.php', '.htaccess', '.user.ini', '.gitignore'], true)
            || str_starts_with($path, 'attachments/') || str_starts_with($path, 'modules/eds-updater/')) {
            return false;
        }
        $first = explode('/', $path)[0];
        if (!in_array($first, ['assets', 'controllers', 'core', 'database', 'lang', 'models', 'modules', 'vendors', 'views', 'index.php', 'version.php', 'config.sample.php', 'robots.txt'], true)) {
            throw new RuntimeException('Unknown release path needs review: ' . $path);
        }
        return true;
    }

    public static function plan(string $root, array $old, array $new): array
    {
        // Server rules are installation-specific. Never silently omit upstream changes.
        foreach (['.htaccess', '.user.ini'] as $serverFile) {
            if (($old[$serverFile] ?? null) !== ($new[$serverFile] ?? null)) {
                throw new RuntimeException('Server configuration changed upstream (' . $serverFile . '); this release needs a manual update.');
            }
        }
        $oldModules = [];
        foreach (array_keys($old) as $path) {
            if (preg_match('~^modules/([^/]+)/~', $path, $match)) {
                $oldModules[$match[1]] = true;
            }
        }
        $changes = [];
        $conflicts = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $path) {
            if (!self::managed($path)) {
                continue;
            }
            $target = Files::safePath($root, $path);
            if (preg_match('~^modules/([^/]+)/~', $path, $match) && !isset($oldModules[$match[1]]) && is_dir($root . '/modules/' . $match[1])) {
                $conflicts[] = $path . ' (new bundled module conflicts with a local module)';
                continue;
            }
            $before = $old[$path] ?? null;
            $after = $new[$path] ?? null;
            $actual = Files::hash($target);
            if ($actual !== $before) {
                $conflicts[] = $path;
                continue;
            }
            if ($before !== $after) {
                $parent = dirname($target);
                while (!file_exists($parent)) {
                    $parent = dirname($parent);
                }
                if (!is_writable($parent) || (file_exists($target) && !is_writable($target))) {
                    $conflicts[] = $path . ' (not writable)';
                    continue;
                }
                $changes[$path] = ['before' => $before, 'after' => $after];
            }
        }
        // The displayed version changes last.
        if (isset($changes['version.php'])) {
            $version = $changes['version.php'];
            unset($changes['version.php']);
            $changes['version.php'] = $version;
        }
        return ['changes' => $changes, 'conflicts' => array_values(array_unique($conflicts))];
    }

    public static function verify(string $root, array $manifest): void
    {
        foreach ($manifest as $path => $hash) {
            if (Files::hash(Files::artifactPath($root, $path)) !== $hash) {
                throw new RuntimeException('File changed since preparation: ' . $path);
            }
        }
    }
}
