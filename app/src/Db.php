<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** MySQL / MariaDB access. Connection details come from app/config.local.php (written by the installer). */
final class Db
{
    private static ?PDO $pdo = null;

    public static function configured(): bool
    {
        if (self::$pdo !== null) {
            return true;
        }
        $c = Config::get('db');
        return is_array($c) && !empty($c['host']) && !empty($c['name']) && isset($c['user']);
    }

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        if (!self::configured()) {
            throw new RuntimeException('Database is not configured. Run the installer (kurulum).');
        }
        $c = Config::get('db');
        self::$pdo = self::connect(
            (string) $c['host'], (int) ($c['port'] ?? 3306), (string) $c['name'],
            (string) $c['user'], (string) ($c['pass'] ?? '')
        );
        self::migrate();
        return self::$pdo;
    }

    /** Opens a connection; $dbName = null connects to the server only (used by the installer). */
    public static function connect(string $host, int $port, ?string $dbName, string $user, string $pass): PDO
    {
        $dsn = "mysql:host=$host;port=$port;charset=utf8mb4" . ($dbName !== null ? ';dbname=' . $dbName : '');
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00', "
            . "sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        return $pdo;
    }

    /** Lets the installer reuse its own connection. */
    public static function use(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function all(string $sql, array $params = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function row(string $sql, array $params = []): ?array
    {
        return self::one($sql, $params);
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function col(string $sql, array $params = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function exec(string $sql, array $params = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    public static function insert(string $table, array $data): int
    {
        self::assertIdent($table, ...array_keys($data));
        $cols = implode(', ', array_map(static fn($c) => "`$c`", array_keys($data)));
        $marks = implode(', ', array_fill(0, count($data), '?'));
        self::exec("INSERT INTO `$table` ($cols) VALUES ($marks)", array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $params = []): int
    {
        if (!$data) {
            return 0;
        }
        self::assertIdent($table, ...array_keys($data));
        $set = implode(', ', array_map(static fn($c) => "`$c` = ?", array_keys($data)));
        return self::exec("UPDATE `$table` SET $set WHERE $where", [...array_values($data), ...$params]);
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function isDuplicate(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062;
    }

    private static function assertIdent(string ...$names): void
    {
        foreach ($names as $n) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/', $n)) {
                throw new InvalidArgumentException("Invalid SQL identifier: $n");
            }
        }
    }

    /* ------------------------------------------------------------------ schema */

    private const TABLE_OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    /** @return array<int, string[]> */
    private static function migrations(): array
    {
        $o = self::TABLE_OPTS;
        return [
            1 => [
                "CREATE TABLE IF NOT EXISTS users (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    username VARCHAR(32) NOT NULL,
                    display_name VARCHAR(60) NOT NULL,
                    email VARCHAR(190) NULL,
                    password_hash VARCHAR(255) NULL,
                    role ENUM('admin','operator','viewer') NOT NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    avatar VARCHAR(80) NULL,
                    totp_secret TEXT NULL,
                    totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
                    totp_last_step BIGINT NOT NULL DEFAULT 0,
                    recovery_codes TEXT NULL,
                    google_sub VARCHAR(64) NULL,
                    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
                    session_epoch INT UNSIGNED NOT NULL DEFAULT 1,
                    failed_logins INT UNSIGNED NOT NULL DEFAULT 0,
                    locked_until BIGINT NULL,
                    last_login_at BIGINT NULL,
                    last_login_ip VARCHAR(45) NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    UNIQUE KEY uq_users_username (username),
                    UNIQUE KEY uq_users_email (email),
                    UNIQUE KEY uq_users_google (google_sub)
                ) $o",
                "CREATE TABLE IF NOT EXISTS login_attempts (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    ip VARCHAR(45) NOT NULL,
                    username VARCHAR(190) NULL,
                    success TINYINT(1) NOT NULL,
                    created_at BIGINT NOT NULL,
                    KEY idx_login_ip (ip, created_at)
                ) $o",
                "CREATE TABLE IF NOT EXISTS audit_log (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NULL,
                    username VARCHAR(32) NULL,
                    ip VARCHAR(45) NULL,
                    action VARCHAR(64) NOT NULL,
                    target VARCHAR(500) NULL,
                    details TEXT NULL,
                    created_at BIGINT NOT NULL,
                    KEY idx_audit_created (created_at),
                    KEY idx_audit_user (user_id, id)
                ) $o",
                "CREATE TABLE IF NOT EXISTS servers (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(60) NOT NULL,
                    host VARCHAR(255) NOT NULL DEFAULT '',
                    port INT UNSIGNED NOT NULL DEFAULT 22,
                    username VARCHAR(64) NOT NULL DEFAULT '',
                    auth_type ENUM('key','password') NOT NULL DEFAULT 'key',
                    secret_enc MEDIUMTEXT NULL,
                    passphrase_enc TEXT NULL,
                    host_key VARCHAR(120) NULL,
                    profile MEDIUMTEXT NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL
                ) $o",
                "CREATE TABLE IF NOT EXISTS user_commands (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id INT UNSIGNED NOT NULL,
                    title VARCHAR(60) NOT NULL,
                    cmd TEXT NOT NULL,
                    cat VARCHAR(40) NOT NULL DEFAULT 'Genel',
                    descr VARCHAR(140) NOT NULL DEFAULT '',
                    danger TINYINT(1) NOT NULL DEFAULT 0,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    KEY idx_user_commands_user (user_id),
                    CONSTRAINT fk_user_commands_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) $o",
                "CREATE TABLE IF NOT EXISTS settings (
                    name VARCHAR(64) NOT NULL PRIMARY KEY,
                    value MEDIUMTEXT NOT NULL
                ) $o",
            ],
            2 => [
                "CREATE TABLE IF NOT EXISTS update_history (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    version_from VARCHAR(32) NOT NULL,
                    version_to VARCHAR(32) NOT NULL,
                    status ENUM('success','failed','rollback') NOT NULL,
                    actor VARCHAR(64) NOT NULL DEFAULT '',
                    backup_file VARCHAR(255) NULL,
                    error_msg TEXT NULL,
                    created_at BIGINT NOT NULL,
                    KEY idx_update_history_created (created_at)
                ) $o",
            ],
            3 => [
                "CREATE TABLE IF NOT EXISTS scheduled_tasks (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(64) NOT NULL,
                    handler VARCHAR(64) NOT NULL,
                    active TINYINT(1) NOT NULL DEFAULT 1,
                    interval_sec INT UNSIGNED NOT NULL DEFAULT 60,
                    last_run_at BIGINT NULL,
                    last_status ENUM('success','failed','timeout','skipped') NULL,
                    last_error TEXT NULL,
                    error_count INT UNSIGNED NOT NULL DEFAULT 0,
                    next_run_at BIGINT NOT NULL DEFAULT 0,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    UNIQUE KEY uq_scheduled_name (name),
                    KEY idx_scheduled_next (active, next_run_at)
                ) $o",
                "CREATE TABLE IF NOT EXISTS task_runs (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    task_id INT UNSIGNED NOT NULL,
                    task_name VARCHAR(64) NOT NULL,
                    started_at BIGINT NOT NULL,
                    finished_at BIGINT NOT NULL,
                    status ENUM('success','failed','timeout','skipped') NOT NULL,
                    output MEDIUMTEXT NULL,
                    duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
                    KEY idx_task_runs_task (task_id, started_at),
                    KEY idx_task_runs_started (started_at)
                ) $o",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('watchdog', 'watchdog', 1, 60, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            4 => [
                "CREATE TABLE IF NOT EXISTS events (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    type VARCHAR(64) NOT NULL,
                    severity ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
                    source VARCHAR(128) NOT NULL,
                    message TEXT NOT NULL,
                    threshold_val VARCHAR(64) NULL,
                    current_val VARCHAR(64) NULL,
                    first_seen_at BIGINT NOT NULL,
                    last_seen_at BIGINT NOT NULL,
                    repeat_count INT UNSIGNED NOT NULL DEFAULT 1,
                    status ENUM('open','acknowledged','resolved') NOT NULL DEFAULT 'open',
                    resolved_at BIGINT NULL,
                    meta JSON NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    KEY idx_events_status_sev (status, severity),
                    KEY idx_events_type_source (type, source),
                    KEY idx_events_last_seen (last_seen_at)
                ) $o",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('server_metrics', 'server_metrics', 1, 60, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            5 => [
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('scheduled_backup', 'scheduled_backup', 0, 86400, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            6 => [
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('backup_integrity_check', 'backup_integrity_check', 0, 86400, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('update_check', 'update_check', 1, 3600, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('log_analysis', 'log_analysis', 1, 300, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('temp_cleanup', 'temp_cleanup', 1, 86400, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('report_generation', 'report_generation', 1, 3600, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            7 => [
                "CREATE TABLE IF NOT EXISTS protected_paths (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL DEFAULT 1,
                    path VARCHAR(500) NOT NULL,
                    path_type ENUM('file','directory') NOT NULL DEFAULT 'file',
                    is_recursive TINYINT(1) NOT NULL DEFAULT 0,
                    allow_read TINYINT(1) NOT NULL DEFAULT 1,
                    allow_write TINYINT(1) NOT NULL DEFAULT 0,
                    description VARCHAR(255) NOT NULL DEFAULT '',
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    UNIQUE KEY uq_protected_path (tenant_id, server_id, path(191)),
                    KEY idx_protected_tenant_server (tenant_id, server_id)
                ) $o",
                "CREATE TABLE IF NOT EXISTS protection_findings (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    finding_id VARCHAR(128) NOT NULL,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL DEFAULT 1,
                    category VARCHAR(64) NOT NULL,
                    severity ENUM('info','low','medium','high','critical') NOT NULL DEFAULT 'info',
                    target_path VARCHAR(255) NOT NULL,
                    check_name VARCHAR(128) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    evidence TEXT NULL,
                    confidence ENUM('low','medium','high') NOT NULL DEFAULT 'high',
                    is_game_default TINYINT(1) NOT NULL DEFAULT 0,
                    risk_accepted TINYINT(1) NOT NULL DEFAULT 0,
                    accepted_by VARCHAR(64) NULL,
                    accepted_at BIGINT NULL,
                    accepted_reason TEXT NULL,
                    status ENUM('open','accepted','resolved') NOT NULL DEFAULT 'open',
                    first_seen_at BIGINT NOT NULL,
                    last_seen_at BIGINT NOT NULL,
                    audit_history JSON NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    UNIQUE KEY uq_findings_id (finding_id),
                    KEY idx_findings_lookup (tenant_id, server_id, status, severity),
                    KEY idx_findings_target (target_path),
                    KEY idx_findings_last_seen (last_seen_at)
                ) $o",
                "CREATE TABLE IF NOT EXISTS protection_command_log (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NOT NULL,
                    command_key VARCHAR(64) NOT NULL,
                    executed_command TEXT NOT NULL,
                    status ENUM('success','failed','rejected','timeout') NOT NULL,
                    output_snippet TEXT NULL,
                    execution_time_ms INT UNSIGNED NOT NULL DEFAULT 0,
                    created_at BIGINT NOT NULL,
                    KEY idx_cmd_log (tenant_id, server_id, created_at)
                ) $o",
            ],
            8 => [
                "CREATE TABLE IF NOT EXISTS file_integrity_baselines (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL DEFAULT 1,
                    path VARCHAR(500) NOT NULL,
                    sha256 VARCHAR(64) NOT NULL,
                    size BIGINT NOT NULL,
                    file_type VARCHAR(64) NOT NULL DEFAULT 'file',
                    permissions VARCHAR(10) NULL,
                    status ENUM('pending_approval','approved','superseded','rejected') NOT NULL DEFAULT 'pending_approval',
                    approved_by VARCHAR(64) NULL,
                    approved_at BIGINT NULL,
                    created_by VARCHAR(64) NOT NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    KEY idx_baseline_lookup (tenant_id, server_id, path(191), status)
                ) $o",
                "CREATE TABLE IF NOT EXISTS file_integrity_scans (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL DEFAULT 1,
                    path VARCHAR(500) NOT NULL,
                    scan_sha256 VARCHAR(64) NOT NULL,
                    scan_size BIGINT NOT NULL,
                    baseline_sha256 VARCHAR(64) NULL,
                    status ENUM('match','changed','new_file','missing','baseline_missing') NOT NULL,
                    change_origin ENUM('panel_operation','external_change','unknown_origin','none') NOT NULL DEFAULT 'none',
                    operation_id VARCHAR(64) NULL,
                    details JSON NULL,
                    scanned_at BIGINT NOT NULL,
                    KEY idx_scans_lookup (tenant_id, server_id, path(191), scanned_at)
                ) $o",
                "CREATE TABLE IF NOT EXISTS file_integrity_exceptions (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL DEFAULT 1,
                    path VARCHAR(500) NOT NULL,
                    reason TEXT NOT NULL,
                    is_game_dynamic TINYINT(1) NOT NULL DEFAULT 1,
                    created_by VARCHAR(64) NOT NULL,
                    created_at BIGINT NOT NULL,
                    UNIQUE KEY uq_exception_path (tenant_id, server_id, path(191))
                ) $o",
            ],
            9 => [
                "CREATE TABLE IF NOT EXISTS file_versions (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default',
                    server_id INT UNSIGNED NOT NULL DEFAULT 1,
                    path VARCHAR(500) NOT NULL,
                    version_num INT UNSIGNED NOT NULL DEFAULT 1,
                    sha256 VARCHAR(64) NOT NULL,
                    size BIGINT NOT NULL DEFAULT 0,
                    content_enc LONGTEXT NOT NULL,
                    description VARCHAR(255) NOT NULL DEFAULT '',
                    created_by VARCHAR(64) NOT NULL,
                    created_at BIGINT NOT NULL,
                    KEY idx_file_versions (tenant_id, server_id, path(191), version_num)
                ) $o",
            ],
            10 => [
                "ALTER TABLE users MODIFY COLUMN role ENUM('admin','operator','viewer','sistem') NOT NULL",
                "UPDATE users SET role = 'sistem' WHERE username = 'cyclonies'",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('protection_audit', 'protection_audit', 0, 86400, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            11 => [
                "CREATE TABLE IF NOT EXISTS manual_stops (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    core_name VARCHAR(128) NOT NULL,
                    user_id INT UNSIGNED NULL,
                    stopped_at BIGINT NOT NULL,
                    expires_at BIGINT NOT NULL,
                    UNIQUE KEY uq_core_stop (core_name),
                    KEY idx_manual_stops_expires (expires_at)
                ) $o",
            ],
            12 => [
                "CREATE TABLE IF NOT EXISTS crash_groups (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    signature VARCHAR(64) NOT NULL,
                    first_seen BIGINT NOT NULL,
                    last_seen BIGINT NOT NULL,
                    count INT UNSIGNED NOT NULL DEFAULT 1,
                    service VARCHAR(64) NOT NULL,
                    status ENUM('open','incelendi','kabul') NOT NULL DEFAULT 'open',
                    top_frame VARCHAR(255) NOT NULL DEFAULT '',
                    signal_name VARCHAR(64) NOT NULL DEFAULT '',
                    sample_output TEXT NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    UNIQUE KEY uq_crash_sig (signature),
                    KEY idx_crash_groups_status (status),
                    KEY idx_crash_groups_last (last_seen)
                ) $o",
                "CREATE TABLE IF NOT EXISTS crash_events (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    group_id INT UNSIGNED NOT NULL,
                    core_path VARCHAR(500) NOT NULL,
                    service VARCHAR(64) NOT NULL,
                    crashed_at BIGINT NOT NULL,
                    is_after_deploy TINYINT(1) NOT NULL DEFAULT 0,
                    created_at BIGINT NOT NULL,
                    KEY idx_crash_events_group (group_id),
                    KEY idx_crash_events_time (crashed_at)
                ) $o",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('crash_group_scan', 'crash_group_scan', 0, 1800, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            13 => [
                "CREATE TABLE IF NOT EXISTS timeline_notes (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id BIGINT UNSIGNED NULL,
                    author VARCHAR(64) NOT NULL,
                    text TEXT NOT NULL,
                    source_ref VARCHAR(128) NULL,
                    created_at BIGINT NOT NULL,
                    KEY idx_timeline_notes_created (created_at)
                ) $o",
            ],
            14 => [
                "CREATE TABLE IF NOT EXISTS process_samples (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    core VARCHAR(64) NOT NULL,
                    recorded_at BIGINT NOT NULL,
                    rss_kb INT UNSIGNED NOT NULL,
                    vsz_kb INT UNSIGNED NOT NULL DEFAULT 0,
                    cpu_pct FLOAT NOT NULL DEFAULT 0,
                    etime_sec INT UNSIGNED NOT NULL DEFAULT 0,
                    KEY idx_proc_samples_core_time (core, recorded_at),
                    KEY idx_proc_samples_time (recorded_at)
                ) $o",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('resource_sample', 'resource_sample', 0, 300, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            15 => [
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('disk_health', 'disk_health', 0, 21600, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            16 => [
                "CREATE TABLE IF NOT EXISTS server_cards (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    created_at BIGINT NOT NULL,
                    card_json MEDIUMTEXT NOT NULL,
                    summary_hash VARCHAR(64) NOT NULL,
                    KEY idx_server_cards_created (created_at)
                ) $o",
                "INSERT INTO scheduled_tasks (name, handler, active, interval_sec, next_run_at, created_at, updated_at)
                 VALUES ('server_card_snapshot', 'server_card_snapshot', 0, 86400, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UNIX_TIMESTAMP()",
            ],
            17 => [
                "UPDATE scheduled_tasks SET active = 1, interval_sec = 86400 WHERE handler = 'scheduled_backup'",
            ],
            18 => [
                "ALTER TABLE protection_findings MODIFY COLUMN finding_id VARCHAR(128) NOT NULL",
            ],
        ];
    }

    public static function latestVersion(): int
    {
        return max(array_keys(self::migrations()));
    }

    /** Applies pending migrations. A named lock keeps concurrent requests from racing. */
    public static function migrate(): void
    {
        $pdo = self::$pdo ?? self::pdo();
        $isSqlite = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite';

        if ($isSqlite) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
                version INTEGER PRIMARY KEY,
                applied_at BIGINT NOT NULL
            )");
            $current = (int) $pdo->query('SELECT COALESCE(MAX(version), 0) FROM schema_migrations')->fetchColumn();
            if ($current >= self::latestVersion()) {
                return;
            }
            foreach (self::migrations() as $version => $statements) {
                if ($version <= $current) {
                    continue;
                }
                foreach ($statements as $sql) {
                    $s = preg_replace('/ENGINE=[A-Za-z0-9]+\s*(DEFAULT\s+CHARSET=[A-Za-z0-9]+)?(\s*COLLATE=[A-Za-z0-9_]+)?/i', '', $sql);
                    $s = str_replace(['INT UNSIGNED NOT NULL AUTO_INCREMENT', 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT'], 'INTEGER', $s);
                    $s = preg_replace('/ENUM\([^)]+\)/i', 'TEXT', $s);
                    $s = preg_replace('/JSON/i', 'TEXT', $s);
                    $s = preg_replace('/\([0-9]+\)/', '', $s); // strip index lengths like path(191)
                    $s = preg_replace('/\bON DUPLICATE KEY UPDATE.*$/i', '', $s);
                    try {
                        $pdo->exec($s);
                    } catch (\Throwable) {}
                }
                $st = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
                $st->execute([$version, time()]);
            }
            return;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
            version INT UNSIGNED NOT NULL PRIMARY KEY,
            applied_at BIGINT NOT NULL
        ) " . self::TABLE_OPTS);
        $current = (int) $pdo->query('SELECT COALESCE(MAX(version), 0) FROM schema_migrations')->fetchColumn();
        if ($current >= self::latestVersion()) {
            return;
        }
        if ((int) $pdo->query("SELECT GET_LOCK('panel_migrate', 30)")->fetchColumn() !== 1) {
            throw new RuntimeException('Database migration lock could not be acquired.');
        }
        try {
            $current = (int) $pdo->query('SELECT COALESCE(MAX(version), 0) FROM schema_migrations')->fetchColumn();
            foreach (self::migrations() as $version => $statements) {
                if ($version <= $current) {
                    continue;
                }
                foreach ($statements as $sql) {
                    $pdo->exec($sql); // DDL commits implicitly in MySQL; statements are idempotent
                }
                $st = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
                $st->execute([$version, time()]);
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('panel_migrate')");
        }
    }
}
