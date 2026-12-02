<?php
namespace EdsUpdater;

use RuntimeException;

final class Maintenance
{
    public function __construct(private string $root, private string $baseUrl) {}

    public function enable(string $token, string $original): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new RuntimeException('Invalid maintenance token.');
        }
        // These rules precede the host rules and also cover requests for existing PHP files.
        // Only the internal health request may reach the newly installed application.
        $rules = "# EDS Updater temporary maintenance\nRewriteEngine On\n"
            . "RewriteCond %{HTTP:X-EDS-Update} !=" . $token . "\n"
            . "RewriteRule ^ - [R=503,L]\n"
            . "ErrorDocument 503 \"Motherboard maintenance - EDS-" . substr($token, 0, 16) . "\"\n";
        Files::write($this->root . '/.htaccess', $rules . $original, 0644);
    }

    public function verify(string $token): void
    {
        [$status, $body] = $this->request('/index.php?eds-maintenance-probe=' . bin2hex(random_bytes(6)));
        if ($status !== 503 || !str_contains($body, 'EDS-' . substr($token, 0, 16))) {
            throw new RuntimeException('Maintenance protection could not be verified. Apache with working .htaccess and loopback HTTP access is required.');
        }
    }

    public function health(string $token, string $version): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            [$status, $body] = $this->request('/eds-updater/health', $token);
            $data = json_decode($body, true);
            if ($status === 200 && is_array($data) && ($data['version'] ?? null) === $version && ($data['ok'] ?? false) === true) {
                return;
            }
            // Core's migration page returns 503 once, then reloads on the next request.
            if ($status !== 503) {
                break;
            }
        }
        throw new RuntimeException('New-version health check failed. Maintenance stays enabled; restore files AND database using the private backup.');
    }

    public function disable(string $original, int $mode): void
    {
        Files::write($this->root . '/.htaccess', $original, $mode);
    }

    private function request(string $path, ?string $token = null): array
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        $handle = curl_init($url);
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => array_merge(['Cache-Control: no-cache'], $token === null ? [] : ['X-EDS-Update: ' . $token]),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            if (curl_exec($handle) === false) {
                throw new RuntimeException('The server cannot reach its own configured BASE_URL.');
            }
            return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body];
        } finally {
            curl_close($handle);
        }
    }
}
