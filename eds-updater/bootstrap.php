<?php
foreach (['Files', 'Storage', 'GitHub', 'Package', 'Backup', 'Maintenance', 'Updater'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

function eds_updater_service(): \EdsUpdater\Updater
{
    $storage = new \EdsUpdater\Storage(
        ROOT_PATH,
        $_SERVER['DOCUMENT_ROOT'] ?? '',
        BASE_URL,
        defined('EDS_UPDATE_STORAGE') ? EDS_UPDATE_STORAGE : null
    );
    return new \EdsUpdater\Updater(ROOT_PATH, $storage->path, storageGuard: $storage);
}

function eds_updater_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
