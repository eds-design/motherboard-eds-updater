<?php
foreach (['Files', 'GitHub', 'Package', 'Backup', 'Maintenance', 'Updater'] as $class) {
    require_once __DIR__ . '/src/' . $class . '.php';
}

function eds_updater_service(): \EdsUpdater\Updater
{
    return new \EdsUpdater\Updater(ROOT_PATH, \EdsUpdater\Files::storage(
        ROOT_PATH,
        $_SERVER['DOCUMENT_ROOT'] ?? '',
        defined('EDS_UPDATE_STORAGE') ? EDS_UPDATE_STORAGE : null
    ));
}

function eds_updater_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
