<?php
require dirname(__DIR__) . '/bootstrap.php';

use EdsUpdater\Files;
use EdsUpdater\GitHub;
use EdsUpdater\Package;
use EdsUpdater\Updater;

$checks = 0;
function check(bool $ok, string $label): void {
    global $checks;
    $checks++;
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
}
function rejects(callable $fn, string $label): void {
    try { $fn(); } catch (Throwable $e) { check(true, $label); return; }
    check(false, $label);
}
$tmp = sys_get_temp_dir() . '/eds-updater-tests-' . bin2hex(random_bytes(6));
Files::directory($tmp);

foreach (['../a', 'a/../b', '/tmp/a', 'C:/a', "a\0b", 'a\\b', 'a//b', './a', 'a/./b'] as $path) {
    check(!Files::relative($path), 'reject unsafe path ' . $path);
}
check(Files::relative('core/Schema.php'), 'normal path');
check(GitHub::version('v26.100') === '26.100', 'release tag');
foreach (['main', '26.10.8.6', 'v26.101-beta', 'v26.101/evil'] as $version) {
    rejects(fn() => GitHub::version($version), 'invalid version');
}
Files::directory($tmp . '/public');
rejects(fn() => Files::storage($tmp . '/public', $tmp . '/public', $tmp . '/public/backups'), 'private storage cannot be under document root');
check(!is_dir($tmp . '/public/backups'), 'unsafe storage not created');
$storage = Files::storage($tmp . '/public', $tmp . '/public', $tmp . '/private');
check((fileperms($storage) & 0777) === 0700, 'private storage permissions');
Files::directory($tmp . '/other-site');
rejects(fn() => Files::storage($tmp . '/other-site', $tmp . '/other-site', $storage), 'storage cannot be shared between installations');
Files::write($rootForModes = $tmp . '/web-modes/new/file.css', 'body{}', 0644, 0755);
check((fileperms(dirname($rootForModes)) & 0777) === 0755, 'new public directories remain accessible to the web server');
symlink($tmp . '/public', $tmp . '/public-link');
rejects(fn() => Files::storage($tmp . '/public', $tmp . '/public', $tmp . '/public-link/backups'), 'symlink cannot bypass document root');
Files::lock($storage, fn() => rejects(fn() => Files::lock($storage, fn() => null), 'concurrent update rejected'));

$root = $tmp . '/public';
Files::write($root . '/core/a.php', '<?php echo "old";');
Files::write($root . '/version.php', '<?php $version = "26.100";');
Files::write($root . '/config.php', 'private configuration');
Files::write($root . '/attachments/customer.txt', 'private attachment');
Files::write($root . '/modules/eds-warranty-cards/index.php', 'custom module');
Files::write($root . '/core/removed.php', 'obsolete');
$old = ['core/a.php' => Files::hash($root . '/core/a.php'), 'version.php' => Files::hash($root . '/version.php'), 'core/removed.php' => Files::hash($root . '/core/removed.php'), '.htaccess' => 'same'];
$new = ['core/a.php' => hash('sha256', 'new'), 'version.php' => hash('sha256', '26.101'), 'core/new.php' => hash('sha256', 'added'), '.htaccess' => 'same'];
$plan = Package::plan($root, $old, $new);
check($plan['conflicts'] === [], 'clean update plan');
check(count($plan['changes']) === 4, 'add modify delete version');
check(array_key_last($plan['changes']) === 'version.php', 'version written last');
check(!isset($plan['changes']['config.php']), 'config preserved');
check(!isset($plan['changes']['attachments/customer.txt']), 'attachments preserved');
check(!isset($plan['changes']['modules/eds-warranty-cards/index.php']), 'custom module preserved');
Files::write($root . '/core/a.php', 'local edit');
check(in_array('core/a.php', Package::plan($root, $old, $new)['conflicts']), 'modified core blocks update');
Files::write($root . '/core/a.php', '<?php echo "old";');
Files::write($root . '/core/new.php', 'local file');
check(in_array('core/new.php', Package::plan($root, $old, $new)['conflicts']), 'new release path cannot overwrite local file');
unlink($root . '/core/new.php');
rejects(fn() => Package::plan($root, $old, array_merge($new, ['.htaccess' => 'changed'])), 'upstream server rules require review');
rejects(fn() => Package::plan($root, $old, array_merge($new, ['unknown.php' => 'changed'])), 'unknown top level rejected');
$collision = Package::plan($root, $old, array_merge($new, ['modules/eds-warranty-cards/new.php' => 'new']));
check(count($collision['conflicts']) === 1, 'new bundled module cannot overwrite third-party module');
symlink($tmp . '/outside', $root . '/core/symlink');
rejects(fn() => Files::safePath($root, 'core/symlink/payload.php'), 'live symlink path rejected');

