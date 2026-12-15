# Automatic backups and restore

The shop checks for a backup every hour from 08:00 through 23:00 Beirut time. Retention keeps recent hourly, daily, weekly, and monthly points for six months.

You can also take a manual backup before an upgrade or major change.

The Windows procedure comes first because the shop computer is Windows.

The Linux procedure comes second for development and Linux-operated deployments.

## Client installation setup

The client layout keeps non-secret settings, secrets, uploads, and backups together while the database stays in a Docker named volume.

The owner must keep a separate copy of the `secrets` directory somewhere other than the backup drive. `app.env` contains the application's own database connection settings and its encryption key; `mysql.env` contains the application database credentials for the database container; `db.env` contains the separate MariaDB root password.

The shop secrets file `secrets/app.env` holds the application encryption key.

Back up the shop before starting a new image because it may apply pending database migrations when it starts.

Backups deliberately exclude the secrets files, including the encryption key.

They also exclude the `https` folder of a shop with several registers. Its private keys must never leave the server, so do not copy that folder; see [Set up a shop with several registers](multi-register-setup.md#the-private-keys).

Losing the encryption key makes stored email and messaging credentials unreadable.

After restoring a database with a different encryption key, clear the stored SMTP Password before opening Settings.
Clear the stored SMS-API Password before opening Settings.
Clear the stored MailChimp API key before opening Settings.
Clear the stored MailChimp List(s) before opening Settings.
Then enter these settings again.

An archive must not carry both the backups and the secrets, because one stolen drive would then give up everything.

Anyone with administrator rights on the shop computer, or anyone holding its disk, can read the secrets.

### Windows setup

Windows support is expected, not verified, until the project owner runs it on the shop computer.

The Windows scripts run in Windows PowerShell 5.1, which ships with Windows 10, and in PowerShell 7.

Install Docker Desktop and give Docker Desktop access to the drive holding the client directory.

Keep the client directory on the internal NTFS drive when possible.

Do not put the client directory on exFAT or FAT32 when secrets need protection, because those file systems have no file permissions.

Open PowerShell in the repository directory and create the layout.

```powershell
.\scripts\setup-client.ps1 --data-directory C:\OSPOS\Client
```

On NTFS the setup command creates the new target and `secrets\`, restricts `secrets\` to the current Windows account with `icacls`, and removes inherited access before the shared setup entry point writes any secret.

On exFAT or FAT32 the command refuses setup because those filesystems cannot protect the secrets. It does not write passwords there.

If filesystem discovery or ACL preparation fails, setup stops and removes the exact new target. It does not leave generated secrets behind.

Set the one client-directory variable before using Compose or a launcher.

```powershell
$env:OSPOS_DATA_DIR = 'C:\OSPOS\Client'
docker compose --env-file "$env:OSPOS_DATA_DIR\ospos.conf" -f docker-compose.yml -f docker-compose.client.yml pull
docker compose --env-file "$env:OSPOS_DATA_DIR\ospos.conf" -f docker-compose.yml -f docker-compose.client.yml up -d
```

The client override binds `secrets\app.env` read-only at `/run/ospos/app.env`, and the container copies it to `/app/.env` at every start, owned by the web server user with mode 400. Docker Desktop on Windows shows the locked secrets file as readable by root only, so the web server could not read a direct bind mount. On Windows, item pictures live in the `client_uploads` Docker volume at `/app/public/uploads`, because Docker Desktop also shows the `uploads\` folder as root-only and the web server cannot write to it. Windows setup writes `OSPOS_UPLOADS=client_uploads` to `ospos.conf` for this; without that line the override mounts `uploads\` at `/app/public/uploads`, as on Linux. The application container takes no `env_file` and has no environment of its own.

The application reads the generated settings from `/app/.env`, because Compose `env_file` silently drops any key containing a dot, so the secret file is delivered only by bind mount, never by the container environment. It is still not copied into the image.

It leaves the database in the named `mysql` volume.

For a Windows client set up before this change, add `OSPOS_UPLOADS=client_uploads` to `ospos.conf` and rerun the full `up -d` command.

Windows backups do not include item pictures yet, because the backup and restore commands still use the `uploads\` folder (issue #82).

The setup command refuses to run when the target directory already exists.

New client setup creates `uploads/item_pics/` automatically and sets it to mode 777 on Linux.

If it is missing from an existing client data directory, run `mkdir -p "$OSPOS_DATA_DIR/uploads/item_pics" && chmod 777 "$OSPOS_DATA_DIR/uploads/item_pics"` on Linux or `New-Item -ItemType Directory -Force "$env:OSPOS_DATA_DIR\uploads\item_pics" | Out-Null` in PowerShell.

### Backup settings

Older `ospos.conf` files still work when they do not contain the new settings. The launcher uses these defaults:

```text
OSPOS_BACKUP_KEEP_HOURLY=24
OSPOS_BACKUP_KEEP_DAILY=7
OSPOS_BACKUP_KEEP_WEEKLY=4
OSPOS_BACKUP_KEEP_MONTHLY=6
OSPOS_BACKUP_KEEP_MANUAL_DAYS=30
OSPOS_BACKUP_FIRST_HOUR=8
OSPOS_BACKUP_LAST_HOUR=23
OSPOS_BACKUP_COPY_TO=''
```

Edit `ospos.conf` in the client directory to change these settings. `OSPOS_BACKUP_DESTINATION` selects the backup folder under the client directory and defaults to `backups`; `OSPOS_BACKUP_COPY_TO` is an absolute host path for an optional second copy and is empty by default. Counts and days must be non-negative whole numbers; opening hours must be 0 through 23. A count of `0` keeps no archives for that rule. The manual-days value of `0` lets manual and update archives be deleted at the next successful retention run.

| Setting | What it keeps or controls |
| --- | --- |
| `OSPOS_BACKUP_KEEP_HOURLY` | The newest archive in each UTC hour, for the newest hours that have one. |
| `OSPOS_BACKUP_KEEP_DAILY` | The last scheduled archive of each Beirut local day. |
| `OSPOS_BACKUP_KEEP_WEEKLY` | The daily archive from the first day in each Sunday-to-Saturday Beirut week that has a backup. |
| `OSPOS_BACKUP_KEEP_MONTHLY` | The daily archive from the first day of each Beirut calendar month that has a backup. |
| `OSPOS_BACKUP_KEEP_MANUAL_DAYS` | How long `manual` and `update` backups stay outside the four scheduled counts. |
| `OSPOS_BACKUP_FIRST_HOUR`, `OSPOS_BACKUP_LAST_HOUR` | Inclusive Beirut local hours when scheduled runs may proceed; if the first is greater than the last, the window crosses midnight. |

Each location applies retention independently. Scheduled archives are grouped by UTC hour, then Beirut local day, Sunday-to-Saturday week, and calendar month. For example, after six months the main backup folder and a successful USB copy each keep up to 24 hourly archives, 7 daily archives, 4 weekly archives, and 6 monthly archives. Recent points overlap, so a typical folder has about 40 archives.

Manual backups from `./shop backup` and update backups are not included in those counts. Their `ospos-backup-YYYYMMDD-HHMMSS.tar.gz.kind` sidecar contains one line, `manual` or `update`, and is copied with the archive. Each is kept for 30 days by default. A handover reset writes `handover` and is never deleted automatically. Archives without a `.kind` file, including older archives, count as scheduled. An unknown marker value is treated as manual. Retention removes a marker when it deletes its archive, and cleans up markers whose archive is already gone.

`OSPOS_BACKUP_KEEP` is an older setting. Values other than `0` are ignored and the new defaults apply. `OSPOS_BACKUP_KEEP=0` remains a safety override that disables all automatic deletion.

Set `OSPOS_BACKUP_COPY_TO` to an absolute host folder path to copy backups to a USB drive.

In Docker Desktop, enable file sharing for the USB drive or its backup folder.

`./shop check` reports whether the configured copy folder is available, and `./shop backup` and `./shop status` warn when a configured copy did not succeed. If the USB folder is missing or the copy fails, including because the drive is full, retention pauses in both the main folder and USB folder for that run. A failed backup also deletes nothing.

The separate MariaDB root password, application database password, and application encryption key are made inside the setup container, so the host does not need OpenSSL or a PowerShell secret generator.

### Linux setup

The Linux path was verified in this environment.

Run the setup command into a new directory.

```bash
./scripts/setup-client.sh --data-directory "$PWD/client-data"
```

The Linux setup command protects the secrets with the `secrets` directory at mode 700, not with the mode of the files inside it, keeps `app.env` at mode 644 because the application container's web server must read it there, keeps `mysql.env` and `db.env` at mode 600 because only Compose `env_file` ever reads them, and keeps the database in a named Docker volume.

Set `OSPOS_DATA_DIR` and start the stack with the same client override.

```bash
export OSPOS_DATA_DIR="$PWD/client-data"
docker compose --env-file "$OSPOS_DATA_DIR/ospos.conf" -f docker-compose.yml -f docker-compose.client.yml pull
docker compose --env-file "$OSPOS_DATA_DIR/ospos.conf" -f docker-compose.yml -f docker-compose.client.yml up -d
```

### Pin or roll back the client image

Set `OSPOS_IMAGE_TAG` to `<branch>-<sha>` in the shell or `ospos.conf` to pin a specific build when using the manual Compose commands, for example `develop-<sha>` or `mislmani-<sha>`.

On Windows, set `$env:OSPOS_IMAGE_TAG = 'develop-<sha>'` in PowerShell; on Linux, run `export OSPOS_IMAGE_TAG=develop-<sha>`.

After setting the tag, rerun the same full `up -d` command shown above for your system.

To return to the backup, code, and image saved before the last update, run `./shop rollback`.

Do not use an image-only change as a rollback, because the database may have changed with the newer image.

The `./shop` command sets `OSPOS_IMAGE_TAG` itself and uses the saved rollback image when a rollback is active.

`./shop update` pulls only the `ospos` app image, then takes the rollback backup; it never pulls or changes the database image.

Before pulling, update pins the current app image and saves a recovery marker; if the pinned image is missing, follow [the manual recovery steps](operations-runbook.md#recover-a-missing-pinned-image).

If an update stops before its rollback point is saved, retry `./shop update`; if the point was saved, use `./shop rollback`.

`./shop restore` validates its archive before stopping the app and stays refused while an update or rollback is unfinished.

After a successful restore, `./shop` prints counts for items, sales, and employees plus the elapsed time; a failed count query only prints a warning.

Before rollback stops the app, it checks the archive checksum, its manifest and database checksum, and fully extracts every archive entry into a temporary folder.

Rollback runs the restore launcher from the current checkout before it checks out the saved commit, then starts the saved image and clears `rollback.unfinished` only after the app answers.

Retry an interrupted rollback with `./shop rollback`; if it fails after the saved code is checked out, run these commands in order:

```bash
git switch develop
git pull --ff-only origin develop
./shop rollback
```

If the shop follows another branch, use the commands `./shop` printed: they name the right branch, such as `mislmani`. If `git pull` fails, restore the internet connection and run it again before `./shop rollback`.

An older rollback record without an archive checksum is accepted after validation, and rollback saves the calculated checksum only after its archive, commit, and image checks pass.

Rollback records the source image ID and repository digest; after pulling an update, `./shop` stops if the downloaded image ID matches the image that was rolled back.

If rollback records neither image ID nor digest, update requires `--allow-unknown-image` and the exact typed phrase `ALLOW UNKNOWN IMAGE`; `--yes` does not bypass this check.

Keep this repository checkout on the branch the shop follows because a fresh database is seeded from the checkout's tracked `tables.sql` and `constraints.sql` files.

### Client backups and moves

With `OSPOS_DATA_DIR` set, the backup command with no arguments reads `OSPOS_BACKUP_DESTINATION` from `ospos.conf` and writes the archive to that directory.

An explicit `--destination` sets the archive location and overrides the configured destination.

```powershell
.\scripts\backup.ps1
.\scripts\backup.ps1 --destination E:\OSPOS-Backups
```

```bash
./scripts/backup.sh
./scripts/backup.sh --destination /media/shop-backup
```

The default destination is the client `backups\` or `backups/` directory.

Without `--destination`, the archive and log use the destination in `ospos.conf`.

With a client directory, `--destination` moves the archive only; the log stays in `backup.log` under the configured destination in `ospos.conf`.

Without a client directory, the log is `backup.log` beside the `--destination` archive.

If `ospos.conf` is missing or its backup destination is invalid, the error goes to `<client>/backups/backup.log` when that folder exists; a missing client directory can only print an error.

The backup does not contain `.env`, `app.env`, `mysql.env`, or `db.env` at any archive depth.

When the client-config destination is used, the launcher mounts the config file and writable backup destination separately. It does not mount the whole client directory into the backup container.

To move a shop, install Docker, copy the client directory, set `OSPOS_DATA_DIR`, start the stack, and restore the latest archive.

The restore step is required because the database is not in the copied client directory.

Restart the `ospos` service after the restore so it uses the restored uploads directory.

```powershell
$env:OSPOS_DATA_DIR = 'C:\OSPOS\Client'
docker compose --env-file "$env:OSPOS_DATA_DIR\ospos.conf" -f docker-compose.yml -f docker-compose.client.yml up -d
.\scripts\restore.ps1 --archive E:\OSPOS-Backups\ospos-backup-YYYYMMDD-HHMMSS.tar.gz --yes
docker compose --env-file "$env:OSPOS_DATA_DIR\ospos.conf" -f docker-compose.yml -f docker-compose.client.yml restart ospos
```

```bash
export OSPOS_DATA_DIR="$PWD/client-data"
docker compose --env-file "$OSPOS_DATA_DIR/ospos.conf" -f docker-compose.yml -f docker-compose.client.yml up -d
./scripts/restore.sh --archive /media/shop-backup/ospos-backup-YYYYMMDD-HHMMSS.tar.gz --yes
docker compose --env-file "$OSPOS_DATA_DIR/ospos.conf" -f docker-compose.yml -f docker-compose.client.yml restart ospos
```

## Automatic hourly backups

The Windows task runs every hour. A run proceeds only when the current Beirut hour is from `OSPOS_BACKUP_FIRST_HOUR` through `OSPOS_BACKUP_LAST_HOUR`, inclusive. The default window is 08:00–23:00; set the first hour later than the last to make a window that crosses midnight. The computer must be on and the shop's Windows account must stay signed in.

The task skips quietly outside opening hours or while a shop command holds the shared lock. Scheduled archive names remain UTC. The Beirut day boundary and daylight-saving repeated hour are handled separately, so repeated local hours are two distinct hourly groups.

To check the current schedule and retention reasons, run:

```bash
./shop status
./shop backups
```

After a successful update to this version, run `./shop schedule-backup` once to ensure the hourly task is installed and remove the old daily task. `./shop update` also attempts this conversion automatically; if scheduling fails, it prints a warning and `./shop status` continues to warn until the task is repaired. `./shop schedule-backup TIME=HH:MM` still works for one release, but the time is ignored. `./shop schedule-backup REMOVE=1` removes both known task names.

On Linux, replace the old daily crontab line with this hourly line. Do not leave the old line beside it:

```cron
0 * * * * OSPOS_DATA_DIR=/path/to/client /path/to/osposleb/scripts/backup.sh --scheduled
```

`./shop install` prints the replacement line. The script skips the run outside the configured Beirut hours.

Standalone backup and restore launchers and `./shop` use the same client-folder lock, so they cannot overlap.

The lock records the process ID, host, command, start time, and age for `./shop status`.

If a backup cannot get the lock, it writes a failed result with the lock age and the `./shop unlock` recovery command to `backup.log`.

Use `./shop status` to inspect the lock owner before running `./shop unlock`.

`./shop unlock` shows the owner details again and requires the exact phrase `UNLOCK SHOP LOCK`; `--yes` does not bypass the prompt.

The command does not decide whether a lock is stale because process IDs do not match across Windows shells and other hosts.

Client backups refuse to run or apply retention while `restore.unfinished` or `rollback.unfinished` exists.

An `update.in-progress` marker alone does not block backups because it does not mean the database is partial.

The scheduled Windows task also ignores a second scheduled run while one is active.

The Linux backup script uses the same client-folder lock, so it cannot overlap a shop command.

If the lock is held, the Linux and Windows launchers write its age and the `./shop unlock` recovery command to `backup.log`.

The log file is plain text with one `key=value` line per run.

Each line records the UTC time, result, archive, size, deleted archive count, copy result, copy deleted count, and message.

For client runs, `backup.log` stays under the configured destination in `ospos.conf`, usually `<client>/backups/backup.log`.

A backup that fails deletes no old archive and removes only its own temporary or unverified files.

If the backup folder or the USB copy has less than 1 MB free after the new archive is written, no old archive is deleted and the log line ends with `message=retention_skipped_low_disk_space` (or `retention_skipped_copy_low_disk_space`). Free some space or use a bigger drive.

Use `./shop backups` to see which rule keeps each archive or whether it will be deleted at the next successful backup.

Archive names and log times use UTC; Beirut is UTC+2 in winter and UTC+3 in summer.

The client Compose file binds the web page to `127.0.0.1` on this computer only.

Set `OSPOS_HTTP_PORT` in `ospos.conf` to change the local port from 80.

Open the till at `http://localhost/` or `http://localhost:<port>/` when using another port.

## Windows operator procedure

### Before the first backup

Install Docker Desktop and start it before running a launcher.

Keep the OSPOS repository on the shop computer.

Connect an optional external drive and create a backup folder such as `E:\OSPOS-Backups`.

To use the optional USB copy, open Docker Desktop Settings, open Resources, open File Sharing, add the external drive or its backup folder, and select Apply and Restart.

Without this Docker Desktop access, Docker may refuse to start the backup container, so the whole backup fails and the log records `result=failed`.

The external drive must have enough free space for the database and uploads.

Most external drives are formatted as exFAT or FAT32.

exFAT and FAT32 cannot store Unix file permissions.

The archive is set to mode 600 inside the container, but exFAT and FAT32 silently ignore that setting.

Anyone holding an exFAT or FAT32 drive can therefore read the archive.

The mode-600 setting is not protection for an archive stored on those drives.

This is another reason that `secrets\app.env`, `secrets\mysql.env`, and `secrets\db.env` stay out of the archive.

The client `secrets\` directory contains the database passwords and the application encryption key.

Keep a separate copy of `secrets\` somewhere other than the backup drive.

Do not put `secrets\` on the backup drive beside the archive.

### Set the application network

The launcher joins the application Docker network and connects to the database service named `mysql`.

The default network name is `project-folder_app_net`: replace `project-folder` with the Compose project folder name. For a repository folder named `osposleb`, it is `osposleb_app_net`.

If `COMPOSE_PROJECT_NAME` is set, the launcher uses that value before adding `_app_net`.

Set `OSPOS_DOCKER_NETWORK` when the running Compose project uses another name.

Set `OSPOS_DB_HOST` to override the database host; it defaults to `mysql`.

To find the real network and database container, run these commands and look for the network containing the application and the container named `mysql`.

```text
docker network ls
docker ps --format "table {{.Names}}\t{{.Networks}}"
```

### Take a Windows backup

Open PowerShell in the repository directory.

The following is a worked example using the real Windows drive-letter form `E:`.

```powershell
Set-Location C:\osposleb
$env:OSPOS_DOCKER_NETWORK = "osposleb_app_net"
New-Item -ItemType Directory -Force E:\OSPOS-Backups | Out-Null
.\scripts\backup.ps1 --destination E:\OSPOS-Backups
```

The command writes a file named `ospos-backup-YYYYMMDD-HHMMSS.tar.gz` to `E:\OSPOS-Backups`.

The Windows launcher and the Windows container path are expected, not verified here.

The project owner must run this example on the shop computer before Windows support is marked verified.

The launcher does not accept the removed `--db-container` option.

Use `--uploads C:\path\to\uploads` only when the shop stores uploads outside `public\uploads`.

Use `--env C:\path\to\another.env` when the database settings are in another file.

The `app.env` hostname is not used for the container connection unless `OSPOS_DB_HOST` overrides it.

The password is kept in a temporary private MySQL defaults file inside the throwaway container.

The password is not printed, placed in the process list, or written into the archive.

The temporary file is removed when the command finishes or fails.

### Check a Windows backup

Check that the archive exists and is not empty.

```powershell
$backup = Get-ChildItem E:\OSPOS-Backups\ospos-backup-*.tar.gz | Sort-Object LastWriteTime -Descending | Select-Object -First 1
if ($null -eq $backup -or $backup.Length -eq 0) { throw "No non-empty backup was found." }
```

The archive must contain `database.sql`, `manifest.txt`, and `uploads/`.

The archive must not contain a member whose basename is `.env`, `app.env`, `mysql.env`, or `db.env`, at any depth.

Copy an important archive to a second safe location.

Do not leave the only copy on the shop computer or the external drive.

### Restore the Windows shop

A restore overwrites the selected database and replaces the selected uploads directory.

Take a fresh backup before restoring.

Stop the application and prevent new sales while the restore runs.

Check the archive path and database name before continuing.

Use `--yes` only after the operator has approved the exact restore.

```powershell
Set-Location C:\osposleb
$env:OSPOS_DOCKER_NETWORK = "osposleb_app_net"
.\scripts\restore.ps1 --archive E:\OSPOS-Backups\ospos-backup-YYYYMMDD-HHMMSS.tar.gz --yes
```

The launcher prints the target database name before the restore tool imports it.

The Windows launcher honors `OSPOS_DATA_DIR` when set and defaults to `C:\OSPOS\Client`.

The direct shell launcher honors `OSPOS_DATA_DIR` when set and defaults to `C:/OSPOS/Client`; set it to the client folder on Linux.

Restore returns exit code 20 for failures before database import and 21 once import may have started; both launchers pass 20 and 21 through and map every other Docker failure to 21.

The direct launcher takes the shared client-folder lock and writes `restore.unfinished` before starting the container.

With `./shop restore`, `./shop` owns the shared lock and the recovery marker while the launcher runs.

A successful restore clears `restore.unfinished`; a first code-20 failure also clears the marker it just created, while an earlier marker stays and code-21 or unknown failures keep the marker.

The tool checks the archive members and the database checksum before importing the database.

The restore removes tables and views that are not in the backup, so the database holds only the backed-up tables and views.

Before importing the database, restore creates `uploads/item_pics/` in its temporary uploads copy if the archive did not contain it.

The Windows restore path skips the explicit permission step.

On the shop computer, check that restored pictures show.

It restores the database first and then replaces the live uploads directory.

If the database import fails, the uploads directory is not changed.

If restore fails and cannot put the old uploads back, it keeps them in a hidden sibling folder named in the error.

When a first restore through `./shop` fails with code 20 before database import, the new marker is cleared and the app starts again because the database is intact.

An existing `restore.unfinished` marker means a full restore has not succeeded, so `./shop start` and `./shop update` refuse to run.

`./shop status` advises `./shop rollback` for an unfinished rollback, `./shop update` before an update rollback point exists, and `./shop restore` only for an unfinished restore with no update marker.

A retry keeps an earlier marker after code 20, and code-21 or unknown failures keep the marker because the database may be partial.

Run `./shop restore ARCHIVE=<known-good-backup>`; a successful restore clears the marker.

Check a recent sale, item picture, company logo, report, and receipt before reopening the shop.

### Windows restore drill

Use a separate empty database and a separate uploads directory for a drill.

Do not point the running shop at the scratch database.

Create the scratch database with the database administrator account and a password prompt.

Create the scratch uploads directory before starting the drill.

```powershell
docker exec -it mysql mysql -uroot -p -e "CREATE DATABASE ospos_restore_drill; GRANT ALL PRIVILEGES ON ospos_restore_drill.* TO 'admin'@'%';"
New-Item -ItemType Directory -Force C:\ospos-restore-drill\uploads | Out-Null
.\scripts\restore.ps1 --archive E:\OSPOS-Backups\ospos-backup-YYYYMMDD-HHMMSS.tar.gz --database ospos_restore_drill --uploads C:\ospos-restore-drill\uploads --yes
```

The `--database` option changes only the restore target.

The `--uploads` option keeps the live uploads directory untouched.

Check the five items, nine sales, both employee rows, and the restored uploads before cleanup.

```powershell
docker exec -it mysql mysql -uroot -p -e "REVOKE ALL PRIVILEGES ON ospos_restore_drill.* FROM 'admin'@'%'; DROP DATABASE ospos_restore_drill;"
Remove-Item -Recurse -Force C:\ospos-restore-drill\uploads
```

Remove the scratch database and scratch uploads directory after the drill.

The Windows restore drill is expected, not verified here, because no Windows machine is available.

## Linux operator procedure

The Linux launcher also runs the tool inside `mariadb:10.5`.

The host needs Docker, but it does not need Bash database clients or GNU archive tools.

The launcher does not receive the Docker socket.

### Before the first backup

Mount an external drive and create a writable backup directory.

Set `OSPOS_DOCKER_NETWORK` when the application network is not the launcher default.

The Linux launcher passes the current `uid:gid`, so files written into the mount belong to the operator.

### Take a Linux backup

Run the command from the repository root.

```bash
cd /path/to/osposleb
export OSPOS_DOCKER_NETWORK=osposleb_app_net
mkdir -p /media/shop-backup
scripts/backup.sh --destination /media/shop-backup
```

Use `--env /path/to/another.env` when the database settings are in another file.

Use `--uploads /path/to/uploads` only when the shop stores uploads somewhere other than `public/uploads`.

The launcher uses `OSPOS_DB_HOST` when set and otherwise passes `--db-host mysql` to the container entry point.

### Check the Linux backup

The command prints the final archive path and its size when it succeeds.

Check that the file is not empty and that the archive lists the required entries.

```bash
backup=/media/shop-backup/ospos-backup-YYYYMMDD-HHMMSS.tar.gz
test -s "$backup"
tar -tzf "$backup"
```

The listing must include `database.sql`, `manifest.txt`, and `uploads/`.

The listing must not include a member whose basename is `.env`, `app.env`, `mysql.env`, or `db.env`, at any depth.

### Restore the live Linux shop

Restoring overwrites the selected database and replaces the selected uploads directory.

Take a fresh backup before restoring.

Stop the application and prevent new sales while the restore runs.

Check the archive path and database name before continuing.

Use `--yes` only after the operator has approved the exact restore.

```bash
cd /path/to/osposleb
export OSPOS_DATA_DIR=/path/to/client
export OSPOS_DOCKER_NETWORK=osposleb_app_net
scripts/restore.sh --archive /media/shop-backup/ospos-backup-YYYYMMDD-HHMMSS.tar.gz --yes
```

The tool checks the archive contents and database checksum before importing the database.

The direct shell launcher honors `OSPOS_DATA_DIR` when set and defaults to `C:/OSPOS/Client`; set it to the client folder on Linux.

Restore returns exit code 20 for failures before database import and 21 once import may have started; both launchers pass 20 and 21 through and map every other Docker failure to 21.

The direct launcher takes the shared client-folder lock and writes `restore.unfinished` before starting the container.

With `./shop restore`, `./shop` owns the shared lock and the recovery marker while the launcher runs.

A successful restore clears `restore.unfinished`; a first code-20 failure also clears the marker it just created, while an earlier marker stays and code-21 or unknown failures keep the marker.

The restore removes tables and views that are not in the backup, so the database holds only the backed-up tables and views.

Before importing the database, restore creates `uploads/item_pics/` in its temporary uploads copy if the archive did not contain it.

On Linux, restore sets every uploads directory to mode 777 and every regular file to mode 644 so the web server can use restored pictures.

It restores the database first and then replaces the live uploads directory.

If the database import fails, the uploads directory is not changed.

If restore fails and cannot put the old uploads back, it keeps them in a hidden sibling folder named in the error.

When a first restore through `./shop` fails with code 20 before database import, the new marker is cleared and the app starts again because the database is intact.

An existing `restore.unfinished` marker means a full restore has not succeeded, so `./shop start` and `./shop update` refuse to run.

A retry keeps an earlier marker after code 20, and code-21 or unknown failures keep the marker because the database may be partial.

Run `./shop restore ARCHIVE=<known-good-backup>`; a successful restore clears the marker.

### Linux restore drill

`./shop status` advises `./shop rollback` for an unfinished rollback, `./shop update` before an update rollback point exists, and `./shop restore` only for an unfinished restore with no update marker.

Use a separate empty database and a separate uploads directory for a drill.

Do not point the running shop at the scratch database.

Create the scratch database with the database administrator account and a password prompt.

```bash
docker exec -it mysql mysql -uroot -p -e "CREATE DATABASE ospos_restore_drill; GRANT ALL PRIVILEGES ON ospos_restore_drill.* TO 'admin'@'%';"
mkdir -p /path/to/restore-drill/uploads
export OSPOS_DOCKER_NETWORK=osposleb_app_net
scripts/restore.sh --archive /media/shop-backup/ospos-backup-YYYYMMDD-HHMMSS.tar.gz --database ospos_restore_drill --uploads /path/to/restore-drill/uploads --yes
```

The `--database` option changes only the restore target.

The `--uploads` option keeps the live uploads directory untouched.

Check the five items, nine sales, both employee rows, and the restored uploads before cleanup.

```bash
docker exec -it mysql mysql -uroot -p -e "REVOKE ALL PRIVILEGES ON ospos_restore_drill.* FROM 'admin'@'%'; DROP DATABASE ospos_restore_drill;"
rm -rf -- /path/to/restore-drill/uploads
```

Remove the scratch database and scratch uploads directory after the drill.

### How often to do this

The automatic task takes one backup each day at its scheduled time.

Take another backup before every upgrade, migration, or major configuration change.

Use the automatic task and check `backup.log` once a week.

## Handover reset (for handover only)

Use `./shop handover-reset` once, when test computers are handed over to the shop (issue #354). Never use it on a shop that sells: it removes real sales. It works the same on Windows (in Git Bash) and Linux.

It removes every item, kit, offer, sale, return, held sale, quote, receiving, stock movement, expense, customer, supplier, gift card, cash count, audit log entry and sign-in session, and every employee except `admin`. Item categories go with the items.

It keeps all settings, the VAT and tax tables, stock locations, dinner tables, expense categories, customer reward levels, custom item fields and their dropdown lists, and `admin` with its password, language and permissions. It does not touch Docker volumes, item pictures, `ospos.conf`, `secrets`, `https`, or the backups.

Sale, receiving and item numbers start again from 1, and the invoice, quote and work-order counters go back to 0.

What it does, in order:

1. It refuses, without changing anything, while another shop command holds the lock, while an update, rollback or restore is unfinished, while the shop runs a rollback version, when there is no active `admin`, or while a register has a sale or receiving in progress (finish or cancel it and sign out first).
2. It takes a full backup with the normal backup command and prints its name. If the backup fails, it stops.
3. It asks you to type `RESET SHOP DATA`. `--yes` is refused, and so is input that is not a terminal.
4. It stops the app, removes the data in one database transaction, restarts the numbering, starts the app again, and prints the item, sale and employee counts (0, 0 and 1).

```bash
./shop handover-reset
```

After it finishes, sign in as `admin`, check the settings, and run `./shop check`. Every register is signed out.

Throw away every receipt and every item label printed during testing. Sale and item numbers start again from 1, so an old test receipt would point at a new sale when it is scanned for a return, and an old shop barcode label (starting with `20`) would ring up a new item.

If it stops part way, it leaves `restore.unfinished`, so the shop will not start, and prints the backup to restore:

```bash
./shop restore ARCHIVE=ospos-backup-YYYYMMDD-HHMMSS.tar.gz
```

The same command undoes a finished reset if it was run by mistake: restore the backup it printed.

## What the backup contains

Each backup is one file named `ospos-backup-YYYYMMDD-HHMMSS.tar.gz`.

The file contains the database, including its tables, data, routines, and triggers.

The file contains `public/uploads/` by default, including item pictures and the company logo.

The file contains a small manifest with the backup date, application version, database name, migration version, and a database checksum.

The file does not contain a member whose basename is `.env`, `app.env`, `mysql.env`, or `db.env`, at any depth.

The backup does not contain the application code, operating system, Docker images, logs, sessions, or cache files.

Keep the repository or deployment files available with the backup and keep the database settings needed to use the archive.

## Risks and limits

- The shipped development `docker-compose.yml` still does not persist `public/uploads`.
- The client override mounts `public/uploads` from the client directory, so the client deployment keeps the company logo and item pictures when the application container is replaced.
- `app/Database/resetdatabase.sh` drops and recreates the database.
- `app/Database/resetdatabase.sh` destroys data and is not a backup tool.
- Do not use `resetdatabase.sh` to make or restore a backup.
- To clear test data before handover and keep the settings, use `./shop handover-reset` (see above), not `resetdatabase.sh`.
- A restore can overwrite live data, so stop the shop and confirm the database name first.
- Real printer, scanner, hardware, and production restore validation are still pending.

## Testing status for this change

For ADR 0009, `bash -n` and ShellCheck passed on Linux on 2026-09-23.

The Linux path was verified against the running MariaDB 10.5 stack on 2026-09-20.

A real backup contained `database.sql` with twenty `INSERT` statements, `uploads/`, and `manifest.txt`, and did not contain `.env`, `app.env`, or `db.env`.

Its manifest recorded application version 3.4.1, migration version `20260920000001`, and a SHA-256 checksum.

A real restore drill into a scratch database and scratch uploads directory restored five items, nine sales, both employee rows with their language settings, and the uploads directory.

The live database was verified untouched after the drill.

Three refusals were verified: a restore without `--yes` on non-interactive input was refused, an archive naming a different database than `.env` was refused without `--database`, and an archive with altered `database.sql` was refused because its checksum did not match the manifest.

The tool container was verified not to have access to the Docker socket.

The Linux verification used the test-only network `ospos-baseline-verify_verify_net` and container `ospos-baseline-verify-mysql-1`; those names are not operator defaults.

ADR 0009 Linux proofs are recorded in `docs/test-plan.md`.

Windows scheduling, backup, USB copy, and restore remain expected until the project owner tests them on the shop computer.

Restore into a live production shop has not been rehearsed.

The scripts use temporary files and atomic archive renaming so an interrupted backup does not look complete.

## ADR 0011 Linux proof

This proof ran on Linux on 2026-09-20 in a separate Docker Compose project and named database volume.

The setup command created a new client directory, generated both secret files with mode 600, started the stack, and completed a real login, logo upload, item creation, and `$2.00` cash sale `POS 1`.

The app and database containers were then destroyed and recreated without removing the named database volume.

The login worked again, `uploads/proof-logo.png` remained, and the database still contained the completed sale.

This is the explicit proof that the client `public/uploads` mount fixes the upstream uploads persistence defect.

The no-argument backup wrote `ospos-backup-20260920-164515.tar.gz` to the `backups/` directory named by `ospos.conf`.

The archive contained `database.sql`, `manifest.txt`, `uploads/`, and `uploads/proof-logo.png`.

The archive contained neither `secrets/app.env` nor `secrets/db.env`.

A restore drill into a second throwaway client directory restored the same logo, one completed sale, and a working login.

A second setup attempt against the existing first directory returned status 1 and refused to run.

Windows setup, NTFS ACL enforcement, and exFAT/FAT32 refusal remain expected, not verified, because no real Windows machine was available.
