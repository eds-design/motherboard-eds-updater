<?php
require_once dirname(__DIR__) . '/bootstrap.php';

class EdsUpdaterController extends Controller
{
    public function legacy(): void
    {
        $this->requireAdmin();
        $this->redirect('/eds-updater');
    }

    public function index(): void
    {
        $this->requireAdmin();
        header('Cache-Control: no-store');
        $error = '';
        $message = '';
        $state = [];
        $cache = [];
        $storage = '';
        $current = self::appVersion();
        try {
            $service = eds_updater_service();
            $storage = $service->storage;
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $this->validateCSRF();
                $action = $_POST['action'] ?? '';
                if ($action === 'check') {
                    $cache = $service->check(true);
                    $message = t('eds_updater.checked');
                } elseif ($action === 'prepare') {
                    $state = $service->prepare($current, ModuleLoader::instance()->getLoaded());
                    $this->logger->log('eds_update_prepared', 'Motherboard ' . $state['from'] . ' -> ' . $state['to']);
                } elseif ($action === 'install') {
                    if (($_POST['offline_confirmed'] ?? '') !== '1' || !is_string($_POST['job'] ?? null)) {
                        throw new RuntimeException(t('eds_updater.confirm_required'));
                    }
                    $job = $_POST['job'];
                    $plannedModules = $service->state()['modules'] ?? [];
                    $currentModules = array_values(array_map(static fn(array $module): string => $module['slug'], ModuleLoader::instance()->getLoaded()));
                    sort($plannedModules);
                    sort($currentModules);
                    if ($plannedModules !== $currentModules) {
                        throw new RuntimeException('Enabled modules changed after preparation. Prepare the update again.');
                    }
                    // Internal health requests must not wait on this browser's session lock.
                    session_write_close();
                    $service->install($job, $current, $this->db->connect(), BASE_URL);
                    $this->logger->log('eds_update_complete', 'Motherboard updated successfully.');
                    $this->redirect('/eds-updater');
                } elseif ($action === 'download') {
                    $this->download($service);
                    return;
                } else {
                    throw new RuntimeException('Unknown updater action.');
                }
            }
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { $service->validateStorage(); }
            $state = $service->state();
            $cache = \EdsUpdater\Files::readJson($storage . '/release.json');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            if (isset($service)) {
                $state = $service->state();
            }
        }
        $this->viewPath(dirname(__DIR__) . '/views/index.php', [
            'current' => $current, 'state' => $state, 'cache' => $cache,
            'storage' => $storage, 'error' => $error, 'message' => $message,
            'csrf_token' => $this->generateCSRF(),
        ], 'eds-updater');
    }

    public function check(): void
    {
        $this->requireAdmin();
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            return;
        }
        try {
            $this->validateCSRF();
            $cache = eds_updater_service()->check();
            $this->json(['ok' => empty($cache['error']), 'version' => $cache['release']['version'] ?? null]);
        } catch (Throwable $error) {
            http_response_code(400);
            $this->json(['ok' => false]);
        }
    }

    public function health(): void
    {
        header('Cache-Control: no-store');
        try {
            $state = eds_updater_service()->state();
            $token = $_SERVER['HTTP_X_EDS_UPDATE'] ?? '';
            if (($state['status'] ?? '') !== 'migrating' || empty($state['maintenance_token'])
                || !is_string($token) || !hash_equals($state['maintenance_token'], $token)) {
                http_response_code(403);
                return;
            }
            $loaded = array_map(static fn(array $module): string => $module['slug'], ModuleLoader::instance()->getLoaded());
            $ok = self::appVersion() === $state['to']
                && !Schema::needsMigration($this->db)
                && !array_diff($state['modules'], $loaded);
            http_response_code($ok ? 200 : 500);
            $this->json(['ok' => $ok, 'version' => self::appVersion()]);
        } catch (Throwable $error) {
            http_response_code(500);
            $this->json(['ok' => false]);
        }
    }

    private function download(\EdsUpdater\Updater $service): void
    {
        $service->validateStorage();
        \EdsUpdater\Files::lock($service->storage, function () use ($service): void {
            $state = $service->state();
            $id = $state['id'] ?? '';
            if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
                throw new RuntimeException('No update backup exists yet.');
            }
            $directory = $service->storage . '/jobs/' . $id . '/backup';
            if (!is_file($directory . '/files.json') || !is_file($directory . '/database.sql')) {
                throw new RuntimeException('No completed backup is available.');
            }
            $file = $service->storage . '/jobs/' . $id . '/backup.zip';
            $zip = new ZipArchive();
            if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot create backup download.');
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isLink()) {
                    throw new RuntimeException('Symlink found in backup.');
                }
                if ($item->isFile() && !$zip->addFile($item->getPathname(), substr($item->getPathname(), strlen($directory) + 1))) {
                    throw new RuntimeException('Cannot package backup.');
                }
            }
            if (!$zip->close()) {
                throw new RuntimeException('Cannot finish backup archive.');
            }
            chmod($file, 0600);
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="motherboard-backup-' . $id . '.zip"');
            header('Content-Length: ' . filesize($file));
            readfile($file);
        });
    }
}
