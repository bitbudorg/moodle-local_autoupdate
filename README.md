# local_autoupdate – Automatic updates for Moodle 4.5 to 5.3

Author: bitbud (info@bitbud.org) · Licence: GNU GPL v3 or later · [Deutsche Fassung](README.de.md)

This plugin updates a Moodle site **manually or automatically**, covering both Moodle core and all additional plugins. Before every update it saves the **database and the Moodle code** as a *rollback point* (optionally moodledata as well). If any step fails, the rollback point is **restored automatically**. If even that fails, the site stays in maintenance mode and the administrators get exact instructions for a manual restore. An e-mail report goes to the configured addresses after every run. The Pro edition also makes **complete, consistent backups of the running site** on a schedule.

Languages: Chinese (Simplified), English, French, German, Italian, Japanese and Spanish (`lang/<code>/local_autoupdate.php`). More languages can be added through AMOS or a language pack.

## Installation

1. Upload the ZIP file under *Site administration › Plugins › Install plugins*, or copy the `autoupdate` folder to `local/autoupdate` (Moodle 5.1 and later: `public/local/autoupdate`).
2. Confirm the upgrade.
3. Open *Site administration › Plugins › Local plugins › Auto update*. The overview opens; the tabs *Overview · Update planning · Rollback · Backups · Requirements · Settings* lead through the plugin.

**After the installation nothing happens automatically:** the plugin starts in *manual* mode and its scheduled task is disabled. The overview shows the first steps – check the requirements, review the rollback settings (ideally test a restore on a copy of the site), then switch automatic updates on under *Update planning*. From then on the plugin installs **minor updates and plugin updates automatically** every night at 03:00 (time zone of the site) with Moodle's own cron, in the free Basic edition too; the scheduled task is enabled only while automatic updates or scheduled backups are on. It needs no additional programs and works with the rights of the web server user and a standard Moodle installation (see *Programs: used when present, built-in otherwise*).

Optionally check the requirements as the **cron user**: `sudo -u www-data php local/autoupdate/cli/update.php --check`

## The overview

- A **status box** says at a glance whether the site is up to date, which update is available ("Update now"), whether an update is running (with a link to its progress) or what blocks updates.
- Four **cards**: automatic updates (schedule and next run), update mode, rollback points or backups, requirements – each links to the page where it can be changed.
- **Available updates** of Moodle and the plugins; before an update to a new Moodle version also the **compatibility of every additional plugin** and what will happen to it.
- **Disabled plugins** (if an update had to take incompatible plugins out) and the **history** of all runs with links to their details.

The page never waits for moodle.org: if the update information is older than 6 hours, it is fetched **in the background** ("Looking for updates in the background …") and the page updates itself. All pages and settings can be used meanwhile.

## Update planning (tab)

**What is updated?** Bug-fix releases (default, e.g. 5.3.1 → 5.3.2) · bug fixes including weekly builds (5.3.2 → 5.3.2+) · new Moodle versions (Pro, e.g. 5.2 → 5.3, with compatibility check of all plugins) · plugins only. Plugin updates on/off, handling of incompatible plugins.

**Several Moodle updates available** (e.g. 5.2.4 installed, 5.2.6 and 5.3.1 available):

| Option | Effect |
|---|---|
| **Step by step** (default) | First the newest release of the installed version (5.2.6); the next Moodle version (5.3.1) with the following run. Each step has its own rollback point. |
| Directly to the newest version | One update to the newest allowed version. Faster, but a bigger step. |
| Highest Moodle version (Pro) | Upper limit for new versions, e.g. "at most 5.2" (minor updates of the limit branch continue). |
| Waiting time after a release | Automatic updates install a release only after it has been out for 1–30 days (build date). Manual updates are not affected. |

**When?** *Manual* (default after installation) or *Automatic*. Selecting *Automatic* shows what will happen: at the chosen times the site switches to maintenance mode without further confirmation, saves a rollback point and replaces its code.

