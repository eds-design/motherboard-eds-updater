<?php
return [
    'slug' => 'eds-updater',
    'name' => 'EDS Updater',
    'description' => 'Check official Motherboard releases and install updates from the admin interface.',
    'version' => '0.1.0',
    'min_motherboard_version' => '26.100',
    'min_php_version' => '8.4',
    'default_enabled' => false,
    'author' => 'EDS',
    'boot' => static function (array $definition): void {
        require $definition['path'] . '/boot.php';
    },
];
