# MedCore Practice — Safe Backup & Restore Guide

## 1. What Must Be Backed Up
1. **MySQL Database (`doctor_practice_db`)**: Contains all roles, users, doctor profiles, schedules, patients, appointments, walk-in tokens, and audit logs.
2. **Local Configuration (`config/config.local.php`)**: Contains environment-specific database credentials.
3. **Application Logs (`logs/`)**: Security and error logs (optional for audit archival).

> **Security Warning:** Never store SQL dumps or configuration backups inside the public web root (`htdocs/`). Store backups in a restricted folder outside `htdocs` (for example `C:\backups\medcore\`) with NTFS permissions limited to administrators and the backup service account.

---

## 2. Creating a Safe Non-Destructive Database Backup

Run `mysqldump` with `--single-transaction`, `--routines`, and `--triggers` so InnoDB tables are exported consistently without locking active readers:

```powershell
$timestamp = Get-Date -Format "yyyyMMdd_HHmmss"
$backupDir = "C:\backups\medcore"
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null

# Export database (prompts securely for MySQL password)
C:\xampp2\mysql\bin\mysqldump.exe `
  --host=127.0.0.1 `
  --port=3306 `
  --user=root `
  --password `
  --single-transaction `
  --routines `
  --triggers `
  --default-character-set=utf8mb4 `
  doctor_practice_db > "$backupDir\doctor_practice_db_$timestamp.sql"
```

Back up `config/config.local.php` alongside the SQL dump:

```powershell
Copy-Item "C:\xampp2\htdocs\doctor-management-system\config\config.local.php" "$backupDir\config.local_$timestamp.php"
```

---

## 3. Verifying a Backup Before Relying On It
1. Confirm the `.sql` file is non-empty and ends with `-- Dump completed`.
2. Periodically test restoring into a **separate staging database** (e.g., `doctor_practice_staging`)—never overwrite your live database just to test a backup.

---

## 4. Safe Restore Procedure

> **Important:** Do **not** restore directly over an active production database without first taking a snapshot of the current state.

1. Place the clinic portal in maintenance mode or stop Apache temporarily in XAMPP Control Panel.
2. Take an immediate pre-restore safety dump of the current database.
3. Restore into the target database (or a new verified database name):
   ```powershell
   C:\xampp2\mysql\bin\mysql.exe -h 127.0.0.1 -P 3306 -u root -p doctor_practice_db < "C:\backups\medcore\doctor_practice_db_YYYYMMDD_HHMMSS.sql"
   ```
4. If schema updates were released since the backup, sign in as **System Admin** and visit `setup.php` to run **Verify Schema Non-Destructively** (`CREATE TABLE IF NOT EXISTS` / `ensure_phase2_schema()`).
5. Restart Apache and verify login, patient directory, appointments, and audit logs.
