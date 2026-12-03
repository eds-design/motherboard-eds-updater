# Changelog

[English documentation](README.md) | [Документация на български](README-BG.md)

## 0.2.0 — 2026-12-03

### Added

- Protected `modules/eds-updater/storage/` as the default storage location, without a required `config.php` setting or separate private directory.
- Automatic Apache `.htaccess` and `index.php` guards, with HTTP 403 checks for SQL, ZIP, JSON, PHP and nested files before writing runtime data.
- Verified migration from the legacy default storage directory, retaining the original files and refusing migration while an update is prepared or unfinished.
- English `README.md` and Bulgarian `README-BG.md`, with links between languages and Nginx storage-protection instructions.
- Release packaging that includes both READMEs, the changelog and license, and excludes tests and runtime storage contents.
- Tests for storage protection, legacy migration, recovery and preserving existing backups when overlaying a module release.

### Changed

- Store archived `.htaccess` and `.user.ini` files under inactive names so extracted server rules cannot override storage protection; restore their original names when installing or recovering files.
- Default the offline recovery tool to the module's storage directory; retain explicit external storage and recovery of older backups.
- Reuse a freshly migrated release cache without an unnecessary GitHub lookup.
- Update Bulgarian and English interface messages for storage protection and backup preservation.

### Validation and limitations

- Passed 54 file/package checks, 43 isolated Apache/MySQL integration checks and the release-packaging test.
- Verified that local Docker storage survives web-container recreation without a separate storage volume.
- An update to the next official Motherboard release is still pending; integration tests use synthetic releases in a disposable installation.
- Nginx rules protect storage only. Installing core updates still requires Apache maintenance rules; Docker images are not updated by this module.

## 0.1.0 — 2026-12-02

- Add localized module-list metadata, including the missing Bulgarian description.
- Use `eds-updater` for the module folder, slug, and URL; display `EDS Updater` in the interface.
- Keep `motherboard-eds-updater` as the project/repository name.
- Keep existing private storage and redirect the former admin URL.
- Initial admin-only Motherboard updater module with Bulgarian and English UI.
- Automatic stable-release checks every six hours during administrator visits.
- Explicit preparation and installation actions, pinned GitHub commit downloads.
- Archive validation, local-modification detection, module compatibility checks.
- Private SQL and file backups, verified Apache maintenance, fresh-request core migration.
- Pre-migration file rollback and documented offline coordinated recovery.
