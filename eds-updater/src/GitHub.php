<?php
namespace EdsUpdater;

use RuntimeException;

final class GitHub
{
    private const API = 'https://api.github.com/repos/michaelstaake/Motherboard/';

    public static function version(string $value): string
    {
        if (!preg_match('/^v?([0-9]{2}\.[0-9]{1,6})$/D', $value, $match)) {
            throw new RuntimeException('Unsupported Motherboard version format.');
        }
        return $match[1];
    }

    public function latest(): array
    {
        $release = $this->json(self::API . 'releases/latest');
        if (!empty($release['draft']) || !empty($release['prerelease'])) {
            throw new RuntimeException('Only stable releases can be installed.');
        }
        $version = self::version((string) ($release['tag_name'] ?? ''));
        return [
            'version' => $version,
            'tag' => (string) $release['tag_name'],
            'notes' => substr((string) ($release['body'] ?? ''), 0, 30000),
            'published' => (string) ($release['published_at'] ?? ''),
            'url' => 'https://github.com/michaelstaake/Motherboard/releases/tag/' . rawurlencode($release['tag_name']),
        ];
    }

    public function commit(string $tag): string
    {
        self::version($tag);
        $result = $this->json(self::API . 'commits/' . rawurlencode($tag));
        $sha = $result['sha'] ?? '';
        if (!is_string($sha) || !preg_match('/^[a-f0-9]{40}$/D', $sha)) {
            throw new RuntimeException('GitHub did not return a valid commit.');
        }
        return $sha;
    }

    public function download(string $sha, string $destination): void
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) {
            throw new RuntimeException('Invalid release commit.');
        }
        $this->request('https://codeload.github.com/michaelstaake/Motherboard/zip/' . $sha, $destination, 64 * 1024 * 1024, 90);
    }

    private function json(string $url): array
    {
        return json_decode($this->request($url, null, 2 * 1024 * 1024, 12), true, 64, JSON_THROW_ON_ERROR);
    }

    private function request(string $url, ?string $destination, int $limit, int $timeout): string
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP cURL is required.');
        }
        $handle = curl_init($url);
        $stream = $destination !== null ? fopen($destination, 'xb') : null;
        if ($destination !== null && $stream === false) {
            throw new RuntimeException('Cannot create release download.');
        }
        $data = '';
        $bytes = 0;
        curl_setopt_array($handle, [
            CURLOPT_USERAGENT => 'EDS-Updater/0.1.0',
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$data, &$bytes, $limit, $stream): int {
                $bytes += strlen($chunk);
                if ($bytes > $limit) {
                    return 0;
                }
                if (is_resource($stream)) {
                    return fwrite($stream, $chunk) ?: 0;
                }
                $data .= $chunk;
                return strlen($chunk);
            },
        ]);
        try {
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($ok === false || $status !== 200) {
                throw new RuntimeException('GitHub request failed (HTTP ' . $status . '). Try again later; check network access and API limits.');
            }
            return $data;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
                chmod($destination, 0600);
            }
            curl_close($handle);
        }
    }
}
