<?php
// Run only in the disposable Docker fixture documented in README.md.
if (getenv('EDS_UPDATE_TEST') !== '1' || getenv('DB_NAME') !== 'eds_update_test' || getenv('DB_HOST') !== 'eds-updater-test-db') {
    throw new RuntimeException('Refusing to run outside the isolated test database.');
}
chdir('/var/www/html');
require 'config.php';
foreach (['I18n', 'Hooks', 'Database', 'Model', 'Logger', 'Schema', 'Controller', 'ModuleLoader'] as $class) {
    require_once 'core/' . $class . '.php';
}
require_once 'models/Settings.php';
require_once 'controllers/InstallController.php';
require '/module/bootstrap.php';

use EdsUpdater\Files;
use EdsUpdater\Package;
use EdsUpdater\Updater;
use EdsUpdater\Storage;

$checks = 0;
function verify(bool $ok, string $label): void {
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    $checks++;
    echo "PASS: $label\n";
}
function http(string $path, ?array $post = null, ?string $cookie = null): array {
    $h = curl_init(BASE_URL . $path);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 90]);
    if ($cookie) { curl_setopt_array($h, [CURLOPT_COOKIEFILE => $cookie, CURLOPT_COOKIEJAR => $cookie]); }
    if ($post !== null) { curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]); }
    $response = curl_exec($h);
    if ($response === false) { throw new RuntimeException(curl_error($h)); }
    $size = curl_getinfo($h, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($h, CURLINFO_RESPONSE_CODE), substr($response, $size), substr($response, 0, $size)];
}
function csrf(string $body): string {
    preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match);
    return $match[1] ?? '';
}
$database = new Database();
$pdo = $database->connect();
if ($database->tableNames()) { throw new RuntimeException('Use a fresh disposable database.'); }
$installer = new InstallController();
(new ReflectionMethod($installer, 'createTables'))->invoke($installer);
(new ReflectionMethod($installer, 'createAdminAndSettings'))->invoke($installer, 'testadmin', 'test@example.invalid', 'EDS-test-password-123!');
$settings = new Settings($database);
$settings->setSetting('enabled_modules', '["eds-updater","eds-warranty-cards"]');
$settings->setSetting('language', 'bg-bg');
I18n::getInstance()->load('en-us', true);
require ROOT_PATH . '/modules/eds-warranty-cards/schema.php';
eds_warranty_cards_migrate($pdo);
$pdo->exec('CREATE TABLE eds_update_sample (id INT PRIMARY KEY, label TEXT, payload BLOB, amount DECIMAL(12,2), nullable TEXT, doubled INT GENERATED ALWAYS AS (id*2) STORED) ENGINE=InnoDB');
$insert = $pdo->prepare('INSERT INTO eds_update_sample (id,label,payload,amount,nullable) VALUES (?,?,?,?,?)');
$insert->execute([0, "Български 'текст'\n\\ знак", "a\x00\xffb", '12.30', null]);
Files::write(ROOT_PATH . '/attachments/updater-test.txt', 'attachment remains');
Files::write(ROOT_PATH . '/core/eds-test-obsolete.php', '<?php return "obsolete";');
$_SERVER['DOCUMENT_ROOT'] = ROOT_PATH;
$service = eds_updater_service();
$storage = $service->storage;
$unprotected = new Storage(ROOT_PATH, ROOT_PATH, 'http://127.0.0.1:18089');
$refused = false;
try { $unprotected->validate(); } catch (RuntimeException $error) { $refused = true; }
verify($refused && !is_file($storage . '/installation.json'), 'ignored htaccess blocks storage before initialization');
verify(!glob($storage . '/probe-*'), 'failed protection probes are removed');
$wrongUrl = new Storage(ROOT_PATH, ROOT_PATH, BASE_URL . '/missing-prefix');
$refused = false;
try { $wrongUrl->validate(); } catch (RuntimeException $error) { $refused = true; }
verify($refused && !is_file($storage . '/installation.json'), '404 does not count as protected storage');
$legacy = '/var/www/.eds-updater-69dd2b02e1f3';
Files::json($legacy . '/installation.json', ['root' => ROOT_PATH]);
Files::json($legacy . '/state.json', ['status' => 'prepared']);
$refused = false;
try { $service->validateStorage(); } catch (RuntimeException $error) { $refused = true; }
verify($refused && !is_file($storage . '/installation.json'), 'pending legacy update prevents migration');
unlink($legacy . '/state.json');
Files::write($legacy . '/jobs/legacy/backup/files/core/.htaccess', 'Require all granted');
Files::write($legacy . '/jobs/legacy/backup/database.sql', '-- legacy backup');
Files::json($legacy . '/release.json', ['checked_at' => time(), 'release' => ['version' => '26.100']]);
// The module guard must work independently of the parent modules restriction.
$parentRules = Files::read(ROOT_PATH . '/modules/.htaccess');
unlink(ROOT_PATH . '/modules/.htaccess');
verify($service->check()['release']['version'] === '26.100', 'imported fresh cache is reused without a network release lookup');
verify(Files::read($storage . '/jobs/legacy/backup/files/core/.eds-stored-htaccess') === 'Require all granted', 'legacy server rules migrate under inert names');
verify(Files::hash($storage . '/jobs/legacy/backup/database.sql') === Files::hash($legacy . '/jobs/legacy/backup/database.sql'), 'legacy backup copied intact without deleting original');
verify(http('/modules/eds-updater/storage/jobs/legacy/backup/database.sql')[0] === 403, 'module guard independently denies direct backup access');
Files::write($storage . '/nested/private.php', '<?php echo "private-token";', 0644, 0755);
verify(http('/modules/eds-updater/storage/nested/private.php')[0] === 403, 'PHP files in storage cannot execute via HTTP');
// Every new operation rechecks rules, even after an earlier successful initialization.
$refused = false;
try { $unprotected->validate(); } catch (RuntimeException $error) { $refused = true; }
verify($refused, 'protection is rechecked for initialized storage');
Files::write(ROOT_PATH . '/modules/.htaccess', $parentRules, 0644);
$service->validateStorage();
verify(Files::readJson($storage . '/installation.json')['migrated_from'] === $legacy, 'completed migration is idempotent');
Files::json($storage . '/release.json', ['checked_at' => time(), 'success_at' => time(), 'error' => null, 'release' => ['version' => '26.101', 'url' => 'https://github.com/michaelstaake/Motherboard/releases', 'notes' => 'Synthetic fixture for local testing only.']]);

