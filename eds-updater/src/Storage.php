<?php
namespace EdsUpdater;

use RuntimeException;

final class Storage
{
    public const RULES = "# EDS Updater storage: deny all direct HTTP access.\nRequire all denied\n";
    public const INDEX = "<?php\nhttp_response_code(403);\nheader('Cache-Control: no-store');\nexit;\n";
    public readonly string $path;
    private readonly string $root;
    private readonly string $documentRoot;
    private readonly bool $internal;

    public function __construct(string $root, string $documentRoot, private string $baseUrl, ?string $configured = null)
    {
        $this->root = realpath($root) ?: throw new RuntimeException('Invalid installation path.');
        $this->documentRoot = realpath($documentRoot) ?: throw new RuntimeException('Cannot determine web document root.');
        $this->internal = $configured === null;
        if (!$this->internal) {
            // Existing explicit private paths remain supported, with the original confinement checks.
            $this->path = Files::storage($this->root, $this->documentRoot, $configured);
            return;
        }
        $this->path = Files::safePath($this->root, 'modules/eds-updater/storage');
        // No cache, manifest, database dump, or downloaded package is written here yet.
        Files::directory($this->path);
    }

    public function validate(): void
    {
        if (!$this->internal) { return; }
        $this->protect();
        $this->verifyHttp();
        Files::lock($this->path, function (): void {
            $ownerFile = $this->path . '/installation.json';
            if (is_file($ownerFile)) {
                $owner = Files::readJson($ownerFile);
                if (($owner['root'] ?? '') !== $this->root || ($owner['artifact_format'] ?? null) !== 2) {
                    throw new RuntimeException('Storage belongs to another installation or has an unsupported format.');
                }
                return;
            }
            $legacy = dirname($this->root) . '/.eds-updater-' . substr(hash('sha256', $this->root), 0, 12);
            $migrated = $this->importLegacy($legacy);
            // Written last, so an interrupted copy is retried and checked rather than silently accepted.
            Files::json($ownerFile, ['root' => $this->root, 'artifact_format' => 2, 'migrated_from' => $migrated ? $legacy : null]);
        });
    }

    private function protect(): void
    {
        Files::safePath($this->root, 'modules/eds-updater/storage');
        if (!is_writable($this->path) || !chmod($this->path, 0700)) {
            throw new RuntimeException(self::message('eds_updater.storage_not_writable'));
        }
        foreach (['.htaccess' => self::RULES, 'index.php' => self::INDEX] as $name => $contents) {
            $file = Files::safePath($this->path, $name);
            if (!is_file($file) || Files::read($file) !== $contents) {
                Files::write($file, $contents, 0644);
            }
        }
    }

    private function verifyHttp(): void
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP cURL is required.');
        }
        $url = parse_url($this->baseUrl);
        if (!$url || !in_array($url['scheme'] ?? '', ['http', 'https'], true) || empty($url['host'])
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new RuntimeException('Invalid BASE_URL for storage verification.');
        }
        $id = 'probe-' . bin2hex(random_bytes(16));
        $directory = $this->path . '/' . $id;
        $token = bin2hex(random_bytes(32));
        $names = ['test.sql', 'test.zip', 'test.json', 'test.php', 'nested/test.txt'];
        try {
            foreach ($names as $name) {
                $contents = $name === 'test.php' ? '<?php http_response_code(200); echo ' . var_export($token, true) . ';' : $token;
                Files::write($directory . '/' . $name, $contents, 0644, 0755);
            }
            foreach ($names as $name) {
                $probeUrl = rtrim($this->baseUrl, '/') . '/modules/eds-updater/storage/' . $id . '/' . $name;
                [$status, $body] = $this->request($probeUrl);
                if ($status !== 403 || str_contains($body, $token)) {
                    throw new RuntimeException(self::message('eds_updater.storage_unprotected'));
                }
            }
        } finally {
            foreach ($names as $name) {
                if (is_file($directory . '/' . $name)) { unlink($directory . '/' . $name); }
            }
            if (is_dir($directory . '/nested')) { rmdir($directory . '/nested'); }
            if (is_dir($directory)) { rmdir($directory); }
        }
    }

    private function request(string $url): array
    {
        $handle = curl_init($url);
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Cache-Control: no-cache, no-store'],
            CURLOPT_USERAGENT => 'EDS-Updater/0.2.0 storage-check',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            if (curl_exec($handle) === false) {
                throw new RuntimeException(self::message('eds_updater.storage_probe_failed'));
            }
            return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body];
        } finally {
            curl_close($handle);
        }
    }

    private function importLegacy(string $legacy): bool
    {
        if (!is_file($legacy . '/installation.json')) { return false; }
        if (is_link($legacy) || realpath($legacy) !== $legacy
            || $legacy === $this->documentRoot || str_starts_with($legacy . '/', $this->documentRoot . '/')) {
            throw new RuntimeException('Unsafe legacy storage path.');
        }
        return Files::lock($legacy, function () use ($legacy): bool {
            if ((Files::readJson($legacy . '/installation.json')['root'] ?? '') !== $this->root) {
                throw new RuntimeException('Legacy storage belongs to another installation.');
            }
            $status = Files::readJson($legacy . '/state.json')['status'] ?? null;
            if (in_array($status, ['prepared', 'backing_up', 'installing', 'migrating', 'recovery_required'], true)) {
                throw new RuntimeException(self::message('eds_updater.storage_pending_update'));
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($legacy, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isLink() || !$item->isFile()) {
                    throw new RuntimeException('Legacy storage contains an unsupported file.');
                }
                $relative = substr($item->getPathname(), strlen($legacy) + 1);
                if (in_array($relative, ['installation.json', 'update.lock'], true)) { continue; }
                // Old extracted files can include server configuration; copy them as inert data.
                $destination = Files::artifactPath($this->path, $relative);
                Files::copyVerified(Files::safePath($legacy, $relative), $destination);
            }
            return true;
        });
    }

    private static function message(string $key): string
    {
        return function_exists('t') ? \t($key) : $key;
    }
}
