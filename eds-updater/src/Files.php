<?php
namespace EdsUpdater;

use RuntimeException;

final class Files
{
    public static function directory(string $path, int $mode = 0700): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Symlink directory refused: ' . $path);
        }
        if (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create directory: ' . $path);
        }
    }

    public static function write(string $path, string $data, int $mode = 0600, int $directoryMode = 0700): void
    {
        self::directory(dirname($path), $directoryMode);
        if (is_link($path)) {
            throw new RuntimeException('Symlink refused: ' . $path);
        }
        $tmp = tempnam(dirname($path), '.eds-');
        if ($tmp === false) {
            throw new RuntimeException('Cannot create temporary file.');
        }
        try {
            if (file_put_contents($tmp, $data) !== strlen($data) || !chmod($tmp, $mode) || !rename($tmp, $path)) {
                throw new RuntimeException('Cannot write: ' . $path);
            }
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($path, true);
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public static function json(string $path, array $data): void
    {
        self::write($path, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public static function readJson(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        return json_decode(self::read($path), true, 64, JSON_THROW_ON_ERROR);
    }

    public static function read(string $path): string
    {
        $value = file_get_contents($path);
        if ($value === false) {
            throw new RuntimeException('Cannot read: ' . $path);
        }
        return $value;
    }

    public static function relative(string $path): bool
    {
        return $path !== '' && !preg_match('~[\\\\\x00-\x1f\x7f:]|^/|(^|/)\.{1,2}(/|$)|//~', $path);
    }

    public static function safePath(string $root, string $relative): string
    {
        if (!self::relative($relative)) {
            throw new RuntimeException('Unsafe file path.');
        }
        $path = rtrim($root, '/');
        foreach (explode('/', $relative) as $segment) {
            $path .= '/' . $segment;
            if (is_link($path)) {
                throw new RuntimeException('Symlink refused: ' . $relative);
            }
        }
        return $path;
    }

    public static function hash(string $path): ?string
    {
        if (!file_exists($path)) {
            return null;
        }
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Expected regular file: ' . $path);
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException('Cannot hash file: ' . $path);
        }
        return $hash;
    }

    // Archive payloads must not introduce active per-directory server rules.
    // Logical paths in manifests stay unchanged; only the stored names differ.
    public static function artifactPath(string $root, string $relative): string
    {
        return self::safePath($root, self::encodedArtifactName($relative));
    }

    public static function encodedArtifactName(string $relative): string
    {
        if (!self::relative($relative)) {
            throw new RuntimeException('Unsafe artifact path.');
        }
        return implode('/', array_map(static function (string $part): string {
            if (str_starts_with(strtolower($part), '.eds-stored-')) {
                throw new RuntimeException('Reserved artifact filename.');
            }
            if (in_array(strtolower($part), ['.htaccess', '.user.ini'], true) && strtolower($part) !== $part) {
                throw new RuntimeException('Ambiguous server configuration filename.');
            }
            return match ($part) {
                '.htaccess' => '.eds-stored-htaccess',
                '.user.ini' => '.eds-stored-user-ini',
                default => $part,
            };
        }, explode('/', $relative)));
    }

    public static function copyVerified(string $source, string $destination): void
    {
        $hash = self::hash($source) ?? throw new RuntimeException('Missing migration source.');
        if (file_exists($destination)) {
            if (self::hash($destination) !== $hash) {
                throw new RuntimeException('Storage migration conflict: ' . $destination);
            }
            return;
        }
        self::directory(dirname($destination));
        $temporary = tempnam(dirname($destination), '.eds-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create storage migration file.');
        }
        try {
            if (!copy($source, $temporary) || self::hash($temporary) !== $hash || !chmod($temporary, 0600)
                || !rename($temporary, $destination)) {
                throw new RuntimeException('Storage migration copy failed.');
            }
        } finally {
            if (is_file($temporary)) { unlink($temporary); }
        }
    }

    public static function storage(string $root, string $documentRoot, ?string $configured = null): string
    {
        $root = realpath($root) ?: throw new RuntimeException('Invalid installation path.');
        $documentRoot = realpath($documentRoot) ?: throw new RuntimeException('Cannot determine web document root.');
        $path = $configured ?? dirname($root) . '/.eds-updater-' . substr(hash('sha256', $root), 0, 12);
        if (!str_starts_with($path, '/') || str_contains($path, '/../')) {
            throw new RuntimeException('EDS_UPDATE_STORAGE must be an absolute private directory.');
        }
        // Check the existing ancestor before creating anything; never put backups in the web tree.
        $parent = $path;
        while (!file_exists($parent)) {
            $parent = dirname($parent);
        }
        $resolvedParent = realpath($parent);
        if ($resolvedParent === false || $resolvedParent === $documentRoot || str_starts_with($resolvedParent . '/', $documentRoot . '/')) {
            throw new RuntimeException('Set EDS_UPDATE_STORAGE in config.php to a directory outside the web document root.');
        }
        self::directory($path);
        $path = realpath($path) ?: throw new RuntimeException('Cannot resolve private storage.');
        if ($path === $documentRoot || str_starts_with($path . '/', $documentRoot . '/')) {
            throw new RuntimeException('Storage must be outside the web document root.');
        }
        if (!is_writable($path) || !chmod($path, 0700)) {
            throw new RuntimeException('Private update storage is not writable.');
        }
        $ownerFile = $path . '/installation.json';
        if (is_file($ownerFile) && (self::readJson($ownerFile)['root'] ?? '') !== $root) {
            throw new RuntimeException('This private storage belongs to another Motherboard installation.');
        }
        if (!is_file($ownerFile)) {
            self::json($ownerFile, ['root' => $root]);
        }
        return $path;
    }

    public static function lock(string $storage, callable $work): mixed
    {
        $handle = fopen($storage . '/update.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            throw new RuntimeException('Another updater operation is already running.');
        }
        try {
            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