verify(http('/eds-updater')[0] === 302, 'anonymous updater request redirects to login');
verify(http('/eds-updater/health')[0] === 403, 'health endpoint rejects missing private token');
$cookie = '/tmp/eds-updater-admin-cookie-' . bin2hex(random_bytes(6));
$login = http('/login', null, $cookie);
verify(http('/login', ['csrf_token' => csrf($login[1]), 'username' => 'testadmin', 'password' => 'EDS-test-password-123!'], $cookie)[0] === 302, 'real administrator login');
$page = http('/eds-updater', null, $cookie);
verify($page[0] === 200 && str_contains($page[1], 'Инсталирана версия'), 'Bulgarian updater interface renders');
$csrf = csrf($page[1]);
verify($csrf !== '', 'CSRF token rendered');
$bad = http('/eds-updater', ['action' => 'install', 'job' => str_repeat('a',32), 'offline_confirmed' => '1', 'csrf_token' => 'bad'], $cookie);
verify(str_contains($bad[1], 'CSRF token validation failed') && !$service->state(), 'invalid CSRF cannot start update');
verify(http('/eds-updater/check', null, $cookie)[0] === 405, 'check endpoint rejects GET');
verify(http('/eds-updater/check', ['csrf_token' => 'bad'], $cookie)[0] === 400, 'check endpoint rejects invalid CSRF');
$pdo->exec("UPDATE users SET user_group='Limited' WHERE username='testadmin'");
verify(http('/eds-updater', null, $cookie)[0] === 302, 'demoted administrator loses access immediately');
$pdo->exec("UPDATE users SET user_group='Admin' WHERE username='testadmin'");

