# ⚡ Advanced Database Manager for Pelican Panel

<p align="center">
  <img src="https://img.shields.io/badge/Pelican_Panel-1.0.0--rc.4-blue?style=for-the-badge&color=6C5CE7" alt="Pelican Panel 1.0.0-rc.4">
  <img src="https://img.shields.io/badge/MySQL_%26_MariaDB-supported-blue?style=for-the-badge&color=a855f7" alt="MySQL and MariaDB">
  <img src="https://img.shields.io/badge/License-MIT-green?style=for-the-badge&color=2ecc71" alt="MIT License">
</p>

<p align="center">
  <img src="https://github.com/user-attachments/assets/34080af1-c1f3-4183-b05d-9f6a9d3204b1" alt="Database list with a size column and the backup menu" width="100%">
</p>

<p align="center"><b>Database sizes and one-click backups, right on the server's Databases page.</b></p>

---

## ✨ Features

- 📊 **Size column**: every database shows how much space it uses, cached for 60 seconds so the page stays fast.
- 💾 **One-click backups**: anyone with access to the server can create, download, restore and delete SQL backups, without phpMyAdmin or SSH.
- 🧹 **Cleans up after itself**: the newest 10 backups per database are kept, older ones are removed automatically.
- 🔐 **Follows subuser permissions**: create and download need `database.read`, restore needs `database.update`, delete needs `database.delete`.
- 🛡️ **Safe by default**: the database password never shows up in the process list, restores only touch the database being restored, and error messages never show the database host's login details.
- 🧩 **No panel files changed**: it adds to the existing Databases page, so panel updates don't break it.

---

## 🚀 Installation

**From the Plugin Hub**

1. In your panel, go to **Admin → Plugins → Browse Plugin Hub**.
2. Find **Advanced Database Manager** and click **Install**.

**From a zip**

1. Download `database-tools.zip` from the [latest release](https://github.com/laalaalaee/database-tools/releases/latest).
2. Go to **Admin → Plugins → Import from File**, pick the zip, then click **Install**.

Or use **Import from URL** with:

```
https://github.com/laalaalaee/database-tools/releases/latest/download/database-tools.zip
```

That's it. Every server's Databases page now shows a **Size** column and a **⋮** menu next to each database.

> **Updating from 1.1.x?** Click **Update** on the plugin in **Admin → Plugins**. Existing backups are kept.

---

## 🛠️ Requirements

- Pelican Panel **1.0.0-rc.4** (tested).
- The MySQL or MariaDB client tools on the panel server. The plugin finds `mariadb-dump` / `mysqldump` and `mariadb` / `mysql` by itself. Most panel servers already have them; if not:

  ```bash
  apt install mariadb-client
  ```

- The panel server must be able to reach your database hosts (it already does, to create databases).

> **Running the panel in Docker?** The official `ghcr.io/pelican/panel` image doesn't include the client tools. The size column still works, and backups show a clear "not available" message until the tools are installed in your image (`apk add mariadb-client`).

---

## ⚙️ Configuration

Everything works out of the box. To change something, add any of these to your panel's `.env` file:

| Key | Default | What it does |
|---|---|---|
| `DATABASE_TOOLS_RETENTION` | `10` | Backups kept per database. `0` keeps all of them. |
| `DATABASE_TOOLS_DISK` | `local` | Storage disk for backup files. |
| `DATABASE_TOOLS_PATH` | `database-backups` | Folder on that disk. |
| `DATABASE_TOOLS_SIZE_CACHE` | `60` | Seconds the size column is cached. |
| `DATABASE_TOOLS_BACKUP_TIMEOUT` | `300` | Seconds a backup may take. |
| `DATABASE_TOOLS_RESTORE_TIMEOUT` | `300` | Seconds a restore may take. |
| `DATABASE_TOOLS_MYSQLDUMP` | auto | Full path to the dump tool, if it isn't found by itself. |
| `DATABASE_TOOLS_MYSQL` | auto | Full path to the client, if it isn't found by itself. |

Backup files are stored in `storage/app/private/database-backups/server-<id>/<database>/`, which is not reachable from the web. Downloads use a signed link that expires after 10 minutes.

---

## ❓ Troubleshooting

<details>
<summary><b>"Backups are not available yet"</b></summary>

The panel server has no MySQL or MariaDB client tools. Install them with `apt install mariadb-client` (or `apk add mariadb-client` in Docker), then try again. No restart needed.
</details>

<details>
<summary><b>"Something went wrong. A panel admin can find the details in the panel log."</b></summary>

The real error is in `storage/logs/laravel-<date>.log` in your panel folder. It is hidden from the page on purpose, because it contains the database host's admin user and address. Usual causes: the panel can't reach the database host, or the host's login in **Admin → Database Hosts** is wrong.
</details>

<details>
<summary><b>Big databases time out</b></summary>

Raise `DATABASE_TOOLS_BACKUP_TIMEOUT` and `DATABASE_TOOLS_RESTORE_TIMEOUT` in `.env`. A web request still has to stay open for the whole backup, so keep very large databases on your own backup system.
</details>

---

## 🗑️ Uninstall

**Admin → Plugins → Uninstall**, and the Databases page goes back to stock.

Uninstalling removes the backup list, but the backup files stay on disk. Download any you want to keep first. To delete the files too, run this in your panel folder:

```bash
rm -rf storage/app/private/database-backups
```

---

## 📄 License

[MIT](LICENSE) © laalaalaee
