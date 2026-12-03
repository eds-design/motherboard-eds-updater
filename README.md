# EDS Updater for Motherboard — 0.2.0

**English** | [Български](README-BG.md)

[Changelog](CHANGELOG.md)

Project/repository: `motherboard-eds-updater`. Module folder and identifier: `eds-updater`.

A standalone module for checking and installing updates to the **Motherboard core
application** through the admin interface. It does not independently update other modules.

## Behavior

- Checks the official GitHub stable release when an administrator visits, at most
  once every six hours. No cron job and no installation without a button click.
- **Check now** → **Prepare update** → **Back up and update**.
- Requires current administrator privileges; actions use POST and CSRF validation.
- Downloads a specific commit over HTTPS from `michaelstaake/Motherboard`.
  Does not use `main`, user-supplied URLs or unverified redirects.
- Validates ZIP paths, duplicate names, symlinks, size limits, PHP syntax,
  the required PHP version and the version number inside the package.
- Compares installed core files with the official package for the installed version.
  Stops on local changes, missing core files or conflicts with an added module.
- Preserves `config.php`, the encryption key, attachments and third-party modules,
  including EDS Warranty Cards. Modules bundled with the core are updated with it.
- Preserves hosting `.htaccess` and `.user.ini` files. If an official release changes
  them, a manual update is required; upstream server-rule changes are not silently skipped.
- Backs up the database, configuration and **all replaced/deleted files**.
  This is a rollback backup for a specific update, not a complete site backup.
- Blocks new HTTP requests using a temporary `.htaccess` rule and verifies an actual
  HTTP 503 response from the application's own address before changing code.
- Writes each file using an atomic rename; updates `version.php` last.
  A fresh internal HTTP request loads the new core and runs its migrations.
  The site reopens after verifying the version, database schema and active modules.
- Automatically restores files after a caught failure before migrations begin.
  Once migrations have started, failures leave maintenance enabled instead of
  rolling back code alone.
- English and Bulgarian interface. Administrators can download the recovery backup
  for the most recent operation.

## Requirements and limitations in 0.2.0

- Motherboard **26.100+**, PHP **8.4+**, `curl`, `zip`, `pdo_mysql`.
- Apache with `mod_rewrite`, working `.htaccess` files and `AllowOverride`.
  Nginx storage protection is documented below; installation still requires Apache
  for maintenance mode. Docker image upgrades are not supported.
- Write access to the application root, files being replaced and `.htaccess`;
  enough disk space for two extracted packages, file backups and the SQL dump.
- Access to GitHub and from PHP to the application's own `BASE_URL`. Reverse proxies,
  WAFs or Basic Auth can interfere; failed verification stops the update.
- Write access to `modules/eds-updater/storage/`. Protection against direct HTTP
  access is checked before writing cache data, preparing or installing updates,
  and generating backup downloads.
- The database must use InnoDB tables. Views, triggers, events and stored routines
  require a manual update; the module refuses to create an incomplete backup of them.
- Before installation, all staff must finish working, and external jobs, CLI scripts
  and integrations that write to the database must be stopped. HTTP maintenance
  does not interrupt requests already running or external database connections.
- PHP/FPM/hosting timeouts, an unexpected shutdown or insufficient disk space can
  interrupt the operation. Recovery through a broken core is not guaranteed;
  an offline recovery procedure is provided.
- GitHub release archives are not signed by this module. HTTPS and the pinned
  commit identify the source; SHA-256 checks detect changes to prepared files.
- Third-party module compatibility is checked against declared version bounds.
  This does not prove functional compatibility with every future release.

## Installation

If an older installation uses the `motherboard-eds-updater` module folder, disable
that module, replace it with `eds-updater` and enable the new identifier.
Do not leave both copies active. The existing private directory
`.eds-updater-<installation-hash>`, cache and backups are preserved.
The former `/motherboard-eds-updater` URL redirects to `/eds-updater`.

