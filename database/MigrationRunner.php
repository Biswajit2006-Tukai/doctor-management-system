<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Direct access forbidden. Database migrations must be executed via CLI.');
}

final class MigrationRunner
{
    private PDO $pdo;
    private string $migrationsDir;

    public function __construct(PDO $pdo, ?string $migrationsDir = null)
    {
        $this->pdo           = $pdo;
        $this->migrationsDir = rtrim($migrationsDir ?? (__DIR__ . '/migrations'), '/\\');
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getMigrationsDir(): string
    {
        return $this->migrationsDir;
    }

    /**
     * Non-destructively creates the schema_migrations tracking table if missing.
     */
    public function ensureMigrationsTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `migration_name` VARCHAR(190) NOT NULL,
                `batch` INT UNSIGNED NOT NULL DEFAULT 1,
                `checksum` CHAR(64) NOT NULL,
                `executed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_schema_migrations_name` (`migration_name`),
                KEY `idx_schema_migrations_batch` (`batch`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * Computes a line-ending-normalized SHA-256 checksum for a migration file.
     */
    public function computeChecksum(string $filePath): string
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new RuntimeException('Unable to read migration file: ' . $filePath);
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        return hash('sha256', $normalized);
    }

    /**
     * Discovers all .php and .sql migration files sorted sequentially by filename.
     *
     * @return array<int, array{name: string, path: string, type: string}>
     */
    public function discoverMigrationFiles(): array
    {
        if (!is_dir($this->migrationsDir)) {
            return [];
        }

        $entries = scandir($this->migrationsDir);
        if ($entries === false) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $fullPath = $this->migrationsDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($fullPath)) {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!in_array($ext, ['php', 'sql'], true)) {
                continue;
            }
            $files[] = [
                'name' => $entry,
                'path' => $fullPath,
                'type' => $ext,
            ];
        }

        usort(
            $files,
            static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name'])
        );

