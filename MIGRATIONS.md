# MedCore Practice — Database Migration System (`MIGRATIONS.md`)

A safe, CLI-first, PDO-based database migration system for **MedCore Practice** (`Core PHP 8.3`, `MySQL 8`, `PDO`).

---

## 1. Directory Structure

```text
database/
  migrations/
    0001_baseline_existing_schema.php
    0002_patients_search_indexes.php
    0003_doctors_schedule_indexes.php
    0004_appointments_queue_indexes.php
    0005_consultations_clinical_indexes.php
    0006_prescriptions_clinical_indexes.php
    0007_billing_reporting_indexes.php
    .htaccess
  MigrationRunner.php
  migrate.php
  migration_status.php
  schema.sql
  .htaccess
```

### Tracking Table: `schema_migrations`
`MigrationRunner` automatically ensures `schema_migrations` exists using `CREATE TABLE IF NOT EXISTS`:

| Column | Type | Description |
| :--- | :--- | :--- |
| `id` | `INT UNSIGNED` | Auto-increment primary key |
| `migration_name` | `VARCHAR(190)` | Unique migration filename |
| `batch` | `INT UNSIGNED` | Sequential execution batch number |
| `checksum` | `CHAR(64)` | Line-ending-normalized SHA-256 hash of the migration file |
| `executed_at` | `TIMESTAMP` | Timestamp when migration succeeded |

---

## 2. Security & Safety Guarantees

1. **Non-Destructive by Design**:
   - Never `DROP` tables or databases.
   - Never `TRUNCATE` tables or `DELETE` existing records.
   - Never reset the database or overwrite existing user/patient/clinical/billing data.
   - SQL migrations are scanned by `MigrationRunner::isDestructiveSql()` and refused if destructive keywords (`DROP`, `TRUNCATE`, `DELETE`, `RENAME`, `ALTER TABLE ... DROP`) appear.
2. **No Auto-Run on Web Requests**:
   - Visiting the web application never executes migrations automatically.
3. **Public Access Blocked**:
   - `database/.htaccess` and `database/migrations/.htaccess` deny all HTTP requests.
   - `MigrationRunner.php`, `migrate.php`, and `migration_status.php` enforce `PHP_SAPI === 'cli'` and return **HTTP 403** if accessed via a web server.
4. **Checksum Integrity**:
   - Every executed migration stores its SHA-256 checksum. If an already-executed migration file is later edited, `status` flags `MODIFIED!` and `migrate` safely aborts before executing new migrations.

---

## 3. Backing Up the Database (Required Before Migrating)

Always take a non-destructive InnoDB snapshot of `doctor_practice_db` outside `htdocs` before running `migrate`:

```powershell
$timestamp = Get-Date -Format "yyyyMMdd_HHmmss"
$backupDir = "C:\backups\medcore"
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null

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

Verify the backup file ends with `-- Dump completed`. See [docs/BACKUP_AND_RESTORE.md](docs/BACKUP_AND_RESTORE.md) for full restore instructions.

---

## 4. Checking Migration Status & History

Run from inside `database/` (or pass `database/migrate.php` from the project root):

```powershell
cd C:\xampp2\htdocs\doctor-management-system\database

# Full status report (all migrations, pending count, checksum alerts, execution history)
C:\xampp2\php\php.exe migrate.php status

# Or invoke the standalone status script directly:
C:\xampp2\php\php.exe migration_status.php

# Show only pending migrations
C:\xampp2\php\php.exe migrate.php pending

# Show only executed batch history
C:\xampp2\php\php.exe migrate.php history
```

---

## 5. Executing Migrations

1. Take a database backup (see Section 3).
2. Preview pending migrations without modifying the database:
   ```powershell
   C:\xampp2\php\php.exe migrate.php migrate --dry-run
   ```
3. Run all pending migrations sequentially:
   ```powershell
   C:\xampp2\php\php.exe migrate.php migrate
   ```
   - Executed migrations are never run twice.
   - All migrations executed in one run share the same incremental `batch` number.

---

## 6. Creating New Migration Files

### Option A: Scaffold via CLI (Recommended)
```powershell
C:\xampp2\php\php.exe migrate.php make add_patient_preferred_language
```
This creates `database/migrations/0008_add_patient_preferred_language.php`:

```php
<?php
declare(strict_types=1);

return static function (PDO $pdo, MigrationRunner $runner): void {
    $runner->addColumnIfMissing('patients', 'preferred_language', 'VARCHAR(40) NULL', 'address');
    $runner->addIndexIfMissing('patients', 'idx_patients_preferred_language', '`preferred_language`');
};
```

### Available Idempotent Helper Methods on `$runner`
- `$runner->tableExists(string $table): bool`
- `$runner->columnExists(string $table, string $column): bool`
- `$runner->indexExists(string $table, string $indexName): bool`
- `$runner->foreignKeyExists(string $table, string $constraintName): bool`
- `$runner->addColumnIfMissing(string $table, string $column, string $definition, ?string $afterColumn = null): bool`
- `$runner->addIndexIfMissing(string $table, string $indexName, string $columnsSql, bool $unique = false): bool`
- `$runner->addForeignKeyIfMissing(string $table, string $constraintName, string $fkDefinitionSql): bool`
- `$runner->execSafeSql(string $sql): int`

### Option B: Safe SQL Migration (`.sql`)
Create a numbered file such as `database/migrations/0008_add_lab_notes_index.sql` containing only non-destructive statements (`CREATE TABLE IF NOT EXISTS`, `ALTER TABLE ... ADD COLUMN`, `ALTER TABLE ... ADD INDEX`, `INSERT IGNORE`).

---

## 7. Handling Failed Migrations & Checksum Mismatches

### If a Migration Fails
1. **Execution Halts Immediately**: `MigrationRunner` stops sequential execution at the failed migration, rolls back any open transaction (`$pdo->inTransaction()`), and **does not** insert the failed migration into `schema_migrations`.
2. **Inspect Logs**: Check the CLI error output and `logs/app.log` for exact SQL/PDO error details.
3. **Fix Forward Safely**:
   - Correct the pending migration file (since it was not recorded in `schema_migrations` yet).
   - Ensure the migration uses idempotent checks (`addColumnIfMissing`, `addIndexIfMissing`, `CREATE TABLE IF NOT EXISTS`) so any DDL executed before a mid-script error is safely skipped on retry.
   - Re-run `php migrate.php status` and `php migrate.php migrate`.
   - If data state was partially altered prior to a DDL failure, restore from your pre-migration `mysqldump` snapshot before retrying.

### If a Checksum Mismatch Occurs (`MODIFIED!`)
- Never edit a migration file that has already been executed in `schema_migrations`.
- Revert the accidental edit to the old migration file and create a **new** incremental migration (`php migrate.php make <change_name>`) for the additional schema update.
- Only in rare administrative recovery cases where you intentionally fixed whitespace/comments on a verified identical migration should `--force-checksum` be considered.
