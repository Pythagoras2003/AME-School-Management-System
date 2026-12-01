# Backup and recovery operations

The CLI backup contains a consistent MySQL dump and every document and facility photo referenced by the database. It encrypts the archive with AES-256-GCM using a key derived from `AME_BACKUP_KEY`. The key is not stored in the application or in the backup directory.

## Configure the application and backups

Set these variables in the Windows environment used by both Apache/PHP and the scheduled task. Restart Apache after changing machine-level variables.

| Variable | Purpose | Local default |
| --- | --- | --- |
| `AME_DB_HOST` | MySQL host | `127.0.0.1` |
| `AME_DB_NAME` | Application database | `ame_school_management` |
| `AME_DB_USER` | MySQL application account | `root` |
| `AME_DB_PASSWORD` | MySQL password | Empty |
| `AME_DB_PORT` | MySQL TCP port, if non-default | MySQL client default |
| `AME_BACKUP_DIR` | Backup directory | `C:\wamp64\ame_backups` |
| `AME_BACKUP_KEY` | Secret used to encrypt and authenticate backups | Required; no default |
| `AME_PRIVATE_DOCUMENTS_DIR` | Private document storage | `C:\wamp64\ame_private_documents` |
| `AME_PRIVATE_FACILITY_PHOTOS_DIR` | Private facility-photo storage | `C:\wamp64\ame_private_facility_photos` |

Use a dedicated database account with only the permissions the app requires. The bootstrap process only attempts automatic database creation for a `root` account; otherwise, create the database first and grant the application account access to it. Never place passwords or the backup key in source files.

Generate a key in PowerShell, then store the resulting value as the `AME_BACKUP_KEY` machine environment variable (or in an equivalently protected secret store available to both Apache and the scheduled task):

```powershell
$bytes = New-Object byte[] 32
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
$rng.GetBytes($bytes)
[Convert]::ToBase64String($bytes)
```

Keep a separately protected copy of the key. Losing it makes encrypted backups unrecoverable. Do not send it with the backup file or store it on the same disk.

Restrict the backup directory's NTFS permissions to the application/scheduled-task account and administrators. Backup creation uses temporary unencrypted database/archive files in that protected directory before removing them; the final `.amebackup` file is authenticated and encrypted.

The backup utility needs PHP CLI with `openssl` and `zip` extensions and the MySQL `mysqldump` utility. It searches WAMP's versioned MySQL folders by default. If necessary, set `AME_MYSQLDUMP_PATH` to the full executable path.

Run a backup manually:

```powershell
php C:\wamp64\www\AME\maintenance\backup.php
```

The script writes encrypted `.amebackup` files to `AME_BACKUP_DIR` and removes its own backups older than 30 days after a successful run. It refuses to store backups inside the web-accessible project directory and fails if a referenced private file is missing.

## Schedule school meeting reminders on Windows

The dispatcher creates persistent in-app notifications for upcoming Staff meetings at 08:00 and 10:00 Eswatini time each day, plus a notification when a meeting starts. It tolerates a short scheduler delay and uses unique database keys to prevent duplicate alerts.

On the application host, create one Task Scheduler task that runs every minute:

- Program: the full path to `php.exe` (for example, `C:\wamp64\bin\php\php8.3.14\php.exe`)
- Arguments: `C:\wamp64\www\AME\maintenance\dispatch-meeting-notifications.php`
- Start in: `C:\wamp64\www\AME`
- Repeat: every 1 minute, indefinitely
- Run as an account that can access the application’s database and environment variables

Run the dispatcher once with `--dry-run` to verify its database access without creating notifications:

```powershell
php C:\wamp64\www\AME\maintenance\dispatch-meeting-notifications.php --dry-run
```

For a read-only check of either morning schedule, add `--dry-run-at=YYYY-MM-DD HH:MM:SS` using Eswatini local time.

The task belongs on the server hosting the application, not on each teacher’s computer; a single task serves every user of that application. For separate self-hosted application instances, configure one task on each host. The task on the local development host runs under the interactive Windows account and only runs while that account is signed in. For an unattended server, use a dedicated service account with database and environment access and configure the task to run whether the user is logged on or not; do not run the web application’s PHP code as `SYSTEM`. Monitor Task Scheduler history and the PHP error log for failures.

## Schedule daily backups on Windows

Create a Task Scheduler task that runs daily at a quiet time (for example, 02:00):

- Program: the full path to `php.exe`
- Arguments: `C:\wamp64\www\AME\maintenance\backup.php`
- Start in: `C:\wamp64\www\AME`
- Run as an account that can read the application environment variables, connect to MySQL, and write to `AME_BACKUP_DIR`
- Enable task history and configure a failure notification/operational check

Run the task manually once after creating it. Confirm that it exits successfully and that a new `.amebackup` file appears. Monitor subsequent runs; file presence alone does not prove a restore will work.

These are local backups. They do not protect against loss or compromise of the WAMP host or its disk. Copy encrypted backup files to a separately controlled location for off-host disaster recovery, while keeping the key separate.

## Restore without overwriting the running system

Restore always targets a separately created, empty database and new private-file directories. It does not change application environment settings or overwrite the live database/files. Use a separate database name from the one recorded in the archive and from the currently configured `AME_DB_NAME`.

1. Create a new, empty database and grant the configured MySQL account access to it.
2. Set `AME_RESTORE_DATABASE` to that database name.
3. Optionally set `AME_RESTORE_DOCUMENTS_DIR` and `AME_RESTORE_FACILITY_PHOTOS_DIR` to new, non-existing directories outside the web root. Otherwise, new directories are created under `C:\wamp64\ame_recovery_<timestamp>`.
4. Run:

```powershell
$env:AME_RESTORE_DATABASE = 'ame_recovery_test'
php C:\wamp64\www\AME\maintenance\restore.php C:\wamp64\ame_backups\ame-backup-YYYYMMDD_HHMMSS.amebackup
```

The restore verifies the archive authentication and each file checksum, checks that the target database is empty, imports the dump, and verifies the required `schools` table. A failed import may leave partial data in the new target database; do not configure the live application to use that database until the failure has been investigated.

After confirming the restored data and files, configure the application to use the restored database and both printed private-file paths, then restart Apache. Keep the prior live database and files unchanged until the recovered instance has been validated. Record the restore test date and outcome as part of routine operations.

## Routine backup, restore, and audit checks

- **Daily:** confirm the scheduled backup task completed successfully, a new encrypted archive was created, and an off-host copy is available. Treat a missing archive or failed task as an operational incident; do not rely on file presence alone.
- **Monthly:** run the restore procedure against a newly created, empty test database and separate private-file directories. Confirm the restored school records and open representative documents and facility photos. Record the archive tested, restore date, outcome, and any corrective action in the protected operations log. Never run a restore drill against the live database or live private-file directories.
- **Monthly:** review the application audit log for schedule approvals, learner payments, school-issue priority and follow-up changes, attendance submissions, device enrollment approvals/revocations, and failed/denied access. Confirm the actor and school scope are expected, and escalate unexplained entries for investigation.
- **After an incident or schema change:** perform an additional isolated restore test before relying on the backup for recovery.

Use the School Issues follow-up workflow for school-scoped corrective actions (owner, next action, due date, and status). Keep system-wide backup keys, credentials, learner details, and sensitive incident evidence out of issue descriptions and audit metadata.