1. Extract the package and upload the **`eds-updater`** folder to `public_html/modules/`.
   The module entry point becomes `public_html/modules/eds-updater/index.php`.
2. Sign in as an administrator → **Settings → Modules** → enable **EDS Updater**.
3. Open **Updates** in the navigation and click **Check now**.
4. The module automatically uses **`modules/eds-updater/storage/`**. No separate
   directory or `config.php` change is required. The PHP user needs write access.
   On Apache, the module creates/repairs `.htaccess` with `Require all denied` and
   a protected `index.php`; it verifies HTTP 403 for SQL, ZIP, JSON, PHP and a nested
   file. Accessible content, a 404, a redirect or a request error stops the operation.
5. When a newer version is available, click **Prepare update**. This downloads and
   checks the package without changing the application. Review the result and file list.
6. Once work in the system has stopped, confirm this in the form and click
   **Back up and update**. Do not submit the form again.
7. After a successful update, open a service job and a warranty card; check preview
   and printing. Download the recovery backup and keep it in a private location.

Test on a copy of the installation first. Local tests do not verify the PHP
extensions, permissions or restrictions of a particular shared-hosting account.

## Storage and updating the module itself

`storage/` contains the cache, prepared packages and backups. It lives inside the
module folder, but direct HTTP access is denied. Do not add rules that allow access.
Server configuration files from packages (`.htaccess` and `.user.ini`) are stored
under inactive names, `.eds-stored-htaccess` and `.eds-stored-user-ini`, so they cannot
change storage protection. Installation and recovery restore their original names.

When updating **EDS Updater**, upload the new code over the existing module folder.
**Do not delete or replace the entire `storage/` directory.** Only the supplied
`.htaccess`, `index.php` and `.gitignore` guard files should be overwritten.
Motherboard updates also preserve this directory because they exclude the entire
`eds-updater` module. Deleting the module folder to uninstall it also deletes
any backups stored inside it.

When upgrading from 0.1.x, the legacy default storage directory
`.eds-updater-<installation-hash>` is copied automatically during the first storage
protection check. Copies are verified with SHA-256; the originals remain intact.
After an interruption, copying resumes only if existing copies match the originals.
A prepared or unfinished update blocks migration: complete it or recover using the
previous module version first. Do not replace the module during a Motherboard update.
Two installations cannot share the same storage directory.

An explicitly configured `EDS_UPDATE_STORAGE` remains in use and is not migrated
automatically. An external private directory remains an optional configuration:

```php
define('EDS_UPDATE_STORAGE', '/home/ACCOUNT/private/eds-updater');
```

This explicit path must be outside the entire DocumentRoot and permitted by
`open_basedir`. Do not remove the setting before arranging to transfer existing backups.

### Nginx

Nginx does not read `.htaccess` files. Add **both** rules to the relevant `server`
block, adjusting the prefix if Motherboard is installed in a subdirectory:

```nginx
location = /modules/eds-updater/storage {
    return 403;
}
location ^~ /modules/eds-updater/storage/ {
    return 403;
}
```

Run `nginx -t`, then reload the configuration. `^~` prevents a general PHP regex
location from handling files inside storage. Apply the restriction to every public
virtual host/alias serving this installation, including Nginx in front of Apache.
A check through `BASE_URL` cannot verify other domains or aliases.

**These rules protect storage; they do not enable updates on a pure Nginx setup.**
Automatic maintenance mode and installation still require Apache with working
`.htaccess` rules. Adding the rules above does not change this requirement.

