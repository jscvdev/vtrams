<?php

declare(strict_types=1);

function handler_user_sql_error_message(): string
{
    return 'A database error occurred. Please try again. The system administrator has been notified.';
}

function handler_is_sql_error(Throwable $e): bool
{
    if ($e instanceof PDOException) {
        return true;
    }

    if (class_exists(TransactionImplicitCommitException::class) && $e instanceof TransactionImplicitCommitException) {
        return true;
    }

    $message = strtolower($e->getMessage());

    return str_contains($message, 'sqlstate')
        || str_contains($message, 'sql syntax')
        || str_contains($message, 'integrity constraint')
        || str_contains($message, 'deadlock')
        || str_contains($message, 'duplicate entry');
}

function sql_error_log_classify(Throwable $e): string
{
    if (class_exists(TransactionImplicitCommitException::class) && $e instanceof TransactionImplicitCommitException) {
        return 'Implicit commit / transaction boundary';
    }

    $sqlState = '';
    if ($e instanceof PDOException) {
        $info = $e->errorInfo ?? [];
        $sqlState = (string) ($info[0] ?? $e->getCode());
    }

    $sqlState = strtoupper(trim($sqlState));
    $prefix = substr($sqlState, 0, 2);

    return match (true) {
        $sqlState === '23000' || str_contains(strtolower($e->getMessage()), 'duplicate') => 'Integrity constraint / duplicate key',
        $sqlState === '42S02' => 'Missing table',
        $sqlState === '42S22' => 'Missing column',
        $sqlState === '42000' => 'Syntax error or access violation',
        $sqlState === '40001' || $sqlState === '1213' => 'Deadlock',
        $sqlState === 'HY000' => 'General SQL error',
        $sqlState === '22001' => 'Data too long',
        $prefix === '08' => 'Connection error',
        $prefix === '22' => 'Data exception',
        $prefix === '23' => 'Integrity constraint',
        $prefix === '40' => 'Transaction rollback',
        $prefix === '42' => 'Syntax or schema error',
        $e instanceof PDOException => 'PDO exception',
        default => 'Database error',
    };
}

function sql_error_log_handler_name(?string $explicit = null): string
{
    if (is_string($explicit) && trim($explicit) !== '') {
        return trim($explicit);
    }

    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');
    $script = str_replace('\\', '/', $script);
    if ($script !== '') {
        if (preg_match('#/(protected/handler/.+)$#', $script, $m)) {
            return $m[1];
        }

        return ltrim($script, '/');
    }

    return basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? 'unknown'));
}

