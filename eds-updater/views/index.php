<?php
$title = 'EDS Updater - ' . ($companyName ?? APP_NAME);
$e = 'eds_updater_escape';
$url = BASE_URL . '/eds-updater';
$release = $cache['release'] ?? null;
$newer = $release && version_compare($release['version'], $current, '>');
$status = $state['status'] ?? '';
ob_start();
?>
<style>
.eds-update{max-width:980px;margin:32px auto;color:#17233a}.eds-update h1{font-size:30px;font-weight:700;margin:0 0 8px}.eds-update h2{font-size:20px;font-weight:650;margin-bottom:14px}.eds-update p{margin:8px 0;line-height:1.6}.eds-update__muted{color:#5d687a}.eds-update__card{background:#fff;border:1px solid #dce2ea;border-radius:12px;padding:24px;margin-top:20px}.eds-update__versions{display:grid;grid-template-columns:1fr 1fr;gap:20px}.eds-update__number{font-size:28px;font-weight:700}.eds-update__actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-top:20px}.eds-update button,.eds-update__link{display:inline-block;border:1px solid #c3ccda;border-radius:7px;padding:10px 16px;font-weight:600;cursor:pointer;background:white}.eds-update button.primary{background:#1d4ed8;color:#fff;border-color:#1d4ed8}.eds-update button:disabled{opacity:.55;cursor:wait}.eds-update pre{white-space:pre-wrap;overflow-wrap:anywhere;font-family:inherit;line-height:1.6;font-size:14px}.eds-update__error{border-left:4px solid #be123c;background:#fff1f2;padding:16px;overflow-wrap:anywhere}.eds-update__success{border-left:4px solid #15803d;background:#f0fdf4;padding:16px}.eds-update label{display:flex;gap:10px;align-items:flex-start;margin:20px 0}.eds-update input{margin-top:5px}.eds-update code{overflow-wrap:anywhere}.eds-update ul{list-style:disc;padding-left:22px}.eds-update details{margin-top:16px}.eds-update summary{cursor:pointer;font-weight:600}.eds-update__busy{display:none;margin-top:12px}.eds-update form[aria-busy=true] .eds-update__busy{display:block}@media(max-width:600px){.eds-update{margin:20px 0}.eds-update__card{padding:18px}.eds-update__versions{grid-template-columns:1fr}.eds-update h1{font-size:26px}}
</style>
<main class="eds-update">
    <h1>EDS Updater</h1>
    <p class="eds-update__muted"><?= $e(t('eds_updater.subtitle')) ?></p>
    <?php if ($error): ?><p role="alert" class="eds-update__error"><?= $e($error) ?></p><?php endif; ?>
    <?php if ($message): ?><p role="status" class="eds-update__success"><?= $e($message) ?></p><?php endif; ?>
    <?php if (!empty($cache['error'])): ?><p role="alert" class="eds-update__error"><?= $e($cache['error']) ?></p><?php endif; ?>
    <section class="eds-update__card">
        <div class="eds-update__versions">
            <div><p class="eds-update__muted"><?= $e(t('eds_updater.installed')) ?></p><div class="eds-update__number"><?= $e($current) ?></div></div>
            <div><p class="eds-update__muted"><?= $e(t('eds_updater.latest')) ?></p><div class="eds-update__number"><?= $e($release['version'] ?? '—') ?></div></div>
        </div>
        <?php if ($release): ?><p><?= $e(t($newer ? 'eds_updater.available' : 'eds_updater.up_to_date')) ?></p><?php endif; ?>
        <p class="eds-update__muted"><?= $e(t('eds_updater.schedule')) ?></p>
        <?php if (!empty($cache['success_at'])): ?><p class="eds-update__muted"><?= $e(t('eds_updater.last_check')) ?> <?= $e(date('d.m.Y H:i', $cache['success_at'])) ?></p><?php endif; ?>
        <div class="eds-update__actions">
            <form method="post" action="<?= $e($url) ?>"><input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>"><input type="hidden" name="action" value="check"><button><?= $e(t('eds_updater.check')) ?></button></form>
            <?php if ($newer): ?><form method="post" action="<?= $e($url) ?>"><input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>"><input type="hidden" name="action" value="prepare"><button class="primary"><?= $e(t('eds_updater.prepare')) ?></button><p class="eds-update__busy" role="status"><?= $e(t('eds_updater.busy')) ?></p></form><?php endif; ?>
            <?php if ($release): ?><a class="eds-update__link" href="<?= $e($release['url']) ?>" target="_blank" rel="noopener noreferrer">GitHub release ↗</a><?php endif; ?>
        </div>
        <?php if (!empty($release['notes'])): ?><details><summary><?= $e(t('eds_updater.notes')) ?></summary><pre><?= $e($release['notes']) ?></pre></details><?php endif; ?>
    </section>
    <?php if ($state): ?>
    <section class="eds-update__card">
        <h2><?= $e(t('eds_updater.status.' . $status)) ?></h2>
        <p><?= $e($state['from'] ?? '') ?> → <?= $e($state['to'] ?? '') ?></p>
        <?php if (!empty($state['error'])): ?><p class="eds-update__error"><?= $e($state['error']) ?></p><?php endif; ?>
        <?php if (!empty($state['conflicts'])): ?><p><?= $e(t('eds_updater.conflicts')) ?></p><ul><?php foreach ($state['conflicts'] as $path): ?><li><code><?= $e($path) ?></code></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if ($status === 'prepared'): ?>
        <p><?= $e(t('eds_updater.prepared_help')) ?></p>
        <details><summary><?= $e(t('eds_updater.files')) ?> (<?= count($state['changes']) ?>)</summary><ul><?php foreach ($state['changes'] as $path => $change): ?><li><code><?= $e($path) ?></code> <?= $change['after'] === null ? '−' : '+' ?></li><?php endforeach; ?></ul></details>
        <form method="post" action="<?= $e($url) ?>">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>"><input type="hidden" name="action" value="install"><input type="hidden" name="job" value="<?= $e($state['id']) ?>">
            <label><input type="checkbox" name="offline_confirmed" value="1" required><span><?= $e(t('eds_updater.offline')) ?></span></label>
            <button class="primary"><?= $e(t('eds_updater.install')) ?></button>
            <p class="eds-update__busy" role="status"><?= $e(t('eds_updater.busy')) ?></p>
        </form>
        <?php endif; ?>
        <?php if ($status === 'complete'): ?><p class="eds-update__success"><?= $e(t('eds_updater.complete')) ?></p><?php endif; ?>
        <?php if (in_array($status, ['complete', 'rolled_back', 'recovery_required'], true)): ?>
        <form method="post" action="<?= $e($url) ?>"><input type="hidden" name="csrf_token" value="<?= $e($csrf_token) ?>"><input type="hidden" name="action" value="download"><button><?= $e(t('eds_updater.download')) ?></button></form>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="eds-update__card"><h2><?= $e(t('eds_updater.backups')) ?></h2><p><?= $e(t('eds_updater.backup_help')) ?></p><?php if ($storage): ?><p><code><?= $e($storage) ?></code></p><?php endif; ?><p class="eds-update__muted"><?= $e(t('eds_updater.requirements')) ?></p></section>
</main>
<script>document.querySelectorAll('.eds-update form').forEach(form=>form.addEventListener('submit',()=>{if(form.querySelector('[name=action]').value==='download')return;form.setAttribute('aria-busy','true');form.querySelectorAll('button').forEach(button=>button.disabled=true);}));</script>
<?php
$content = ob_get_clean();
include ROOT_PATH . '/views/layout.php';
