# Changelog

## 1.2.1 (2026-12-05)

### Security
- The temporary folder used during backups and restores is now private to the panel user (mode 0700), so other system users can't read a dump while it is being made.

### Changed
- The temporary database login file is written with Laravel's file helper instead of direct PHP file calls, as required by the plugin review on pelican.dev. It is still private (mode 0600).

## 1.2.0 (2026-12-05)

### Added
- Automatic backups: every 6 hours, every day or every week, per database, from the new **Automatic Backups** menu item (needs `database.update`). The newest 7 are kept (`DATABASE_TOOLS_AUTO_KEEP`), and `DATABASE_TOOLS_AUTO_BACKUPS=false` turns the feature off panel-wide.
- Backup lists mark automatic backups with "Auto:".

### Security
- Raw database errors are no longer shown on the page. They could show the database host's admin user and internal address to anyone with server access. The page now shows a short message, and the full error goes to the panel log.
- The database host password is passed in a private temporary file (mode 0600) instead of an environment variable.
- Restores run with `--one-database`, so statements aimed at any other database are skipped.

### Fixed
- The backup menu showed only overlapping icons for users with Pelican's icon button style turned on. It is a normal labelled menu again.
- Works with MariaDB 11.4+ client tools, which otherwise refuse database hosts without TLS.

### Changed
- Finds `mariadb-dump` and `mariadb` automatically and falls back to `mysqldump` and `mysql`. This avoids MariaDB's "deprecated program name" warning.
- When the client tools are missing, the page shows a clear "not available" message instead of a failed backup.
- Restore asks for confirmation with a note that the current data is replaced.
- `DATABASE_TOOLS_RETENTION` now counts manual backups only, so automatic backups never push them out.
- Update URL moved to `pelican.dev`.
- New README and this changelog. Tested on Pelican Panel 1.0.0-rc.4.

## 1.1.2 (2026-10-21)
- Set `update_url` in `plugin.json`, needed for the Plugin Hub.

## 1.1.1 (2026-10-20)
- Restore passes the dump to `mysql` on standard input instead of using `sh -c`.
- Each backup file gets a unique name. Two backups made in the same second used to share one file.

## 1.1.0 (2026-10-20)
- Support for Pelican Panel 1.0.0-rc.1.
- Restore works on the official Docker image, which has no `bash`.
- Actions follow database permissions: `database.read` to create or download, `database.update` to restore, `database.delete` to delete.
- PHP namespace is now `Laalaalaee\DatabaseTools`.

## 1.0.0 (2026-05-18)
First release: database size column, one-click backup, download, restore and delete, automatic retention, and cleanup of backup files when a database or server is deleted.