function sql_error_log_new_pdo(): ?PDO
{
    static $logPdo = false;
    if ($logPdo instanceof PDO) {
        return $logPdo;
    }
    if ($logPdo === null) {
        return null;
    }

    try {
        if (!isset($_ENV['DB_HOST'], $_ENV['DB_NAME'], $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD'])) {
            $logPdo = null;

            return null;
        }

        $dsn = 'mysql:host=' . $_ENV['DB_HOST']
            . ';dbname=' . $_ENV['DB_NAME']
            . ';charset=' . ($_ENV['DB_CHARSET'] ?? 'utf8mb4');
        $pdo = new PDO($dsn, $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD']);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $logPdo = $pdo;

        return $pdo;
    } catch (Throwable) {
        $logPdo = null;

        return null;
    }
}

function sql_error_logs_ensure_schema(?PDO $pdo = null): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo = $pdo instanceof PDO ? $pdo : sql_error_log_new_pdo();
    if (!$pdo instanceof PDO || $pdo->inTransaction()) {
        return;
    }

    $done = true;

    require_once __DIR__ . '/schema_cache_helper.inc.php';
    if (schema_table_exists($pdo, 'sql_error_logs')) {
        return;
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS sql_error_logs (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                triggered_at DATETIME NOT NULL,
                user_name VARCHAR(255) NOT NULL DEFAULT '',
                user_udc VARCHAR(64) NOT NULL DEFAULT '',
                handler VARCHAR(255) NOT NULL DEFAULT '',
                error_type VARCHAR(128) NOT NULL DEFAULT '',
                sql_state VARCHAR(16) NOT NULL DEFAULT '',
                driver_code VARCHAR(32) NOT NULL DEFAULT '',
                error_message TEXT NOT NULL,
                request_uri VARCHAR(512) NOT NULL DEFAULT '',
                viewed_at DATETIME NULL,
                viewed_by VARCHAR(255) NULL,
                KEY idx_sql_error_unviewed (viewed_at, triggered_at),
                KEY idx_sql_error_triggered (triggered_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        schema_invalidate_table('sql_error_logs');
    } catch (Throwable) {
        // Concurrent first-time create is safe to ignore.
    }
}

function sql_error_log_record(Throwable $e, ?string $handler = null): void
{
    static $logging = false;
    if ($logging) {
        return;
    }
    $logging = true;

    try {
        error_log('SQL error [' . sql_error_log_handler_name($handler) . ']: ' . $e->getMessage());

        $pdo = sql_error_log_new_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }

        sql_error_logs_ensure_schema($pdo);

        $sqlState = '';
        $driverCode = '';
        if ($e instanceof PDOException) {
            $info = $e->errorInfo ?? [];
            $sqlState = (string) ($info[0] ?? '');
            $driverCode = (string) ($info[1] ?? $e->getCode());
        }

        $stmt = $pdo->prepare(
            'INSERT INTO sql_error_logs (
                triggered_at, user_name, user_udc, handler, error_type, sql_state, driver_code, error_message, request_uri
            ) VALUES (
                :triggered_at, :user_name, :user_udc, :handler, :error_type, :sql_state, :driver_code, :error_message, :request_uri
            )'
        );
        $stmt->execute([
            ':triggered_at' => date('Y-m-d H:i:s'),
            ':user_name' => (string) ($_SESSION['logged_user_emp_name'] ?? ''),
            ':user_udc' => (string) ($_SESSION['logged_user_udc'] ?? ''),
            ':handler' => sql_error_log_handler_name($handler),
            ':error_type' => sql_error_log_classify($e),
            ':sql_state' => $sqlState,
            ':driver_code' => $driverCode,
            ':error_message' => $e->getMessage(),
            ':request_uri' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
        ]);
    } catch (Throwable $logError) {
        error_log('sql_error_log_record failed: ' . $logError->getMessage());
    } finally {
        $logging = false;
    }
}

function sql_error_logs_unread_count(?PDO $pdo = null): int
{
    try {
        $pdo = $pdo instanceof PDO ? $pdo : sql_error_log_new_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }
        sql_error_logs_ensure_schema($pdo);
        $count = $pdo->query('SELECT COUNT(*) FROM sql_error_logs WHERE viewed_at IS NULL')->fetchColumn();

        return (int) $count;
    } catch (Throwable) {
        return 0;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function sql_error_logs_fetch(?PDO $pdo, int $limit = 50, bool $unviewedOnly = false): array
{
    try {
        $pdo = $pdo instanceof PDO ? $pdo : sql_error_log_new_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        sql_error_logs_ensure_schema($pdo);
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT * FROM sql_error_logs';
        if ($unviewedOnly) {
            $sql .= ' WHERE viewed_at IS NULL';
        }
        $sql .= ' ORDER BY triggered_at DESC, id DESC LIMIT ' . $limit;
        $stmt = $pdo->query($sql);
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return is_array($rows) ? $rows : [];
    } catch (Throwable) {
        return [];
    }
}

function sql_error_logs_mark_viewed(?PDO $pdo, string $viewedBy): int
{
    try {
        $pdo = $pdo instanceof PDO ? $pdo : sql_error_log_new_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }
        sql_error_logs_ensure_schema($pdo);
        $stmt = $pdo->prepare(
            'UPDATE sql_error_logs
             SET viewed_at = :viewed_at, viewed_by = :viewed_by
             WHERE viewed_at IS NULL'
        );
        $stmt->execute([
            ':viewed_at' => date('Y-m-d H:i:s'),
            ':viewed_by' => $viewedBy,
        ]);

        return $stmt->rowCount();
    } catch (Throwable) {
        return 0;
    }
}

/**
 * @return never
 */
function handler_handle_sql_error(Throwable $e, string $redirectCode = 'encode'): void
{
    sql_error_log_record($e);
    if (function_exists('generateToken') && isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['token'] = generateToken();
    }
    if (!function_exists('get_redirect_url_by_code')) {
        require_once __DIR__ . '/../redirects/redirect_config.inc.php';
    }
    if (get_redirect_url_by_code($redirectCode) === null) {
        $redirectCode = 'voucher_redirect';
    }
    handler_redirect_with_notify(handler_user_sql_error_message(), $redirectCode, 'error', 6000);
}

/**
 * @return never
 */
function handler_sql_error_json(Throwable $e, array $extra = []): void
{
    sql_error_log_record($e);
    $payload = array_merge([
        'ok' => false,
        'error' => handler_user_sql_error_message(),
        'notify_type' => 'error',
    ], $extra);
    if (function_exists('handler_flush_json_response')) {
        handler_flush_json_response($payload, 500);
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function handler_sql_error_session(Throwable $e, string $sessionKey, string $redirectKey): void
{
    sql_error_log_record($e);
    $_SESSION[$sessionKey] = handler_user_sql_error_message();
    if (function_exists('generateToken')) {
        $_SESSION['token'] = generateToken();
    }
    if (function_exists('handler_set_flash_notify')) {
        handler_set_flash_notify(handler_user_sql_error_message(), 'error', 6000);
    }
    if (!function_exists('redirect_to')) {
        require_once __DIR__ . '/../redirects/redirect_config.inc.php';
    }
    redirect_to($redirectKey);
}

function handler_capture_sql_error(Throwable $e): void
{
    if (handler_is_sql_error($e)) {
        sql_error_log_record($e);
    }
}