        return $files;
    }

    /**
     * Returns executed migration rows keyed by migration_name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getExecutedMigrations(): array
    {
        if (!$this->tableExists('schema_migrations')) {
            return [];
        }

        $rows = $this->pdo->query(
            'SELECT id, migration_name, batch, checksum, executed_at
             FROM `schema_migrations`
             ORDER BY `batch` ASC, `id` ASC'
        )->fetchAll();

        $map = [];
        foreach ($rows as $row) {
            $map[$row['migration_name']] = $row;
        }
        return $map;
    }

    /**
     * Returns full migration status, pending list, checksum mismatches, and execution history.
     *
     * @return array{
     *   table_exists: bool,
     *   migrations: array<int, array<string, mixed>>,
     *   pending: array<int, array<string, mixed>>,
     *   modified: array<int, array<string, mixed>>,
     *   missing_files: array<int, array<string, mixed>>,
     *   history: array<int, array<string, mixed>>,
     *   next_batch: int
     * }
     */
    public function getStatusReport(): array
    {
        $tableExists = $this->tableExists('schema_migrations');
        $discovered  = $this->discoverMigrationFiles();
        $executed    = $tableExists ? $this->getExecutedMigrations() : [];

        $migrations = [];
        $pending    = [];
        $modified   = [];
        $seenNames  = [];
        $maxBatch   = 0;

        foreach ($executed as $exRow) {
            $maxBatch = max($maxBatch, (int) $exRow['batch']);
        }

        foreach ($discovered as $file) {
            $name            = $file['name'];
            $seenNames[$name] = true;
            $currentChecksum = $this->computeChecksum($file['path']);

            if (isset($executed[$name])) {
                $rec        = $executed[$name];
                $isModified = !hash_equals((string) $rec['checksum'], $currentChecksum);
                $status     = $isModified ? 'modified' : 'executed';

                $entry = [
                    'name'             => $name,
                    'path'             => $file['path'],
                    'type'             => $file['type'],
                    'status'           => $status,
                    'batch'            => (int) $rec['batch'],
                    'stored_checksum'  => (string) $rec['checksum'],
                    'current_checksum' => $currentChecksum,
                    'executed_at'      => (string) $rec['executed_at'],
                ];

                if ($isModified) {
                    $modified[] = $entry;
                }
            } else {
                $entry = [
                    'name'             => $name,
                    'path'             => $file['path'],
                    'type'             => $file['type'],
                    'status'           => 'pending',
                    'batch'            => null,
                    'stored_checksum'  => null,
                    'current_checksum' => $currentChecksum,
                    'executed_at'      => null,
                ];
                $pending[] = $entry;
            }

            $migrations[] = $entry;
        }

        $missingFiles = [];
        foreach ($executed as $name => $rec) {
            if (!isset($seenNames[$name])) {
                $missingFiles[] = [
                    'name'             => $name,
                    'path'             => null,
                    'type'             => pathinfo($name, PATHINFO_EXTENSION),
                    'status'           => 'missing_file',
                    'batch'            => (int) $rec['batch'],
                    'stored_checksum'  => (string) $rec['checksum'],
                    'current_checksum' => null,
                    'executed_at'      => (string) $rec['executed_at'],
                ];
            }
        }

        return [
            'table_exists'  => $tableExists,
            'migrations'    => $migrations,
            'pending'       => $pending,
            'modified'      => $modified,
            'missing_files' => $missingFiles,
            'history'       => array_values($executed),
            'next_batch'    => $maxBatch + 1,
        ];
    }

    /**
     * Executes all pending migrations sequentially and records them in schema_migrations.
     *
     * @return array{
     *   ok: bool,
     *   executed: array<int, array<string, mixed>>,
     *   skipped: int,
     *   batch: int,
     *   error?: string
     * }
     */
    public function migrate(bool $dryRun = false, bool $allowModifiedChecksums = false): array
    {
        if (!$dryRun) {
            $this->ensureMigrationsTable();
        }

        $report = $this->getStatusReport();

        if (!$allowModifiedChecksums && !empty($report['modified'])) {
            $names = array_column($report['modified'], 'name');
            return [
                'ok'       => false,
                'executed' => [],
                'skipped'  => 0,
                'batch'    => $report['next_batch'],
                'error'    => 'Checksum mismatch detected on already-executed migration(s): '
                    . implode(', ', $names)
                    . '. Create a new incremental migration instead of editing executed migrations.',
            ];
        }

        $pending = $report['pending'];
        if (empty($pending)) {
            return [
                'ok'       => true,
                'executed' => [],
                'skipped'  => count($report['migrations']),
                'batch'    => $report['next_batch'],
            ];
        }

        $batch    = $report['next_batch'];
        $executed = [];

        if ($dryRun) {
            foreach ($pending as $mig) {
                $executed[] = [
                    'name'     => $mig['name'],
                    'batch'    => $batch,
                    'checksum' => $mig['current_checksum'],
                    'dry_run'  => true,
                ];
            }
            return [
                'ok'       => true,
                'executed' => $executed,
                'skipped'  => count($report['migrations']) - count($pending),
                'batch'    => $batch,
            ];
        }

        $insertStmt = $this->pdo->prepare(
            'INSERT INTO `schema_migrations` (`migration_name`, `batch`, `checksum`) VALUES (?, ?, ?)'
        );

        foreach ($pending as $mig) {
            try {
                // Re-verify inside loop so the same migration is never executed twice
                $dupChk = $this->pdo->prepare('SELECT COUNT(*) FROM `schema_migrations` WHERE `migration_name` = ?');
                $dupChk->execute([$mig['name']]);
                if ((int) $dupChk->fetchColumn() > 0) {
                    continue;
                }

                $this->pdo->beginTransaction();

                if ($mig['type'] === 'sql') {
                    $sqlContent = (string) file_get_contents($mig['path']);
                    $this->execSafeSql($sqlContent);
                } else {
                    $this->runPhpMigration($mig['path']);
                }

                $insertStmt->execute([
                    $mig['name'],
                    $batch,
                    $mig['current_checksum'],
                ]);

                // MySQL DDL statements implicitly commit transactions; check before committing.
                if ($this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }

                $executed[] = [
                    'name'     => $mig['name'],
                    'batch'    => $batch,
                    'checksum' => $mig['current_checksum'],
                ];
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if (function_exists('app_log_error')) {
                    app_log_error('MIGRATION_FAILURE:' . $mig['name'], $e);
                }
                return [
                    'ok'       => false,
                    'executed' => $executed,
                    'skipped'  => count($report['migrations']) - count($pending),
                    'batch'    => $batch,
                    'error'    => sprintf('Migration "%s" failed: %s', $mig['name'], $e->getMessage()),
                ];
            }
        }

        return [
            'ok'       => true,
            'executed' => $executed,
            'skipped'  => count($report['migrations']) - count($pending),
            'batch'    => $batch,
        ];
    }

    /**
     * Executes a PHP migration file safely.
     * Supports files returning a callable `function (PDO $pdo, MigrationRunner $runner): void`
     * or an array with `'up' => callable`.
     */
    private function runPhpMigration(string $filePath): void
    {
        $migration = require $filePath;

        if (is_callable($migration)) {
            $migration($this->pdo, $this);
            return;
        }

        if (is_array($migration) && isset($migration['up']) && is_callable($migration['up'])) {
            ($migration['up'])($this->pdo, $this);
            return;
        }

        throw new RuntimeException('PHP migration must return a callable or an array containing an "up" callable: ' . basename($filePath));
    }

    /**
     * Parses and executes non-destructive SQL statements while rejecting destructive operations.
     */
    public function execSafeSql(string $sqlContent): int
    {
        // Remove /* ... */ block comments (preserving MySQL conditional /*! ... */ if any? Strip normal /* */)
        $withoutBlockComments = preg_replace('/\/\*[\s\S]*?\*\//', '', $sqlContent) ?? $sqlContent;
        $lines                = preg_split('/\R/', $withoutBlockComments) ?: [];
        $cleaned              = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                continue;
            }
            $cleaned[] = $line;
        }

        $joined     = implode("\n", $cleaned);
        $rawParts   = explode(';', $joined);
        $executed   = 0;

        foreach ($rawParts as $part) {
            $stmt = trim($part);
            if ($stmt === '') {
                continue;
            }

            if ($this->isDestructiveSql($stmt)) {
                throw new RuntimeException('Refused destructive SQL statement in migration: ' . substr($stmt, 0, 120));
            }

            $this->pdo->exec($stmt);
            $executed++;
        }

        return $executed;
    }

    /**
     * Guards against DROP, TRUNCATE, DELETE, RENAME, or ALTER TABLE ... DROP statements.
     */
    public function isDestructiveSql(string $sql): bool
    {
        if (preg_match('/^\s*(DROP|TRUNCATE|DELETE|RENAME)\b/i', $sql)) {
            return true;
        }

        if (preg_match('/^\s*ALTER\s+TABLE\b[\s\S]*\bDROP\s+(COLUMN|INDEX|KEY|PRIMARY|FOREIGN|CONSTRAINT)\b/i', $sql)) {
            return true;
        }

        return false;
    }

    // ------------------------------------------------------------------------
    // Safe Idempotent Schema Inspection & Non-Destructive Alteration Helpers
    // ------------------------------------------------------------------------

    public function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    public function columnExists(string $table, string $column): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    public function indexExists(string $table, string $indexName): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        );
        $stmt->execute([$table, $indexName]);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    public function foreignKeyExists(string $table, string $constraintName): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?'
        );
        $stmt->execute([$table, $constraintName, 'FOREIGN KEY']);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    public function addColumnIfMissing(string $table, string $column, string $definition, ?string $afterColumn = null): bool
    {
        if ($this->columnExists($table, $column)) {
            return false;
        }

        $sql = sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition);
        if ($afterColumn !== null && $afterColumn !== '' && $this->columnExists($table, $afterColumn)) {
            $sql .= sprintf(' AFTER `%s`', $afterColumn);
        }

        $this->pdo->exec($sql);
        return true;
    }

    public function addIndexIfMissing(string $table, string $indexName, string $columnsSql, bool $unique = false): bool
    {
        if ($this->indexExists($table, $indexName)) {
            return false;
        }

        $keyword = $unique ? 'ADD UNIQUE KEY' : 'ADD KEY';
        $sql     = sprintf('ALTER TABLE `%s` %s `%s` (%s)', $table, $keyword, $indexName, $columnsSql);
        $this->pdo->exec($sql);
        return true;
    }

    public function addForeignKeyIfMissing(string $table, string $constraintName, string $fkDefinitionSql): bool
    {
        if ($this->foreignKeyExists($table, $constraintName)) {
            return false;
        }

        $sql = sprintf('ALTER TABLE `%s` ADD CONSTRAINT `%s` %s', $table, $constraintName, $fkDefinitionSql);
        $this->pdo->exec($sql);
        return true;
    }
}