- **Basic:** fixed daily at **03:00 in the time zone of the site** (*Site administration › Location › Time zone*); the page shows it and cannot change it.
- **Pro:** freely chosen times with patterns: daily, working days (Mon–Fri), weekly on chosen weekdays (e.g. *every Sunday at 01:00*), monthly (e.g. *on the last Saturday of the month at 02:30*). Plugin updates can run **together with the Moodle updates** or on **their own schedule** (e.g. plugins daily, Moodle weekly).
- The page previews the **next runs** and shows when Moodle cron last ran.

The scheduled task `\local_autoupdate\task\scheduled_update` runs every minute and only checks whether a time slot is due, so changing the schedule never requires editing tasks. A slot missed because cron did not run is caught up within 6 hours ("with the next cron run"); later it is skipped. While an update or backup is running, a due slot waits. Instead of the scheduled task a system cron job can start the update (*Trigger › System cron job*, see *Starting an update*).

The time zone of the site must match the server (the *Requirements* tab warns otherwise). The test script `reset.sh` sets it from the server's time zone.

## Rollback (tab)

Every update runs like this:

1. Check the requirements
2. Switch on maintenance mode
3. Save the database tables and the Moodle code as a **rollback point** in `moodledata/local_autoupdate/rollback/`
4. Carry out the update
5. If anything fails: restore the rollback point automatically, check the site, switch maintenance mode off

**If the restore or its verification fails, maintenance mode is never switched off** – otherwise moodledata, database and code could become inconsistent. The rollback point is kept, and the administrators receive step-by-step instructions (also in `RESTORE.txt` of the rollback point).

| Setting | Values (default in bold) |
|---|---|
| Include moodledata in the rollback point | **No** / Yes – usually not needed: an upgrade changes database and code, files in moodledata stay valid |
| Pre-sync (Pro) | **On** – moodledata is mirrored while the site is still online; in maintenance mode only the changes are copied (with rsync if installed, otherwise with the built-in synchronisation in PHP). Without pre-sync, moodledata is archived completely in maintenance mode, which makes the update **much slower** on large sites (the page warns about this). |
| Exclude from the moodledata backup | Paths relative to moodledata, one per line (e.g. `repository/videos`); both editions; also used by backups |
| Keep after a successful update | **7 days** (0–30) |

Caches, sessions, temporary files, locks and the plugin's own directory (`local_autoupdate`, which contains rollback points and backups) are never included; `trashdir` is.

**Retention:** problems sometimes show up only after an update, so the rollback point of the latest successful update is kept for the chosen number of days and replaced by the next one. Rollback points of failed runs and protected ones are kept until you delete them. Restoring an old rollback point loses all data entered since then; before a manual restore the plugin creates a new rollback point of the current state.

With pre-sync the mirror (`rollback/moodledata-mirror`) stays in place, so the next run only copies the changes. A restore from the mirror is exact (like `rsync --delete`: files created by the failed update are removed); a restore from an archive overwrites the saved files and leaves newer files in place.

## Backups (tab, Pro)

Complete backups of the **running site** – independent of updates and without maintenance mode:

