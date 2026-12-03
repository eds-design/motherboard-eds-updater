<?php
// Offline recovery deliberately does not load Motherboard or connect to its database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

use EdsUpdater\Files;
use EdsUpdater\Updater;

$options = getopt('', ['root:', 'storage:', 'database-restored', 'before-migrations']);
$root = realpath($options['root'] ?? '');
$storage = realpath($options['storage'] ?? ($root ? $root . '/modules/eds-updater/storage' : ''));
if (!$root || !$storage || !isset($options['root'])) {
    fwrite(STDERR, "Usage: php recover.php --root=/path/to/public_html [--storage=/private/path] --database-restored\n"
        . "Use --before-migrations only if the stored phase shows that migrations never started.\n");
    exit(1);
}
try {
    Files::lock($storage, static function () use ($root, $storage, $options): void {
        $state = Files::readJson($storage . '/state.json');
        if (($state['root'] ?? '') !== $root || !preg_match('/^[a-f0-9]{32}$/D', $state['id'] ?? '')) {
            throw new RuntimeException('Backup does not match the requested installation.');
        }
        $phase = $state['status'] ?? '';
        if (!in_array($phase, ['backing_up', 'installing', 'migrating', 'recovery_required'], true)) {
            throw new RuntimeException('No interrupted update needs recovery.');
        }
        if (!isset($options['database-restored']) && !(isset($options['before-migrations']) && in_array($phase, ['backing_up', 'installing'], true))) {
            throw new RuntimeException('Restore database.sql first, then pass --database-restored.');
        }
        $backup = $storage . '/jobs/' . $state['id'] . '/backup';
        if ($phase !== 'backing_up') {
            if (!is_file($backup . '/files.json')) {
                throw new RuntimeException('Backup manifest is missing. Do not remove maintenance manually.');
            }
            Updater::restoreFiles($root, $backup, Files::readJson($backup . '/files.json'));
        }
        Files::write($root . '/.htaccess', Files::read($backup . '/htaccess.original'), $state['htaccess_mode']);
        $state['status'] = 'rolled_back';
        $state['recovered_at'] = time();
        $state['previous_error'] = $state['error'] ?? null;
        unset($state['error']);
        unset($state['maintenance_token']);
        Files::json($storage . '/state.json', $state);
        Files::json($storage . '/jobs/' . $state['id'] . '/status.json', $state);
        echo "Previous files restored; maintenance disabled. Verify the application before staff resume work.\n";
    });
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
