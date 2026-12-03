<?php
namespace EdsUpdater;

use PDO;
use RuntimeException;

final class Updater
{
    public function __construct(public readonly string $root, public readonly string $storage, private GitHub $github = new GitHub(), private ?Storage $storageGuard = null) {}

    public function validateStorage(): void
    {
        $this->storageGuard?->validate();
    }

    public function state(): array
    {
        return Files::readJson($this->storage . '/state.json');
    }

    public function check(bool $force = false): array
    {
        $cached = Files::readJson($this->storage . '/release.json');
        if (!$force && time() - ($cached['checked_at'] ?? 0) < 21600) {
            return $cached;
        }
        $this->validateStorage();
        // Validation may have imported a cache from the legacy storage location.
        $cached = Files::readJson($this->storage . '/release.json');
        if (!$force && time() - ($cached['checked_at'] ?? 0) < 21600) {
            return $cached;
        }
        return Files::lock($this->storage, function () use ($cached): array {
            $result = $cached;
            $result['checked_at'] = time();
            try {
                $result['release'] = $this->github->latest();
                $result['success_at'] = time();
                $result['error'] = null;
            } catch (\Throwable $error) {
                $result['error'] = $error->getMessage();
            }
            Files::json($this->storage . '/release.json', $result);
            return $result;
        });
    }

    public function prepare(string $current, array $modules): array
    {
        $this->validateStorage();
        return Files::lock($this->storage, function () use ($current, $modules): array {
            $this->assertIdle();
            GitHub::version($current);
            $release = $this->github->latest();
            if (!version_compare($release['version'], $current, '>')) {
                throw new RuntimeException('Motherboard is already on the latest stable release.');
            }
            foreach ($modules as $definition) {
                foreach (['min_motherboard_version' => '>=', 'max_motherboard_version' => '<='] as $key => $operator) {
                    $bound = $definition[$key] ?? null;
                    $comparisonVersion = $bound && substr_count($bound, '.') === 3 ? '26.10.8.7' : $release['version'];
                    if ($bound && !version_compare($comparisonVersion, $bound, $operator)) {
                        throw new RuntimeException('Enabled module is incompatible with the release: ' . $definition['slug']);
                    }
                }
            }
            $id = bin2hex(random_bytes(16));
            $work = $this->storage . '/jobs/' . $id;
            Files::directory($work);
            $baseSha = $this->github->commit('v' . $current);
            $targetSha = $this->github->commit($release['tag']);
            $this->github->download($baseSha, $work . '/baseline.zip');
            $old = Package::extract($work . '/baseline.zip', $work . '/baseline', $current);
            $this->github->download($targetSha, $work . '/release.zip');
            $new = Package::extract($work . '/release.zip', $work . '/release', $release['version']);
            $plan = Package::plan($this->root, $old, $new);
            if (!is_file($this->root . '/.htaccess') || !is_writable($this->root . '/.htaccess') || !is_writable($this->root)) {
                throw new RuntimeException('The application root and .htaccess must be writable.');
            }
            $state = [
                'root' => $this->root, 'artifact_format' => 2,
                'id' => $id, 'status' => $plan['conflicts'] ? 'blocked' : 'prepared',
                'created_at' => time(), 'from' => $current, 'to' => $release['version'],
                'release' => $release, 'commit' => $targetSha, 'baseline_commit' => $baseSha,
                'old' => $old, 'new' => $new, 'changes' => $plan['changes'], 'conflicts' => $plan['conflicts'],
                'modules' => array_values(array_map(static fn(array $module): string => $module['slug'], $modules)),
            ];
            Files::json($work . '/plan.json', $state);
            Files::json($this->storage . '/state.json', $state);
            return $state;
        });
    }