- Database, Moodle code and (optionally, default on) moodledata in **one consistent state**: moodledata is copied before and after one snapshot of the database, so every file the database refers to is contained (Moodle's file pool only adds files; deleted files go to `trashdir`, which is included).
- Every backup is a complete copy whose unchanged files are **hard links** to the previous backup (fast, space-saving, each backup restorable on its own) – with rsync, or with the built-in synchronisation in PHP if rsync is missing.
- Scheduled (own schedule like in *Update planning*, default 01:00 when switched on) or **Back up now**.
- Location: default `moodledata/local_autoupdate/backups`, or any absolute directory outside the Moodle code (e.g. another disk). **Backups are never included in other backups** (the backup and rollback directories are always excluded).
- Retention: **grandfather-father-son** (default: 7 daily, 4 weekly, 6 monthly) / last N backups / N days. The newest backup and protected backups are always kept.
- Restore any backup from the list (maintenance mode during the restore, a rollback point of the current state is created first), protect, delete.

## Settings (tab)

| Setting | Values (default in bold) |
|---|---|
| E-mail notification | **Enabled** / Disabled; addresses (preset with the primary administrator's address; if the field is empty, the primary administrator is notified) |
| Licence key | Empty = Basic edition |
| Advanced | Files to keep, wait time for cron, PHP memory limit, HTTP check, program paths (incl. rsync) |

At the top of the overview a **card** shows whether all requirements are met. The individual checks are listed on the **Requirements** tab:

- System: Linux, `proc_open`/`exec`, PHP CLI, PHP version for the target release, zip, cron, scheduled task, time zone of the site matches the server
- Database and programs: MySQL/MariaDB/PostgreSQL; tar, mysqldump/mysql or pg_dump/pg_restore, git, rsync – each one is optional (a missing program is shown as a *Note* with the built-in replacement that is used)
- No Moodle upgrade may be pending (code and database must match)
- **Composer**: only for git installations whose `vendor/` directory must be refreshed (from 5.1 on and with an existing `vendor/`); without composer such a site is updated with the download package, which contains all libraries.
- Files: write access to the code, work and backup directories; git checkout without local changes; files in moodledata belong to its owner (only if moodledata is backed up; cached for 6 hours)
- **Disk space**: the sizes of the code and the database (and moodledata if included) are measured and cached for 6 hours ("Recalculate sizes"). The plugin derives the space needed for two rollback points (update plus safety point before a manual restore), for staging the new code and for the unpacked SQL file during a restore, per file system.
- Updates: age of the update information, plugin installation allowed, notes on core updates that need manual action

**Plus versions** (e.g. 5.3.2+) are the weekly builds of a stable branch with the fixes since the last release. With "Minor with plus versions" the plugin also installs them: from the download package `moodle-latest-<branch>.zip`, or in git installations from the head of `MOODLE_<branch>_STABLE`. It always takes the newest build of the installed branch, which may be newer than the build announced by the update check. The default "Minor without plus versions" installs full releases only.

## Incompatible plugins

Before an update to a new Moodle version (e.g. 5.2 → 5.3) every installed additional plugin is checked against the target version: `$plugin->supported` and `$plugin->incompatible` from the plugin's `version.php`, and the Moodle Marketplace for a plugin version released for the target branch.

| Result | Meaning | What the update does |
|---|---|---|
| Compatible | The plugin declares support for the target version, or the Marketplace lists the installed version for it. | Nothing special. |
| Update required | A newer version supports the target version. | Takes the plugin out before the core upgrade and installs the new version afterwards (plugins that depend on it are taken out briefly and put back). |
| Unknown | No information either way; the plugin may work. | Keeps it; if the upgrade fails because of it, see below. |
| Incompatible | The plugin declares itself incompatible or supports only older versions, and no suitable version exists. | Depends on the setting *Incompatible plugins*. |

**Incompatible plugins** (setting):

- **Disable incompatible plugins and update** (default): the code of the plugin is moved out of the code base into `moodledata/local_autoupdate/setaside/<job>/` – Moodle then treats it as "missing from disk", its data stays in the database. Plugins that depend on it are disabled as well. The overview lists disabled plugins with the reason (declared incompatible, requires a newer Moodle, officially supported only up to an older version, upgrade failed). Install a compatible version later, uninstall them, or **download the kept code as a ZIP** (folder layout as expected by *Install plugins*) for a manual installation attempt **at your own risk** – useful for own developments that are not in the plugins directory and for plugins that work despite their version information. Moodle refuses a plugin whose version.php declares it incompatible (`$plugin->incompatible`) or requires a newer Moodle (`$plugin->requires`). Make a backup first: manual installations are not covered by the automatic rollback. The kept code can be deleted on the overview. In addition, an update that **fails because of an additional plugin** (Moodle names it in the upgrade output) is restored from the backup and **tried again without that plugin** – at most three attempts. If the new version of a plugin fails, the update is repeated without that plugin update, and that plugin version is not offered again.
- **Do not update to the new Moodle version**: the update to the new version is postponed; minor updates of the installed version continue. The administrators get one e-mail listing the plugins.
- **Try anyway**: updates with all plugins; if this fails, the backup is restored automatically.

If an update to a release failed and was rolled back, the **automatic** update does not try this release again every night (each attempt means downtime). The overview says so; start it manually after checking the cause. Plugin updates continue.

**Own files in the code directory.** Because a core update replaces the code directory completely, the *Requirements* tab compares it with the file list of the installed Moodle release and lists everything that is neither part of Moodle nor of an installed plugin nor on the list of files to keep (e.g. `robots.txt`, verification files, own scripts, folders of plugins that were never installed). Selected entries are added to *Files to keep* with one click. The file list is stored after every core update made by the plugin; for the installed version it is fetched once from download.moodle.org (about 80 MB, by the scheduled task or with *Fetch file list now*). For a weekly build the matching build is used if available, otherwise the release it is based on. Git installations are not checked: a checkout leaves files that git does not track in place.

Every single plugin update is installed on its own: a plugin package that cannot be downloaded or validated is skipped, the other plugins are updated nevertheless.

## Starting an update

| Type | How |
|---|---|
| Manual, web | *Overview* tab › *Update now* → ad hoc task → runs in the background with the next cron run; the browser switches to the progress page |
| Manual, CLI | `php local/autoupdate/cli/update.php --run` (progress bar on the console, `-v` for the full log) |
| Automatic, scheduled task | Default; times on the *Update planning* tab |
| Automatic, system cron job | Set the trigger to "System cron job (CLI)", then add for example `30 3 * * * php /var/www/moodle/local/autoupdate/cli/update.php --auto --background` to the cron user's crontab |

Rollback: *Rollback* tab or `php local/autoupdate/cli/rollback.php --list | --restore=<ID> | --delete=<ID>`. Backups (Pro): *Backups* tab or the same script with `--backups` (e.g. `--backups --list`, `--backups --restore=<ID>`); `--create` starts a backup.

### Following a running job

- **Web:** the progress page (*Overview › Show progress*, opened automatically after *Update now* or a restore) shows a progress bar, the list of steps with the current one highlighted, the elapsed time and the last log lines. It keeps working while the site is in maintenance mode: the maintenance page that visitors see carries the progress data, and the page reads it from there. A restore of the database ends all login sessions; the page still shows the result and then asks you to log in again.
- **CLI:** `cli/update.php --run` and `cli/rollback.php --restore` show a progress bar (`[3/7] [#######.....] 33 %  Replace the Moodle code`); `-v`/`--verbose` prints the full log instead. A job started in the background (`--background`, web, scheduled task) can be followed with `php local/autoupdate/cli/progress.php` (latest job) or `--job=<ID>`; `--once` prints the state once.

### File owners and running as root

The plugin never leaves files owned by root behind:

- The CLI scripts restart themselves as the owner of the Moodle code (`runuser`) when they are started as root, so caches written while Moodle boots belong to the web server user. If the code itself belongs to root, the script keeps running as root and hands new files in moodledata back to the owner of moodledata when it ends.
- The runner reads the owners of the code (`version.php`) and of moodledata. New code gets the owner of the existing code and the modes 644/755 (`config.php` keeps its mode, e.g. 640). `upgrade.php`, `purge_caches.php` and the health check run as the owner of moodledata; git and composer run as the owner of the code. Backups, logs and status files belong to the owner of moodledata (backups 0750/0640).
- The HTTP check only accepts status codes 200–399, so a 403 after the update causes a rollback.

## Robustness: no PHP timeouts, no memory problems

- The web interface never runs an update itself. It creates an ad hoc task, and cron starts the runner **detached in the background**, so web server timeouts do not matter.
- An update replaces the code the plugin itself lives in. The work is therefore done by a **standalone runner** (`runner/run.php` + `runner/engine.php`). It does not load Moodle and is copied to `moodledata/local_autoupdate/runner/` before every run.
- All PHP processes (runner, `upgrade.php`, plugin installation) run with `max_execution_time=0` and the configured `memory_limit` (default 1024M).
- Dumps, archives and compression use file streams (database cursors, unbuffered queries) or external programs, so no large data is held in PHP memory.
- Running cron processes are asked to stop after their current task (SIGTERM, Moodle's graceful shutdown) before the backup starts.

## Programs: used when present, built-in otherwise

The plugin tests what is available and uses the faster programs when they are there and work; otherwise it uses its own PHP replacement. The *Requirements* tab shows which one is used ("Note: mysqldump not found – the built-in database backup in PHP is used instead").

| Task | Program (if available) | Built-in replacement |
|---|---|---|
| Database backup | `mysqldump` / `pg_dump` (+ `pg_restore`) | `local_autoupdate_dbdump`: SQL dump with mysqli/pgsql, tables with all indexes, keys, constraints and sequences (`db.sql.gz`) |
| Database restore | `mysql` / `pg_restore` | the same class loads the dump statement by statement (PostgreSQL in one transaction) |
| Code and moodledata archive | `tar` | `local_autoupdate_archive`: ZIP with file modes and symbolic links (`code.zip`) |
| moodledata copies (pre-sync, backups, exact restore) | `rsync` | `local_autoupdate_filesync`: the same in PHP (compares size and modification time, copies changed files, deletes removed ones, hard links unchanged files to the previous backup; slower with very many files) |
| Core update | `git` (git installations) | download package from download.moodle.org (also for git installations, e.g. without access to the git server) |
| Composer | `composer` | not needed with the download package |

If a program exists but fails (e.g. no access to the database socket), the built-in replacement is used for that run. The built-in dump is plain SQL and can also be loaded by hand (`gunzip -c db.sql.gz | mysql …` or `| psql …`); the ZIP archive can be unpacked with `unzip`.
- Job state and the list of backups are kept in the file system (`jobs/*.status.json`, `manifest.json`), not in the database, so a database restore cannot overwrite them.

## What an update does

```
Check the requirements
→ (Pro, optional) pre-sync of moodledata while the site is still online
Maintenance mode on (climaintenance.html, also stops new cron runs)
→ wait until running cron processes have finished (otherwise cancel without changes)
→ rollback point: database (all tables with the prefix), code (tar.gz or zip), optionally moodledata (changes into the mirror, or archive)
→ take incompatible plugins and plugins with a version for the new Moodle version out of the code base
→ core update: package from download.moodle.org (checksum and version verified) or git checkout v<version>
     new code is assembled in a staging directory: package + config.php + installed additional plugins
     + plugins removed from core + "files to keep"; then the code directory is replaced as a whole
     (no stale files; what is not taken over is logged and stays in the rollback point)
     composer install --no-dev --classmap-authoritative, if required
→ admin/cli/upgrade.php → plugin updates, one by one (Moodle's own mechanism), reinstall of the taken-out plugins → upgrade.php
→ if this fails because of an additional plugin: restore the backup and try again without it (setting "Disable")
→ health check (database, no pending upgrade) → maintenance mode off → HTTP check of the login page
→ apply rollback point retention → e-mail report
```

If a step fails after the backup, the code is restored from the archive and the database is reset to the backup:

1. The dump is checked first (complete and readable: `Dump completed` at the end of the MySQL dump, a full read of the PostgreSQL dump), before anything is removed.
2. The Moodle database is then **removed completely**: every table with the Moodle prefix with all its indexes, keys and constraints, every view and, on PostgreSQL, every sequence. The runner checks that no Moodle object is left. Leftovers of the failed upgrade can therefore never cause duplicate errors.
3. The **complete dump** is loaded (MySQL: `mysql < dump`; PostgreSQL: `pg_restore --single-transaction --exit-on-error`; without these programs the built-in loader).
4. The result is verified: the tables must be exactly those of the backup, and the Moodle version in `mdl_config` must match the backup.

Tables of other applications in the same database (other prefixes) are left alone, which is why `DROP DATABASE` is not used; for Moodle the result is the same as a newly created database. Before any change the runner checks that the database user may create and drop tables.

The site is then checked and maintenance mode is switched off. If this fails too, **maintenance mode stays on**, and the e-mail ("ROLLBACK FAILED") contains step-by-step instructions with the exact commands for this site (paths, database, owners) for a manual restore. The same instructions are stored as `RESTORE.txt` in every rollback point and backup. Maintenance mode is only ended after a restore whose result was verified.

The e-mail report contains the result ("Successful"/"Failed"), the type and trigger, time and duration, the version before, after and targeted, the updated and reinstalled plugins, disabled plugins, the number of attempts, the backup, deleted old backups and the error message. For failures it adds the last 40 log lines and a link to the log. If Moodle itself no longer works, the runner sends a plain-text mail itself, using Moodle's SMTP settings (PHPMailer from Moodle core, copied next to the runner) or, without SMTP, PHP `mail()`.

## Basic and Pro edition

| | Basic (free) | Pro (Moodle Marketplace) |
|---|---|---|
| Automatic and manual updates (scheduled task, system cron job, web, CLI): minor updates and plugin updates | ✓ | ✓ |
| Rollback point before every update, automatic rollback, manual restore | ✓ | ✓ |
| moodledata in the rollback point, exclusions | ✓ | ✓ |
| Pre-sync of moodledata (short downtime) | – | ✓ |
| Built-in replacements for missing programs | ✓ | ✓ |
| Handling of incompatible plugins (disable, retry without the plugin) | ✓ | ✓ |
| Requirements check, e-mail report | ✓ (one address) | ✓ (any number of addresses) |
| Major updates (e.g. 5.2 → 5.3) with compatibility check of all plugins, highest version | – | ✓ |
| Update times | daily 03:00 (time zone of the site) | free (daily, working days, weekly, monthly), separate schedule for plugins |
| Protect rollback points | – | ✓ |
| Backups of the running site (scheduled, consistent, hard-linked snapshots, retention schemes, restore) | – | ✓ |

If Pro features are selected in the settings without a valid key, the plugin shows a notice and works as the Basic edition (minor instead of major updates, 03:00 daily, first address only, no pre-sync, no scheduled backups).

There is **one** package. A Pro key is an Ed25519-signed token, verified offline (PHP extension sodium). It lists the sites it is valid for (`wwwroot` without the scheme, e.g. `moodle.example.org` or `example.org/moodle2`), so pricing can follow the number of instances. Sites may contain the wildcards `*` and `?` (e.g. `*.example.org`); a key for all sites (`*`) must expire.

### Licence keys (vendor tool)

The tool `vendor-tools/license_tool.php` is **not** part of the plugin package. Every issued key is logged in `issued_keys.csv` next to the tool. Keep `license_private.key` secret.

```bash
php license_tool.php init --plugin=/path/to/autoupdate        # once: key pair, public key into the plugin (again: only writes the public key)
php license_tool.php sign --sites=moodle.example.org --customer="Customer Ltd" --licence=C-0001 --expires=2027-12-31
php license_tool.php reissue --key=<old key> --add-sites=lms.example.org         # more instances
php license_tool.php reissue --key=<old key> --expires=2028-12-31                # renewal
php license_tool.php revoke --licence=C-0001 --plugin=/path/to/autoupdate        # keys issued until now
php license_tool.php revoke --licence=C-0001 --before=all --plugin=/path/to/autoupdate   # licence completely
php license_tool.php verify --key=<key> --site=moodle.example.org
```

A key cannot be changed: to add instances or renew, a new key with the same licence id is issued and replaces the old one in the customer's settings. Keys are checked offline, so a revocation is written into the plugin code (`license::REVOKED`) and takes effect when the customer installs the next plugin release. For a reliable end of a licence, issue keys with an expiry date (e.g. yearly subscription) and renew them.

## Requirements and limitations

- Linux/Unix, PHP CLI with `proc_open`/`exec`, PHP extension zip; MySQL/MariaDB or PostgreSQL (no MS SQL Server). Further programs are optional.
- The **cron user** needs write access to the code directory (for git installations including `.git`). Alternatively run the CLI as root: the plugin then keeps the owners of code and moodledata (see *File owners and running as root*).
- For plugin updates `$CFG->disableupdateautodeploy` must not be set.
- **5.0 → 5.1+** is never done automatically, because the document root must be changed to `/public`. After that, major updates (5.1 → 5.2 → 5.3) work automatically again. The highest target version is 5.3; only stable releases are installed.
- With `$CFG->preventexecpath` set, configure the program paths in `config.php`, e.g. `$CFG->forced_plugin_settings['local_autoupdate']['pathtomysqldump'] = '/usr/bin/mysqldump';`
- Git installations: the release tag is checked out (detached HEAD).
- A restore resets the database to the state of the backup; any later data is lost.

## Manual restore (emergency)

Each rollback point is stored in `moodledata/local_autoupdate/rollback/<ID>/`, each backup in `<backup directory>/<ID>/`: `manifest.json`, `RESTORE.txt`, `code.tar.gz` (or `code.zip`), `db.sql.gz` (MySQL, or the built-in dump) or `db.dump` (pg_dump), optionally moodledata as `dataroot.tar.gz`/`dataroot.zip`, as copy `moodledata/` (backups) or in the mirror `rollback/moodledata-mirror` (pre-sync). **`RESTORE.txt` contains these steps with the exact paths, database name, user and owners of your site** – use it rather than the generic example below. Run the commands as root, one after the other, and check the output of each.

```bash
# 0. Keep the site in maintenance mode until the end (the file must exist)
ls -l /var/moodledata/climaintenance.html
# 1. Code
find /var/www/moodle -mindepth 1 -maxdepth 1 -exec rm -rf {} +      # check the path!
tar -xzpf code.tar.gz -C /var/www/moodle      # or: unzip -q -o code.zip -d /var/www/moodle
# 2. Database: first drop ALL Moodle tables (with their indexes), then load the dump - no duplicate errors
#    MySQL/MariaDB:
mysql -u moodleuser -p moodle -N -e "SELECT CONCAT('DROP TABLE ', CHAR(96), table_name, CHAR(96), ';') FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'mdl\_%'" > /tmp/moodle-drop.sql
mysql -u moodleuser -p moodle < /tmp/moodle-drop.sql
gunzip -c db.sql.gz | sed -e '/^LOCK TABLES /d' -e '/^UNLOCK TABLES;/d' | mysql -u moodleuser -p moodle
#    PostgreSQL:
psql -U moodleuser -d moodle -At -c "SELECT 'DROP TABLE IF EXISTS ' || quote_ident(tablename) || ' CASCADE;' FROM pg_tables WHERE schemaname = 'public' AND tablename LIKE 'mdl\_%'" > /tmp/moodle-drop.sql
psql -U moodleuser -d moodle -f /tmp/moodle-drop.sql
pg_restore -U moodleuser --no-owner --no-privileges --single-transaction -d moodle db.dump
# 3. moodledata, only if it was saved: archive ...
tar -xzpf dataroot.tar.gz -C /var/moodledata
#    ... or copy (backup: <ID>/moodledata/, pre-sync: rollback/moodledata-mirror/); keep the excluded directories
rsync -a --delete --exclude=/cache --exclude=/localcache --exclude=/temp --exclude=/sessions --exclude=/lock \
      --exclude=/local_autoupdate --exclude=/climaintenance.html <copy>/ /var/moodledata/
#    (without rsync: cp -a <copy>/. /var/moodledata/ - files created later remain)
# 4. Owners (the web server must read the code and write moodledata)
chown -R www-data:www-data /var/www/moodle /var/moodledata    # includes dot files such as .eslintrc
chmod -R u+rwX,go+rX,go-w /var/www/moodle                     # directories 755, files 644
chmod 640 /var/www/moodle/config.php
# 5. Check (admin/cli is in the code directory, also for Moodle 5.1+; upgrade.php must report that no upgrade is needed)
sudo -u www-data php /var/www/moodle/admin/cli/purge_caches.php
sudo -u www-data php /var/www/moodle/admin/cli/upgrade.php --non-interactive
# 6. Only then end maintenance mode
rm /var/moodledata/climaintenance.html
```

Logs: `moodledata/local_autoupdate/logs/<job ID>.log`

## Development

- JavaScript: AMD modules in `amd/src` (`overview`, `progress`, `formtoggles`), built with Moodle's `grunt amd`.
- Web services (`db/services.php`, called via `core/ajax`): `local_autoupdate_check_updates` (background update check, `moodle/site:config`) and `local_autoupdate_get_job_status` (progress page). The latter also accepts the job's view token without login, because a rollback restores the database and with it the session table. While the site is in maintenance mode Moodle answers every request with the maintenance page; the runner embeds the progress data there, and the progress page reads it.
- Pages are rendered with Mustache templates (`templates/`).
- Tests: `tests/` (PHPUnit); GitHub Actions workflow in `.github/workflows/ci.yml` (moodle-plugin-ci).