function archive(string $path, array $files, ?string $symlink = null): void {
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    foreach ($files as $name => $contents) { $zip->addFromString('repo/public_html/' . $name, $contents); }
    if ($symlink) { $zip->setExternalAttributesName('repo/public_html/' . $symlink, ZipArchive::OPSYS_UNIX, 0120777 << 16); }
    $zip->close();
}
$valid = ['version.php' => '<?php $version = "26.101";', 'index.php' => "<?php if (version_compare(PHP_VERSION, '8.4.0', '<')) { exit; }", 'core/Schema.php' => '<?php', 'core/MigrationManager.php' => '<?php', 'core/ModuleLoader.php' => '<?php', 'config.sample.php' => '<?php', 'lang/en-us.php' => '<?php return [];', '.htaccess' => 'RewriteEngine On'];
archive($tmp . '/valid.zip', $valid);
$manifest = Package::extract($tmp . '/valid.zip', $tmp . '/extracted', '26.101');
check(count($manifest) === count($valid), 'valid archive accepted');
check(!file_exists($tmp . '/extracted/.htaccess') && Files::read(Files::artifactPath($tmp . '/extracted', '.htaccess')) === 'RewriteEngine On', 'archive server rules are inert');
Package::verify($tmp . '/extracted', $manifest);
check(true, 'encoded artifact manifest verifies');
archive($tmp . '/server-rules.zip', array_merge($valid, ['core/.htaccess' => 'Require all granted', 'core/.user.ini' => 'auto_prepend_file=evil.php']));
Package::extract($tmp . '/server-rules.zip', $tmp . '/server-rules', '26.101');
check(!file_exists($tmp . '/server-rules/core/.htaccess') && !file_exists($tmp . '/server-rules/core/.user.ini'), 'nested server rules are inert');
archive($tmp . '/reserved.zip', array_merge($valid, ['.eds-stored-htaccess' => 'collision']));
rejects(fn() => Package::extract($tmp . '/reserved.zip', $tmp . '/reserved', '26.101'), 'reserved storage names cannot collide');
rejects(fn() => Package::extract($tmp . '/valid.zip', $tmp . '/wrong-version', '26.102'), 'version mismatch rejected');
archive($tmp . '/traversal.zip', array_merge($valid, ['../../escape' => 'bad']));
rejects(fn() => Package::extract($tmp . '/traversal.zip', $tmp . '/traversal', '26.101'), 'archive traversal rejected');
archive($tmp . '/link.zip', $valid, 'index.php');
rejects(fn() => Package::extract($tmp . '/link.zip', $tmp . '/link', '26.101'), 'archive symlink rejected');
archive($tmp . '/syntax.zip', array_merge($valid, ['core/bad.php' => '<?php this is invalid syntax']));
rejects(fn() => Package::extract($tmp . '/syntax.zip', $tmp . '/syntax', '26.101'), 'PHP syntax error rejected without execution');
archive($tmp . '/duplicate.zip', array_merge($valid, ['CORE/Schema.php' => '<?php']));
rejects(fn() => Package::extract($tmp . '/duplicate.zip', $tmp . '/duplicate', '26.101'), 'case-duplicate path rejected');
$future = $valid;
$future['index.php'] = "<?php if (version_compare(PHP_VERSION, '99.0.0', '<')) { exit; }";
archive($tmp . '/future.zip', $future);
rejects(fn() => Package::extract($tmp . '/future.zip', $tmp . '/future', '26.101'), 'future PHP requirement rejected');
rejects(fn() => Package::verify($tmp . '/extracted', ['version.php' => 'wrong']), 'staged tampering rejected');

$backup = $tmp . '/backup';
Files::write($backup . '/files/core/a.php', 'saved original');
Files::write($root . '/core/new.php', 'newly installed');
$saved = ['core/a.php' => ['hash' => hash('sha256', 'saved original'), 'mode' => 0644], 'core/new.php' => ['hash' => null, 'mode' => 0644]];
Updater::restoreFiles($root, $backup, $saved);
check(Files::read($root . '/core/a.php') === 'saved original', 'rollback restores originals');
check(!file_exists($root . '/core/new.php'), 'rollback removes new files');
Files::write($backup . '/files/core/a.php', 'corrupted');
rejects(fn() => Updater::restoreFiles($root, $backup, $saved), 'corrupt backup blocks rollback before writes');
check(Files::read($root . '/config.php') === 'private configuration', 'config survives rollback');
check(Files::read($root . '/attachments/customer.txt') === 'private attachment', 'attachment survives rollback');
Files::write(Files::artifactPath($backup . '/files', 'core/.htaccess'), 'Require all denied');
$rules = ['core/.htaccess' => ['hash' => hash('sha256', 'Require all denied'), 'mode' => 0644, 'stored_path' => Files::encodedArtifactName('core/.htaccess')]];
Updater::restoreFiles($root, $backup, $rules);
check(Files::read($root . '/core/.htaccess') === 'Require all denied', 'encoded backup restores original server filename');
unset($rules['core/.htaccess']['stored_path']);
Updater::restoreFiles($root, $backup, $rules);
check(Files::read($root . '/core/.htaccess') === 'Require all denied', 'imported legacy backup remains recoverable');

$bg = require dirname(__DIR__) . '/lang/bg-bg.php';
$en = require dirname(__DIR__) . '/lang/en-us.php';
check(array_keys($bg) === array_keys($en), 'translation coverage matches');
echo "PASS: $checks checks\n";
