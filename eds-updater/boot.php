<?php
require_once __DIR__ . '/bootstrap.php';

Hooks::addAction('router.register', static function (Router $router) use ($definition): void {
    $controller = $definition['path'] . '/controllers/UpdaterController.php';
    $router->addRoute('/eds-updater', 'EdsUpdaterController', 'index', $controller);
    $router->addRoute('/motherboard-eds-updater', 'EdsUpdaterController', 'legacy', $controller);
    $router->addRoute('/eds-updater/check', 'EdsUpdaterController', 'check', $controller);
    $router->addRoute('/eds-updater/health', 'EdsUpdaterController', 'health', $controller);
});

$nav = static function (): void {
    if (($_SESSION['user_group'] ?? '') === 'Admin') {
        echo '<a class="block py-2 text-gray-600 hover:text-gray-900 md:inline-flex md:py-2 md:px-4" href="'
            . eds_updater_escape(BASE_URL . '/eds-updater') . '">' . eds_updater_escape(t('eds_updater.nav')) . '</a>';
    }
};
Hooks::addAction('layout.nav', $nav);
Hooks::addAction('layout.nav.mobile', $nav);

// Opportunistic check on an admin page, at most once in six hours. No cron and no anonymous network requests.
Hooks::addAction('layout.footer', static function (): void {
    if (($_SESSION['user_group'] ?? '') !== 'Admin') {
        return;
    }
    try {
        $service = eds_updater_service();
        $cached = \EdsUpdater\Files::readJson($service->storage . '/release.json');
        if (isset($cached['release']['version']) && version_compare($cached['release']['version'], Controller::appVersion(), '>')) {
            echo '<a href="' . eds_updater_escape(BASE_URL . '/eds-updater') . '"><strong>'
                . eds_updater_escape(t('eds_updater.available') . ' ' . $cached['release']['version']) . '</strong></a> · ';
        }
        if (time() - ($cached['checked_at'] ?? 0) < 21600) {
            return;
        }
        $url = json_encode(BASE_URL . '/eds-updater/check', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $csrf = json_encode($_SESSION['csrf_token'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        echo '<script>(()=>{const b=new URLSearchParams({csrf_token:' . $csrf . '});fetch(' . $url
            . ',{method:"POST",credentials:"same-origin",body:b}).catch(()=>{});})();</script>';
    } catch (Throwable $error) {
        // A storage/configuration problem must never break ordinary Motherboard pages.
    }
});