    public function install(string $id, string $current, PDO $pdo, string $baseUrl): void
    {
        $this->validateStorage();
        Files::lock($this->storage, function () use ($id, $current, $pdo, $baseUrl): void {
            $state = $this->state();
            if (($state['artifact_format'] ?? null) !== 2 || ($state['status'] ?? '') !== 'prepared' || !hash_equals($state['id'] ?? '', $id)
                || ($state['root'] ?? '') !== $this->root
                || !preg_match('/^[a-f0-9]{32}$/D', $id) || ($state['from'] ?? '') !== $current
                || !version_compare($state['to'] ?? '', $current, '>')
                || time() - $state['created_at'] > 3600 || !empty($state['conflicts'])) {
                throw new RuntimeException('The prepared update is missing or expired. Prepare it again.');
            }
            $work = $this->storage . '/jobs/' . $id;
            Package::verify($work . '/release', $state['new']);
            $fresh = Package::plan($this->root, $state['old'], $state['new']);
            if ($fresh['conflicts'] || $fresh['changes'] !== $state['changes']) {
                throw new RuntimeException('Installation files changed after preparation. Prepare the update again.');
            }
            $size = 0;
            foreach ($state['changes'] as $path => $change) {
                $size += $change['after'] !== null ? filesize(Files::artifactPath($work . '/release', $path)) : 0;
                $size += $change['before'] !== null ? filesize($this->root . '/' . $path) : 0;
            }
            $dbSize = (int) $pdo->query('SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
            if (disk_free_space($this->storage) < ($size + $dbSize) * 3 + 64 * 1024 * 1024
                || disk_free_space($this->root) < $size * 2 + 32 * 1024 * 1024) {
                throw new RuntimeException('Not enough free disk space for update and backups.');
            }
            $gate = new Maintenance($this->root, $baseUrl);
            $original = Files::read($this->root . '/.htaccess');
            $mode = fileperms($this->root . '/.htaccess') & 0777;
            $token = bin2hex(random_bytes(32));
            $backup = $work . '/backup';
            Files::directory($backup);
            Files::write($backup . '/htaccess.original', $original);
            Files::write($backup . '/config.php', Files::read($this->root . '/config.php'));
            $state['maintenance_token'] = $token;
            $state['htaccess_mode'] = $mode;
            $state['status'] = 'backing_up';
            $this->saveState($state);
            $migrating = false;
            $copied = false;
            $gateEnabled = false;
            $backupManifest = [];
            ignore_user_abort(true);
            @set_time_limit(300);
            try {
                $gate->enable($token, $original);
                $gateEnabled = true;
                $gate->verify($token);
                Backup::database($pdo, $backup . '/database.sql');
                foreach ($state['changes'] as $path => $change) {
                    $destination = Files::safePath($this->root, $path);
                    $backupManifest[$path] = ['hash' => $change['before'], 'stored_path' => Files::encodedArtifactName($path), 'mode' => is_file($destination) ? fileperms($destination) & 0777 : 0644];
                    if ($change['before'] !== null) {
                        Files::write(Files::artifactPath($backup . '/files', $path), Files::read($destination));
                    }
                }
                Files::json($backup . '/files.json', $backupManifest);
                $state['status'] = 'installing';
                $this->saveState($state);
                // Recheck immediately before the first application write.
                foreach ($state['changes'] as $path => $change) {
                    if (Files::hash(Files::safePath($this->root, $path)) !== $change['before']) {
                        throw new RuntimeException('A file changed during backup: ' . $path);
                    }
                }
                $copied = true;
                foreach ($state['changes'] as $path => $change) {
                    $destination = Files::safePath($this->root, $path);
                    if ($change['after'] === null) {
                        if (!unlink($destination)) {
                            throw new RuntimeException('Cannot remove obsolete core file: ' . $path);
                        }
                        if (function_exists('opcache_invalidate')) {
                            opcache_invalidate($destination, true);
                        }
                    } else {
                        Files::write($destination, Files::read(Files::artifactPath($work . '/release', $path)), $backupManifest[$path]['mode'], 0755);
                    }
                }
                foreach ($state['changes'] as $path => $change) {
                    if (Files::hash(Files::safePath($this->root, $path)) !== $change['after']) {
                        throw new RuntimeException('Post-write verification failed: ' . $path);
                    }
                }
                $state['status'] = 'migrating';
                $this->saveState($state);
                $migrating = true;
                // New PHP request loads new classes and lets Motherboard run its own migrations.
                $gate->health($token, $state['to']);
                $gate->disable($original, $mode);
                $gateEnabled = false;
                $state['status'] = 'complete';
                $state['completed_at'] = time();
                unset($state['maintenance_token']);
                $this->saveState($state);
            } catch (\Throwable $error) {
                $state['error'] = $error->getMessage();
                if ($migrating) {
                    // MySQL DDL is not transactional. Code-only rollback would corrupt compatibility.
                    $state['status'] = 'recovery_required';
                } else {
                    try {
                        if ($copied) {
                            self::restoreFiles($this->root, $backup, $backupManifest);
                        }
                        if ($gateEnabled) {
                            $gate->disable($original, $mode);
                        }
                        $state['status'] = 'rolled_back';
                        unset($state['maintenance_token']);
                    } catch (\Throwable $rollbackError) {
                        $state['status'] = 'recovery_required';
                        $state['error'] .= ' Rollback failed: ' . $rollbackError->getMessage();
                    }
                }
                $this->saveState($state);
                throw new RuntimeException($state['error']);
            }
        });
    }

    public static function restoreFiles(string $root, string $backup, array $manifest): void
    {
        // Verify all saved files before restoring any.
        foreach ($manifest as $path => $info) {
            if ($info['hash'] !== null && Files::hash(self::backupPath($backup, $path, $info)) !== $info['hash']) {
                throw new RuntimeException('Damaged file backup: ' . $path);
            }
        }
        foreach ($manifest as $path => $info) {
            $destination = Files::safePath($root, $path);
            if ($info['hash'] === null) {
                if (file_exists($destination) && !unlink($destination)) {
                    throw new RuntimeException('Cannot remove new file during rollback: ' . $path);
                }
                if (function_exists('opcache_invalidate')) {
                    opcache_invalidate($destination, true);
                }
            } else {
                Files::write($destination, Files::read(self::backupPath($backup, $path, $info)), $info['mode'], 0755);
            }
        }
    }

    private static function backupPath(string $backup, string $path, array $info): string
    {
        if (isset($info['stored_path'])) {
            return Files::safePath($backup . '/files', $info['stored_path']);
        }
        // Both external 0.1 backups and their safely renamed imported copies remain recoverable.
        $original = Files::safePath($backup . '/files', $path);
        return is_file($original) ? $original : Files::artifactPath($backup . '/files', $path);
    }

    private function saveState(array $state): void
    {
        Files::json($this->storage . '/state.json', $state);
        Files::json($this->storage . '/jobs/' . $state['id'] . '/status.json', $state);
    }

    private function assertIdle(): void
    {
        if (in_array($this->state()['status'] ?? '', ['backing_up', 'installing', 'migrating', 'recovery_required'], true)) {
            throw new RuntimeException('An unfinished update requires recovery before preparing another one.');
        }
    }
}