Documentation: [Apache Require](https://httpd.apache.org/docs/2.4/mod/mod_authz_core.html#require),
[Nginx location](https://nginx.org/en/docs/http/ngx_http_core_module.html#location).

## Backups and interrupted updates

The protected directory contains `state.json`, a lock file, the release-check cache
and `jobs/<id>/`. Each preparation attempt gets its own directory. `backup/` contains:

- `database.sql` — all supported tables, including module tables;
- `config.php` — configuration and the permanent encryption key;
- `files/` and `files.json` — previous versions of changed files, permissions and hashes;
- `htaccess.original` — the exact file from before the temporary maintenance rule.

Backups and prepared packages are not deleted automatically. After a verified
successful update, you can move old `jobs/` directories to another private location.
Do not delete the current operation during an update. Do not upload backups to
public directories or GitHub.

After an error or interruption, inspect `state.json` using File Manager/SSH:

1. Keep maintenance mode enabled and stop all external jobs.
2. If the phase is `migrating` or `recovery_required`, restore the **matching**
   `jobs/<id>/backup/database.sql` to this installation's database through hosting access.
   If migrations created new tables, restore into a clean target database or remove
   the new tables under a reviewed recovery plan. The SQL dump replaces backed-up
   tables but does not delete unknown new tables.
3. After restoring the database, run the following with PHP 8.4+ as a user with
   the necessary file permissions:

   ```bash
   php /path/to/public_html/modules/eds-updater/tools/recover.php \
     --root=/path/to/public_html \
     --database-restored
   ```

   For an external directory, add `--storage=/home/ACCOUNT/private/eds-updater`.

4. Only when the phase is `backing_up` or `installing` and migrations **have not
   started**, you may use `--before-migrations` instead of `--database-restored`.
5. The script verifies the backup, restores previous files, removes files newly
   added by that operation, and restores the original `.htaccess` **last**.
   It does not connect to or restore the database for you.
6. Check login, service jobs and modules before staff resume work.

Without SSH: restore the database through the hosting panel, then copy `backup/files/`
into the application root according to the logical paths in `files.json`. Use
`stored_path` as the source when present. Imported older backups may use
`.eds-stored-htaccess`/`.eds-stored-user-ini` without `stored_path`; restore the names
`.htaccess`/`.user.ini` only when restoring files into the application root.
Remove only files with `hash: null` in `files.json` and restore the original
`.htaccess` last. Ask hosting support to run the recovery script to unblock future
updates. Keep maintenance enabled until the files and database match the same version.

## Development checks

With PHP 8.4+ and ZIP:

```bash
php eds-updater/tests/run.php
```

`tests/integration.php` refuses to run outside the disposable `eds_update_test`
database on Docker host `eds-updater-test-db` with `EDS_UPDATE_TEST=1`.
It uses the real Motherboard loader, controllers, login/CSRF, Apache and MySQL.
It creates synthetic releases only in a copy under `/tmp`; it does not publish
releases or update a real installation. SQL restoration is checked in a separate
temporary database.

For the existing local Motherboard Docker image, prepare a PHP test image using
`FROM motherboard-app-web:latest`, `RUN docker-php-ext-install zip` and
`ENTRYPOINT []`, tagged `eds-updater-test:local`. Then run:

```bash
bash eds-updater/tests/docker-integration.sh /absolute/path/to/motherboard-app
```

The script uses only Git-tracked core files and the warranty module code, creates
its own sample records, publishes no ports and removes temporary containers,
network and data on completion. A local MySQL 8.4 Docker image is required.

Development work does not change core files in the working checkout. During an
actual update, the only temporary hosting-configuration change is the `.htaccess`
maintenance rule.

## Release package

From the repository root:

```bash
python3 tools/package.py ../eds-updater-0.2.0.zip
```

The script includes module code, both READMEs, CHANGELOG and LICENSE. It excludes
tests and **does not traverse runtime storage contents**. Only the three storage
guard files are included in the ZIP. Use this script instead of zipping an installed
module folder. The storage `.gitignore` excludes runtime files from Git; do not
force-add them with `git add -f`.

Check runtime-data exclusion and preservation of existing backups when extracting
a release over a module: `python3 -B tools/test_package.py`.

With Docker and a bind mount for `public_html`, storage remains on the host and
survives web-container restarts/recreation. No additional volume is required.