function stage(Updater $service, string $from, string $to, bool $failHealth = false): array {
    $id = bin2hex(random_bytes(16));
    $work = $service->storage . '/jobs/' . $id;
    $old = [];
    $new = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT_PATH, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) { continue; }
        $relative = substr($file->getPathname(), strlen(ROOT_PATH) + 1);
        if ($relative === 'config.php' || str_starts_with($relative, 'attachments/') || str_starts_with($relative, 'modules/eds-')) { continue; }
        $content = Files::read($file->getPathname());
        $old[$relative] = hash('sha256', $content);
        if ($relative === 'core/eds-test-obsolete.php') { continue; }
        if ($relative === 'version.php') { $content = str_replace("'" . $from . "'", "'" . $to . "'", $content); }
        if ($relative === 'core/Schema.php') { $content = str_replace('VERSION = 3', 'VERSION = 4', $content); }
        Files::write(Files::artifactPath($work . '/release', $relative), $content);
        $new[$relative] = hash('sha256', $content);
    }
    Files::write($work . '/release/core/eds-test-new.php', '<?php return "new";');
    $new['core/eds-test-new.php'] = hash('sha256', '<?php return "new";');
    ksort($old); ksort($new);
    $plan = Package::plan(ROOT_PATH, $old, $new);
    verify(!$plan['conflicts'], 'synthetic release has no local conflicts');
    $state = ['root' => ROOT_PATH, 'artifact_format' => 2, 'id' => $id, 'status' => 'prepared', 'created_at' => time(), 'from' => $from, 'to' => $to,
        'old' => $old, 'new' => $new, 'changes' => $plan['changes'], 'conflicts' => [],
        'modules' => $failHealth ? ['eds-updater', 'missing-test-module'] : ['eds-updater', 'eds-warranty-cards']];
    Files::json($service->storage . '/state.json', $state);
    return $state;
}
$configHash = hash_file('sha256', ROOT_PATH . '/config.php');
$moduleHash = hash_file('sha256', ROOT_PATH . '/modules/eds-warranty-cards/index.php');
$htaccess = Files::read(ROOT_PATH . '/.htaccess');
$state = stage($service, '26.100', '26.101');
$bad = http('/eds-updater', ['action' => 'install', 'csrf_token' => $csrf, 'job' => $state['id']], $cookie);
verify(str_contains($bad[1], 'Потвърди') && $service->state()['status'] === 'prepared', 'offline confirmation required');
$result = http('/eds-updater', ['action' => 'install', 'csrf_token' => $csrf, 'job' => $state['id'], 'offline_confirmed' => '1'], $cookie);
verify($result[0] === 302 && $service->state()['status'] === 'complete', 'end-to-end HTTP install completed with real Apache and MySQL');
verify($settings->getSetting('schema_version') === '4', 'new core executed its database migration');
verify(str_contains(Files::read(ROOT_PATH . '/version.php'), '26.101'), 'version advanced');
verify(!file_exists(ROOT_PATH . '/core/eds-test-obsolete.php') && file_exists(ROOT_PATH . '/core/eds-test-new.php'), 'obsolete file removed and new file installed');
verify(hash_file('sha256', ROOT_PATH . '/config.php') === $configHash, 'configuration and encryption key preserved');
verify(hash_file('sha256', ROOT_PATH . '/modules/eds-warranty-cards/index.php') === $moduleHash, 'warranty module preserved');
verify(Files::read(ROOT_PATH . '/attachments/updater-test.txt') === 'attachment remains', 'customer attachment preserved');
verify(Files::read(ROOT_PATH . '/.htaccess') === $htaccess, 'host htaccess restored after successful update');
verify(http('/eds-updater', null, $cookie)[0] === 200, 'site reopened after successful update');
verify(str_starts_with(http('/eds-updater', ['action' => 'download', 'csrf_token' => $csrf], $cookie)[1], 'PK'), 'admin can download private recovery backup');

// Restore the SQL into a different disposable database and compare data byte-for-byte.
$backup = $service->storage . '/jobs/' . $state['id'] . '/backup';
$pdo->exec('CREATE DATABASE eds_restore_test CHARACTER SET utf8mb4');
$restore = new PDO('mysql:host=eds-updater-test-db;dbname=eds_restore_test;charset=utf8mb4', 'root', 'eds-isolated-test-only', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$restore->exec(Files::read($backup . '/database.sql'));
verify($restore->query('SELECT * FROM eds_update_sample')->fetchAll(PDO::FETCH_ASSOC) === $pdo->query('SELECT * FROM eds_update_sample')->fetchAll(PDO::FETCH_ASSOC), 'SQL restore preserves Unicode, binary, NULL, decimal and generated columns');
verify($restore->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='eds_restore_test' AND TABLE_NAME LIKE 'eds_warranty_cards_%'")->fetchColumn() > 0, 'backup includes warranty module tables');

// A pre-migration backup failure must restore maintenance and leave code untouched.
$state = stage($service, '26.101', '26.102');
$pdo->exec('CREATE VIEW unsupported_view AS SELECT id FROM users');
try { $service->install($state['id'], '26.101', $pdo, BASE_URL); } catch (Throwable $e) {}
verify($service->state()['status'] === 'rolled_back', 'backup failure rolls back safely');
verify(Files::read(ROOT_PATH . '/.htaccess') === $htaccess && str_contains(Files::read(ROOT_PATH . '/version.php'), '26.101'), 'backup failure leaves original code and public access');
$pdo->exec('DROP VIEW unsupported_view');

// A post-migration failure must keep traffic blocked; never roll back code alone.
$state = stage($service, '26.101', '26.102', true);
try { $service->install($state['id'], '26.101', $pdo, BASE_URL); } catch (Throwable $e) {}
verify($service->state()['status'] === 'recovery_required', 'failed health check requires coordinated recovery');
verify(http('/login')[0] === 503 && http('/index.php')[0] === 503, 'maintenance blocks routed and direct PHP requests');
$backup = $service->storage . '/jobs/' . $state['id'] . '/backup';
$command = escapeshellarg(PHP_BINARY) . ' /module/tools/recover.php --root=/var/www/html';
exec($command . ' --before-migrations 2>&1', $deniedOutput, $deniedStatus);
verify($deniedStatus !== 0 && http('/login')[0] === 503, 'offline recovery refuses code-only rollback after migration started');
$pdo->exec(Files::read($backup . '/database.sql'));
exec($command . ' --database-restored 2>&1', $recoveryOutput, $recoveryStatus);
verify($recoveryStatus === 0, 'offline recovery script succeeds after database restore');
verify(str_contains(Files::read(ROOT_PATH . '/version.php'), '26.101') && http('/login')[0] === 200, 'coordinated database/file recovery reopens prior version');
echo "PASS: $checks integration checks\n";
