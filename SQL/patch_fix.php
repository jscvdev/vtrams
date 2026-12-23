<?php
/**
 * One-time maintenance patch:
 * 1) Backfill missing cashier "Processed by" rows in voucher_action_logs from
 *    voucher_archives, sync process_history on voucher_tracking, and compute
 *    total_processing_time from first receive at Planning/CDS through cashier Processed by.
 * 2) Insert missing "Received by" action logs (and process_history lines) after
 *    "Returned by" when the return target's next hop is Forwarded by (back to the
 *    returner or onward reroute) and there was no receive in between.
 * 3) Correct process_history office labels using user_group (actor's registered office).
 * 4) Normalize stored amounts that are whole numbers (e.g. 15000 → 15000.00) across
 *    voucher tables.
 * 5) Clear empty "Name:" / "Name: , Name:" remarks in voucher_action_logs and
 *    voucher tables (persist empty string), then rebuild remaining combined
 *    remarks from action logs that still have real text.
 * 6) Remove consecutive duplicate "Received by" lines (same person) in
 *    process_history and action logs, and drop orphan Received by lines after
 *    Processed/Paid/Archived (e.g. PN-26-06-0067 trailing Sol Opena receive).
 * 7) Rebuild voucher_action_logs.process_history per row so it stacks from the
 *    first action through that row's own action and action_by (PN-26-11-1982).
 *    voucher_tracking.process_history is set to that same full stack (the latest
 *    action-log row). Where a Returned by is followed by another Returned by
 *    from a different person, convert the second log to Received by that target
 *    and, when the voucher continues to someone else (return, return, received),
 *    insert Forwarded by the target before that next hop. Where a Received by
 *    is followed by another Received by from a different person with no forward
 *    between them (PN-26-11-1982), insert Forwarded by the first receiver.
 *
 * Usage (CLI):
 *   c:\xampp\php\php.exe SQL/patch_fix.php           # dry-run
 *   c:\xampp\php\php.exe SQL/patch_fix.php --apply   # commit
 *   c:\xampp\php\php.exe SQL/patch_fix.php --only=receive --apply
 *   c:\xampp\php\php.exe SQL/patch_fix.php --only=stack --apply
 *   c:\xampp\php\php.exe SQL/patch_fix.php --only=stack --pn=PN-26-11-1982 --apply
 *
 * Browser UI:
 *   http://localhost/vtrams/SQL/patch_fix_ui.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../protected/dbconnection.inc.php';
require_once __DIR__ . '/../protected/core/components/helpers/handler_transaction_helper.inc.php';
require_once __DIR__ . '/../protected/core/components/helpers/voucher_tracking_helper.inc.php';
require_once __DIR__ . '/../protected/core/components/helpers/amount_helper.inc.php';

if (!isset($pdo) || !($pdo instanceof PDO)) {
    die("Error: Database connection not available. Check protected/dbconnection.inc.php\n");
}

$isCli = PHP_SAPI === 'cli';
$embed = !$isCli && (string) ($_GET['embed'] ?? '') === '1';
$apply = $isCli
    ? in_array('--apply', $argv ?? [], true)
    : isset($_GET['apply']) && (string) $_GET['apply'] === '1';
$dryRun = $isCli
    ? in_array('--dry-run', $argv ?? [], true)
    : isset($_GET['dry_run']) && (string) $_GET['dry_run'] === '1';

$only = '';
if ($isCli) {
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with((string) $arg, '--only=')) {
            $only = strtolower(trim(substr((string) $arg, 7)));
            break;
        }
    }
} else {
    $only = strtolower(trim((string) ($_GET['only'] ?? '')));
}
if (!in_array($only, ['', 'all', 'processed', 'receive', 'dup_receive', 'offices', 'amounts', 'remarks', 'stack'], true)) {
    $only = '';
}

$onlyPn = '';
if ($isCli) {
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with((string) $arg, '--pn=')) {
            $onlyPn = trim(substr((string) $arg, 5));
            break;
        }
    }
} else {
    $onlyPn = trim((string) ($_GET['pn'] ?? ''));
}
if ($onlyPn !== '') {
    $GLOBALS['PATCH_FIX_ONLY_PN'] = $onlyPn;
}

if (!$isCli && !$embed && $_GET === []) {
    header('Location: patch_fix_ui.php');
    exit;
}

@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
set_time_limit(0);
ignore_user_abort(true);
if (!$isCli) {
    header('X-Accel-Buffering: no');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
}
while (ob_get_level() > 0) {
    ob_end_flush();
}

function out(string $message): void
{
    global $isCli, $embed;
    if (!empty($embed)) {
        echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . "\n";
    } else {
        echo $message . ($isCli ? "\n" : "<br>\n");
    }
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
}

function patch_should_run(string $phase): bool
{
    global $only;
    if ($only === '' || $only === 'all') {
        return true;
    }

    return $only === $phase;
}

/**
 * @return array<string, true>|null
 */
function patch_table_columns(PDO $pdo, string $table): ?array
{
    static $cache = [];
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
    } catch (PDOException) {
        $cache[$table] = null;

        return null;
    }

    $columns = [];
    if ($stmt) {
        while ($columnRow = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $field = trim((string) ($columnRow['Field'] ?? ''));
            if ($field !== '') {
                $columns[$field] = true;
            }
        }
    }
    $cache[$table] = $columns;

    return $columns;
}

/**
 * @template T
 * @param list<T> $items
 * @return list<list<T>>
 */
function patch_chunks(array $items, int $size = 300): array
{
    if ($items === []) {
        return [];
    }

    return array_chunk(array_values($items), max(1, $size));
}

function normalize_process_history(?string $value): string
{
    if ($value === null) {
        return '';
    }
    $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
    $value = preg_replace('/\\\\n/', "\n", $value) ?? $value;

    return trim($value);
}

/**
 * @return list<array{name: string, action: string, section: string, office: string}>
 */
function parse_history_lines(string $value): array
{
    if ($value === '') {
        return [];
    }

    $parsed = [];
    foreach (preg_split('/\n/', $value) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '|') === false) {
            continue;
        }

        $parts = preg_split('/\s*\|\s*/', $line, 4);
        if (!isset($parts[0], $parts[1], $parts[2], $parts[3])) {
            continue;
        }

        $parsed[] = [
            'name' => trim($parts[0]),
            'action' => trim($parts[1]),
            'section' => trim($parts[2]),
            'office' => trim($parts[3]),
        ];
    }

    return $parsed;
}

function is_processed_action(string $action): bool
{
    return (bool) preg_match('/^Processed\s+[Bb]y\s*:/', $action);
}

function history_contains_processed_for(string $history, string $actionBy): bool
{
    if ($history === '') {
        return false;
    }

    foreach (parse_history_lines($history) as $line) {
        if (!is_processed_action($line['action'])) {
            continue;
        }
        if (strcasecmp($line['name'], $actionBy) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve section/unit for the cashier who processed the voucher.
 *
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function resolve_action_from(array $lines, string $actionBy): string
{
    $fallback = 'CASHIER';

    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = $lines[$i];
        if (strcasecmp($line['name'], $actionBy) !== 0) {
            continue;
        }
        if (stripos($line['action'], 'Received by') !== false && $line['section'] !== '') {
            return $line['section'];
        }
    }

    foreach ($lines as $line) {
        if (strcasecmp($line['name'], $actionBy) === 0 && $line['section'] !== '') {
            return $line['section'];
        }
    }

    return $fallback;
}

function append_history_line(string $history, string $line): string
{
    $history = normalize_process_history($history);
    if ($history === '') {
        return $line;
    }

    return $history . "\n" . $line;
}

function build_history_line(string $name, string $action, string $section, string $office): string
{
    return implode(' | ', [$name, $action, $section, $office]);
}

/** @var list<string> */
const PROCESS_HISTORY_OFFICE_TABLES = [
    'vouchers',
    'voucher_incoming',
    'voucher_receiving',
    'voucher_sent',
    'voucher_archives',
    'voucher_temp',
    'voucher_tracking',
];

/**
 * @return array{updated_vouchers: int, updated_rows: int}
 */
function patch_history_update_tables(PDO $pdo, string $processingNo, string $history, bool $apply): int
{
    static $updateStmts = [];
    $updatedRows = 0;

    foreach (PROCESS_HISTORY_OFFICE_TABLES as $table) {
        $columns = patch_table_columns($pdo, $table);
        if ($columns === null || !isset($columns['processing_no'], $columns['process_history'])) {
            continue;
        }
        if (!isset($updateStmts[$table])) {
            $updateStmts[$table] = $pdo->prepare(
                "UPDATE `{$table}`
                 SET process_history = :history
                 WHERE processing_no = :processing_no
                   AND TRIM(COALESCE(process_history, '')) <> ''
                   AND process_history <> :history_where"
            );
        }
        if (!$apply) {
            $updatedRows++;
            continue;
        }
        $updateStmts[$table]->bindValue(':history', $history, PDO::PARAM_STR);
        $updateStmts[$table]->bindValue(':history_where', $history, PDO::PARAM_STR);
        $updateStmts[$table]->bindValue(':processing_no', $processingNo, PDO::PARAM_STR);
        $updateStmts[$table]->execute();
        $updatedRows += $updateStmts[$table]->rowCount();
    }

    return $updatedRows;
}

function fix_process_history_offices(PDO $pdo, bool $apply): array
{
    $updatedVouchers = 0;
    $updatedRows = 0;
    $columns = patch_table_columns($pdo, 'voucher_tracking');
    if ($columns === null || !isset($columns['processing_no'], $columns['process_history'])) {
        out('Skip voucher_tracking: missing process_history.');

        return [
            'updated_vouchers' => 0,
            'updated_rows' => 0,
        ];
    }

    $selectCols = ['processing_no', 'process_history'];
    if (isset($columns['voucher_type'])) {
        $selectCols[] = 'voucher_type';
    }
    $selectSql = 'SELECT ' . implode(', ', array_map(
        static fn (string $column): string => '`' . $column . '`',
        $selectCols
    )) . " FROM voucher_tracking WHERE TRIM(COALESCE(process_history, '')) <> ''";
    $rows = $pdo->query($selectSql)?->fetchAll(PDO::FETCH_ASSOC) ?? [];
    $total = count($rows);
    out("Scanning {$total} voucher_tracking row(s) for process_history office labels...");

    foreach ($rows as $index => $row) {
        $processingNo = trim((string) ($row['processing_no'] ?? ''));
        $history = normalize_process_history($row['process_history'] ?? null);
        if ($processingNo === '' || $history === '') {
            continue;
        }

        $enriched = voucher_tracking_enrich_process_history_for_return(
            $pdo,
            $history,
            trim((string) ($row['voucher_type'] ?? ''))
        );
        if ($enriched === $history) {
            continue;
        }

        if (($index + 1) % 50 === 0) {
            out('  ... scanned ' . ($index + 1) . "/{$total}");
        }
        $updatedVouchers++;
        $updatedRows += patch_history_update_tables($pdo, $processingNo, $enriched, $apply);
    }

    return [
        'updated_vouchers' => $updatedVouchers,
        'updated_rows' => $updatedRows,
    ];
}

/** @var array<string, list<string>> */
const AMOUNT_FIX_TABLES = [
    'vouchers' => ['amount'],
    'voucher_incoming' => ['amount', 'charged_amount'],
    'voucher_receiving' => ['amount', 'charged_amount'],
    'voucher_sent' => ['amount', 'charged_amount'],
    'voucher_archives' => ['amount', 'charged_amount'],
    'voucher_temp' => ['amount', 'charged_amount'],
    'voucher_tracking' => ['amount', 'charged_amount'],
    'voucher_action_logs' => ['amount'],
    'dv_entries' => ['amount'],
];

/**
 * @return array{updated_rows: int, updated_columns: int}
 */
function fix_whole_number_amounts(PDO $pdo, bool $apply): array
{
    $updatedRows = 0;
    $updatedColumns = 0;

    foreach (AMOUNT_FIX_TABLES as $table => $columns) {
        try {
            $pdo->query("SELECT 1 FROM `{$table}` LIMIT 1");
        } catch (PDOException) {
            out("Skip {$table}: table not found.");
            continue;
        }

        $existingColumns = [];
        $columnStmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        if ($columnStmt) {
            while ($columnRow = $columnStmt->fetch(PDO::FETCH_ASSOC)) {
                $field = trim((string) ($columnRow['Field'] ?? ''));
                if ($field !== '') {
                    $existingColumns[$field] = true;
                }
            }
        }

        $amountColumns = array_values(array_filter(
            $columns,
            static fn (string $column): bool => isset($existingColumns[$column])
        ));
        if ($amountColumns === []) {
            out("Skip {$table}: no amount column(s).");
            continue;
        }

        $idCol = isset($existingColumns['id']) ? 'id' : null;
        $hasProcessingNo = isset($existingColumns['processing_no']);
        $selectCols = array_values(array_unique(array_filter(array_merge(
            $idCol !== null ? [$idCol] : [],
            $hasProcessingNo ? ['processing_no'] : [],
            $amountColumns
        ))));

        $selectSql = 'SELECT ' . implode(', ', array_map(
            static fn (string $column): string => '`' . $column . '`',
            $selectCols
        )) . " FROM `{$table}`";
        $rows = $pdo->query($selectSql)?->fetchAll(PDO::FETCH_ASSOC) ?? [];

        out('Scanning ' . count($rows) . " row(s) in {$table} for whole-number amount(s)...");

        foreach ($rows as $row) {
            $rowUpdates = [];
            foreach ($amountColumns as $column) {
                $current = $row[$column] ?? null;
                if (!amount_stored_value_needs_two_decimals($current)) {
                    continue;
                }

                $fixed = ensure_amount_two_decimals($current);
                if ($fixed === trim(amount_pdo_value_to_string($current))) {
                    continue;
                }

                $rowUpdates[$column] = $fixed;
            }

            if ($rowUpdates === []) {
                continue;
            }

            $label = $hasProcessingNo
                ? trim((string) ($row['processing_no'] ?? ''))
                : ($idCol !== null ? (string) ($row[$idCol] ?? '') : $table);
            if ($label === '') {
                $label = $idCol !== null ? (string) ($row[$idCol] ?? 'unknown') : 'unknown';
            }

            foreach ($rowUpdates as $column => $fixed) {
                $current = trim(amount_pdo_value_to_string($row[$column] ?? ''));
                out("  {$table} {$label}: {$column} {$current} → {$fixed}");
                if ($apply) {
                    if ($idCol !== null) {
                        $updateStmt = $pdo->prepare("UPDATE `{$table}` SET `{$column}` = :amount WHERE `{$idCol}` = :id");
                        $updateStmt->bindValue(':amount', $fixed, PDO::PARAM_STR);
                        $updateStmt->bindValue(':id', $row[$idCol], PDO::PARAM_STR);
                        $updateStmt->execute();
                    } elseif ($hasProcessingNo) {
                        $updateStmt = $pdo->prepare("UPDATE `{$table}` SET `{$column}` = :amount WHERE `processing_no` = :processing_no");
                        $updateStmt->bindValue(':amount', $fixed, PDO::PARAM_STR);
                        $updateStmt->bindValue(':processing_no', $row['processing_no'], PDO::PARAM_STR);
                        $updateStmt->execute();
                    }
                }
                $updatedColumns++;
            }

            $updatedRows++;
        }
    }

    return [
        'updated_rows' => $updatedRows,
        'updated_columns' => $updatedColumns,
    ];
}

/** @var list<string> */
const REMARKS_SYNC_TABLES = [
    'voucher_tracking',
    'voucher_archives',
    'voucher_incoming',
    'voucher_receiving',
    'voucher_sent',
    'voucher_temp',
];

/** @var list<string> */
const EMPTY_REMARKS_STRIP_TABLES = [
    'voucher_action_logs',
    'voucher_tracking',
    'voucher_archives',
    'voucher_incoming',
    'voucher_receiving',
    'voucher_sent',
    'voucher_temp',
    'vouchers',
    'document_tracking',
];

/**
 * @return list<string>
 */
function patch_discover_remark_tables(PDO $pdo): array
{
    $tables = $pdo->query('SHOW TABLES')?->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $found = [];
    foreach ($tables as $table) {
        $table = (string) $table;
        $columns = patch_table_columns($pdo, $table);
        if ($columns === null) {
            continue;
        }
        if (isset($columns['remarks']) || isset($columns['sender_remarks'])) {
            $found[] = $table;
        }
    }

    return $found !== [] ? $found : EMPTY_REMARKS_STRIP_TABLES;
}

function patch_remarks_empty_segment_sql(string $column): string
{
    $quoted = '`' . $column . '`';

    return "TRIM(COALESCE({$quoted}, '')) <> ''"
        . " AND TRIM(COALESCE({$quoted}, '')) <> 'N/A'"
        . " AND {$quoted} LIKE '%:%'";
}

function patch_remarks_name_only_sql(string $column): string
{
    $quoted = '`' . $column . '`';

    return "TRIM(COALESCE({$quoted}, '')) <> ''"
        . " AND TRIM(COALESCE({$quoted}, '')) <> 'N/A'"
        . " AND TRIM({$quoted}) REGEXP '^([^,:]+:[[:space:]]*,[[:space:]]*)*[^,:]+:[[:space:]]*$'";
}

/**
 * Remove "Name:" / "Name: , Name:" combined-remark segments with no text.
 *
 * @return array{updated_vouchers: int, updated_rows: int}
 */
function fix_empty_combined_remark_segments(PDO $pdo, bool $apply): array
{
    $updatedVouchers = 0;
    $updatedRows = 0;
    $touchedProcessingNos = [];
    $tables = patch_discover_remark_tables($pdo);

    foreach ($tables as $table) {
        $columns = patch_table_columns($pdo, $table);
        if ($columns === null) {
            out("Skip {$table}: table not found.");
            continue;
        }

        $remarkColumns = [];
        foreach (['remarks', 'sender_remarks'] as $column) {
            if (isset($columns[$column])) {
                $remarkColumns[] = $column;
            }
        }
        if ($remarkColumns === []) {
            out("Skip {$table}: no remarks column(s).");
            continue;
        }

        foreach ($remarkColumns as $column) {
            $clearSql = "UPDATE `{$table}` SET `{$column}` = '' WHERE " . patch_remarks_name_only_sql($column);
            try {
                if ($apply) {
                    $cleared = $pdo->exec($clearSql);
                    $cleared = is_int($cleared) ? $cleared : 0;
                } else {
                    $countSql = "SELECT COUNT(*) FROM `{$table}` WHERE " . patch_remarks_name_only_sql($column);
                    $cleared = (int) ($pdo->query($countSql)?->fetchColumn() ?: 0);
                }
            } catch (PDOException) {
                $cleared = 0;
            }
            if ($cleared > 0) {
                out("  {$table}.{$column}: cleared {$cleared} name-only empty remark row(s)");
                $updatedRows += $cleared;
            }
        }

        $idCol = isset($columns['id']) ? 'id' : null;
        $hasProcessingNo = isset($columns['processing_no']);
        $selectCols = array_values(array_unique(array_filter(array_merge(
            $idCol !== null ? [$idCol] : [],
            $hasProcessingNo ? ['processing_no'] : [],
            $remarkColumns
        ))));

        $whereParts = [];
        foreach ($remarkColumns as $column) {
            $whereParts[] = patch_remarks_empty_segment_sql($column);
        }

        $selectSql = 'SELECT ' . implode(', ', array_map(
            static fn (string $column): string => '`' . $column . '`',
            $selectCols
        )) . " FROM `{$table}` WHERE " . implode(' OR ', $whereParts);

        try {
            $rows = $pdo->query($selectSql)?->fetchAll(PDO::FETCH_ASSOC) ?? [];
        } catch (PDOException) {
            $fallbackParts = [];
            foreach ($remarkColumns as $column) {
                $fallbackParts[] = patch_remarks_empty_segment_sql($column);
            }
            $fallbackSql = 'SELECT ' . implode(', ', array_map(
                static fn (string $column): string => '`' . $column . '`',
                $selectCols
            )) . " FROM `{$table}` WHERE " . implode(' OR ', $fallbackParts);
            $rows = $pdo->query($fallbackSql)?->fetchAll(PDO::FETCH_ASSOC) ?? [];
        }

        out('Scanning ' . count($rows) . " candidate row(s) in {$table} for empty combined remarks...");
        $exampleCount = 0;

        foreach ($rows as $row) {
            $rowUpdates = [];
            foreach ($remarkColumns as $column) {
                $current = trim((string) ($row[$column] ?? ''));
                if ($current === '' || strcasecmp($current, 'N/A') === 0) {
                    continue;
                }

                $stripped = voucher_tracking_strip_empty_combined_remark_segments($current);
                if ($stripped === $current) {
                    continue;
                }

                $rowUpdates[$column] = $stripped; // empty string clears Name-only concatenations
            }

            if ($rowUpdates === []) {
                continue;
            }

            $processingNo = $hasProcessingNo ? trim((string) ($row['processing_no'] ?? '')) : '';
            $label = $processingNo !== ''
                ? $processingNo
                : ($idCol !== null ? (string) ($row[$idCol] ?? '') : $table);
            if ($label === '') {
                $label = 'unknown';
            }

            foreach ($rowUpdates as $column => $stripped) {
                $preview = $stripped === '' ? '(empty)' : $stripped;
                if ($exampleCount < 20) {
                    out("  {$table} {$label}: {$column} stripped empty remark(s) → {$preview}");
                    $exampleCount++;
                }
                if ($apply) {
                    if ($idCol !== null) {
                        $updateStmt = $pdo->prepare("UPDATE `{$table}` SET `{$column}` = :remarks WHERE `{$idCol}` = :id");
                        $updateStmt->bindValue(':remarks', $stripped, PDO::PARAM_STR);
                        $updateStmt->bindValue(':id', $row[$idCol], PDO::PARAM_STR);
                        $updateStmt->execute();
                    } elseif ($hasProcessingNo) {
                        $updateStmt = $pdo->prepare("UPDATE `{$table}` SET `{$column}` = :remarks WHERE `processing_no` = :processing_no");
                        $updateStmt->bindValue(':remarks', $stripped, PDO::PARAM_STR);
                        $updateStmt->bindValue(':processing_no', $row['processing_no'], PDO::PARAM_STR);
                        $updateStmt->execute();
                    }
                }
            }

            if ($processingNo !== '' && !isset($touchedProcessingNos[$processingNo])) {
                $touchedProcessingNos[$processingNo] = true;
                $updatedVouchers++;
            }
            $updatedRows++;
        }

        if ($updatedRows > 0 && $exampleCount >= 20) {
            out("  ... additional {$table} empty-remark row(s) omitted from log.");
        }
    }

    return [
        'updated_vouchers' => $updatedVouchers,
        'updated_rows' => $updatedRows,
    ];
}

/**
 * @return array{updated_vouchers: int, updated_rows: int}
 */
function fix_combined_remarks_from_action_logs(PDO $pdo, bool $apply): array
{
    $updatedVouchers = 0;
    $updatedRows = 0;

    $processingNos = $pdo->query(
        "SELECT DISTINCT processing_no
         FROM voucher_action_logs
         WHERE TRIM(COALESCE(processing_no, '')) <> ''"
    )?->fetchAll(PDO::FETCH_COLUMN) ?? [];

    out('Scanning ' . count($processingNos) . ' processing_no(s) with action logs for combined remarks...');

    $logsByPn = voucher_tracking_fetch_action_logs_grouped($pdo, array_map(
        static fn($pn): string => trim((string) $pn),
        $processingNos
    ));

    foreach ($processingNos as $processingNo) {
        $processingNo = trim((string) $processingNo);
        if ($processingNo === '') {
            continue;
        }

        $logs = $logsByPn[$processingNo] ?? [];
        if ($logs === []) {
            continue;
        }

        $cleanedLogs = [];
        foreach ($logs as $log) {
            $rawLogRemarks = trim((string) ($log['remarks'] ?? ''));
            $log['remarks'] = voucher_tracking_strip_empty_combined_remark_segments($rawLogRemarks);
            $cleanedLogs[] = $log;
        }
        $logs = $cleanedLogs;

        $targetRemarks = voucher_tracking_build_combined_remarks_from_action_logs($logs);
        $targetRemarks = voucher_tracking_strip_empty_combined_remark_segments($targetRemarks);
        if ($targetRemarks === '') {
            continue;
        }

        $voucherUpdated = false;
        static $remarkUpdateStmts = [];
        foreach (REMARKS_SYNC_TABLES as $table) {
            $columns = patch_table_columns($pdo, $table);
            if ($columns === null) {
                continue;
            }
            if (!isset($columns['processing_no'], $columns['remarks'])) {
                continue;
            }
            if (!isset($remarkUpdateStmts[$table])) {
                $remarkUpdateStmts[$table] = $pdo->prepare(
                    "UPDATE `{$table}`
                     SET remarks = :target_remarks_set
                     WHERE processing_no = :processing_no
                       AND TRIM(COALESCE(remarks, '')) <> :target_remarks_where"
                );
            }

            if ($apply) {
                $remarkUpdateStmts[$table]->bindValue(':target_remarks_set', $targetRemarks, PDO::PARAM_STR);
                $remarkUpdateStmts[$table]->bindValue(':target_remarks_where', $targetRemarks, PDO::PARAM_STR);
                $remarkUpdateStmts[$table]->bindValue(':processing_no', $processingNo, PDO::PARAM_STR);
                $remarkUpdateStmts[$table]->execute();
                $rowCount = $remarkUpdateStmts[$table]->rowCount();
            } else {
                $rowCount = 1;
            }
            if ($rowCount < 1) {
                continue;
            }

            if (!$voucherUpdated) {
                $voucherUpdated = true;
                $updatedVouchers++;
            }
            $updatedRows += $rowCount;
        }
    }

    return [
        'updated_vouchers' => $updatedVouchers,
        'updated_rows' => $updatedRows,
    ];
}

function patch_action_kind(string $action): string
{
    $lower = strtolower(trim($action));
    if (str_contains($lower, 'retracted')) {
        return 'retract';
    }

    return voucher_tracking_action_kind($action);
}

function patch_is_returned_action(string $action): bool
{
    return patch_action_kind($action) === 'return';
}

function patch_names_match(string $left, string $right): bool
{
    return $left !== '' && $right !== '' && strcasecmp($left, $right) === 0;
}

function patch_receive_datetime(string $returnAt, string $nextAt): string
{
    $returnTs = strtotime($returnAt);
    if ($returnTs === false) {
        return $returnAt !== '' ? $returnAt : date('Y-m-d H:i:s');
    }

    $nextTs = strtotime($nextAt);
    if ($nextTs !== false && $nextTs > $returnTs + 1) {
        return date('Y-m-d H:i:s', $returnTs + 1);
    }

    return date('Y-m-d H:i:s', $returnTs);
}

/**
 * Return → Forwarded by the return target (back to the returner or onward reroute),
 * with no receive in between.
 *
 * @param list<array<string, mixed>> $logs
 * @return array{index: int, log: array<string, mixed>}|null
 */
function patch_next_return_reply(array $logs, int $returnIndex): ?array
{
    $returner = trim((string) ($logs[$returnIndex]['action_by'] ?? ''));
    for ($j = $returnIndex + 1, $count = count($logs); $j < $count; $j++) {
        $kind = patch_action_kind((string) ($logs[$j]['action'] ?? ''));
        if ($kind === 'other') {
            continue;
        }
        if ($kind !== 'forward') {
            return null;
        }

        $actor = trim((string) ($logs[$j]['action_by'] ?? ''));
        if ($actor === '' || patch_names_match($actor, $returner)) {
            return null;
        }

        return [
            'index' => $j,
            'log' => $logs[$j],
        ];
    }

    return null;
}

/**
 * Return → Return by a different person (used Return to send it back instead of Receive + Forward).
 *
 * @param list<array<string, mixed>> $logs
 * @return array{index: int, log: array<string, mixed>}|null
 */
function patch_next_mistaken_return_reply(array $logs, int $returnIndex): ?array
{
    $returner = trim((string) ($logs[$returnIndex]['action_by'] ?? ''));
    for ($j = $returnIndex + 1, $count = count($logs); $j < $count; $j++) {
        $kind = patch_action_kind((string) ($logs[$j]['action'] ?? ''));
        if ($kind === 'other') {
            continue;
        }
        if ($kind !== 'return') {
            return null;
        }

        $actor = trim((string) ($logs[$j]['action_by'] ?? ''));
        if ($actor === '' || patch_names_match($actor, $returner)) {
            return null;
        }

        return [
            'index' => $j,
            'log' => $logs[$j],
        ];
    }

    return null;
}

function patch_forward_log_exists(
    array $logs,
    int $fromIndex,
    int $untilIndex,
    string $actor
): bool {
    for ($j = $fromIndex + 1; $j < $untilIndex; $j++) {
        if (patch_action_kind((string) ($logs[$j]['action'] ?? '')) !== 'forward') {
            continue;
        }
        if (patch_names_match(trim((string) ($logs[$j]['action_by'] ?? '')), $actor)) {
            return true;
        }
    }

    return false;
}

function patch_forward_datetime(string $receiveAt, string $nextAt): string
{
    $receiveTs = strtotime($receiveAt);
    if ($receiveTs === false) {
        return $receiveAt !== '' ? $receiveAt : date('Y-m-d H:i:s');
    }

    $nextTs = strtotime($nextAt);
    if ($nextTs !== false && $nextTs > $receiveTs + 1) {
        return date('Y-m-d H:i:s', $receiveTs + 1);
    }

    return date('Y-m-d H:i:s', $receiveTs);
}

function patch_history_convert_nth_actor_return_to_receive_forward(
    string $history,
    string $actor,
    int $occurrence,
    string $receiveLine,
    string $forwardLine
): string {
    $rawLines = preg_split('/\n/', normalize_process_history($history)) ?: [];
    $seen = 0;
    $out = [];
    $converted = false;

    foreach ($rawLines as $index => $raw) {
        if ($converted) {
            $out[] = $raw;
            continue;
        }

        $line = trim($raw);
        if ($line === '' || strpos($line, '|') === false) {
            $out[] = $raw;
            continue;
        }

        $parts = preg_split('/\s*\|\s*/', $line, 4);
        $name = trim((string) ($parts[0] ?? ''));
        $action = trim((string) ($parts[1] ?? ''));
        if (!preg_match('/returned\s+by/i', $action) || !patch_names_match($name, $actor)) {
            $out[] = $raw;
            continue;
        }
        if ($seen !== $occurrence) {
            $seen++;
            $out[] = $raw;
            continue;
        }
        $seen++;
        $converted = true;

        $nextRaw = '';
        for ($k = $index + 1, $total = count($rawLines); $k < $total; $k++) {
            $candidate = trim((string) $rawLines[$k]);
            if ($candidate !== '') {
                $nextRaw = $candidate;
                break;
            }
        }
        $nextName = '';
        $nextAction = '';
        if ($nextRaw !== '' && strpos($nextRaw, '|') !== false) {
            $nextParts = preg_split('/\s*\|\s*/', $nextRaw, 4);
            $nextName = trim((string) ($nextParts[0] ?? ''));
            $nextAction = trim((string) ($nextParts[1] ?? ''));
        }
        $alreadyForward = preg_match('/forwarded\s+by/i', $nextAction) && patch_names_match($nextName, $actor);

        $out[] = $receiveLine;
        if (!$alreadyForward && $forwardLine !== '') {
            $out[] = $forwardLine;
        }
    }

    return trim(implode("\n", $out));
}

function patch_receive_log_exists(
    array $logs,
    int $returnIndex,
    int $nextIndex,
    string $recipient
): bool {
    for ($j = $returnIndex + 1; $j < $nextIndex; $j++) {
        if (patch_action_kind((string) ($logs[$j]['action'] ?? '')) !== 'receive') {
            continue;
        }
        if (patch_names_match(trim((string) ($logs[$j]['action_by'] ?? '')), $recipient)) {
            return true;
        }
    }

    return false;
}

function patch_history_insert_receive_after_nth_return(
    string $history,
    string $returnedBy,
    string $recipient,
    string $receiveLine,
    int $occurrence
): string {
    $rawLines = preg_split('/\n/', normalize_process_history($history)) ?: [];
    $seen = 0;
    $out = [];
    $inserted = false;

    foreach ($rawLines as $index => $raw) {
        $out[] = $raw;
        if ($inserted) {
            continue;
        }

        $line = trim($raw);
        if ($line === '' || strpos($line, '|') === false) {
            continue;
        }

        $parts = preg_split('/\s*\|\s*/', $line, 4);
        if (!isset($parts[0], $parts[1])) {
            continue;
        }

        $name = trim((string) $parts[0]);
        $action = trim((string) $parts[1]);
        if (!preg_match('/returned\s+by/i', $action) || !patch_names_match($name, $returnedBy)) {
            continue;
        }
        if ($seen !== $occurrence) {
            $seen++;
            continue;
        }
        $seen++;

        $nextRaw = '';
        for ($k = $index + 1, $total = count($rawLines); $k < $total; $k++) {
            $candidate = trim((string) $rawLines[$k]);
            if ($candidate !== '') {
                $nextRaw = $candidate;
                break;
            }
        }
        if ($nextRaw !== '' && strpos($nextRaw, '|') !== false) {
            $nextParts = preg_split('/\s*\|\s*/', $nextRaw, 4);
            $nextName = trim((string) ($nextParts[0] ?? ''));
            $nextAction = trim((string) ($nextParts[1] ?? ''));
            if (preg_match('/received\s+by/i', $nextAction) && patch_names_match($nextName, $recipient)) {
                $inserted = true;
                continue;
            }
        }

        $out[] = $receiveLine;
        $inserted = true;
    }

    if (!$inserted && $receiveLine !== '') {
        $out[] = $receiveLine;
    }

    return trim(implode("\n", $out));
}

/**
 * @return array{inserted_logs: int, converted_returns: int, inserted_forwards: int, updated_vouchers: int, updated_rows: int}
 */
function fix_missing_receive_after_return(PDO $pdo, bool $apply): array
{
    $insertedLogs = 0;
    $convertedReturns = 0;
    $insertedForwards = 0;
    $updatedVouchers = 0;
    $updatedRows = 0;

    $processingNos = $pdo->query(
        "SELECT DISTINCT processing_no
         FROM voucher_action_logs
         WHERE TRIM(COALESCE(processing_no, '')) <> ''
           AND action LIKE 'Returned%'"
    )?->fetchAll(PDO::FETCH_COLUMN) ?? [];

    $processingNos = array_values(array_filter(array_map(
        static fn($pn): string => trim((string) $pn),
        $processingNos
    )));
    $totalPn = count($processingNos);
    out("Scanning {$totalPn} processing_no(s) with Returned by logs...");
    if ($processingNos === []) {
        return [
            'inserted_logs' => 0,
            'converted_returns' => 0,
            'inserted_forwards' => 0,
            'updated_vouchers' => 0,
            'updated_rows' => 0,
        ];
    }

    $logColumns = patch_table_columns($pdo, 'voucher_action_logs') ?? [];
    $logSelectCols = [
        'id', 'processing_no', 'action', 'action_by', 'action_from', 'datetime_action',
        'office_from', 'office_to', 'ors_no', 'ada_check_no', 'dv_no', 'payee', 'address',
        'tin_employee_no', 'particulars', 'amount', 'voucher_type', 'voucher_date',
        'encoded_by', 'remarks', 'coa_options', 'coa_category', 'coa_subsection',
    ];
    $logSelectCols = array_values(array_filter(
        $logSelectCols,
        static fn(string $col): bool => isset($logColumns[$col])
    ));
    if ($logSelectCols === []) {
        $logSelectSql = '*';
    } else {
        $logSelectSql = implode(', ', array_map(
            static fn(string $col): string => '`' . $col . '`',
            $logSelectCols
        ));
    }

    $logsByPn = [];
    $trackingHistory = [];
    foreach (patch_chunks($processingNos, 250) as $chunkIndex => $chunk) {
        out('  loading logs chunk ' . ($chunkIndex + 1) . ' (' . count($chunk) . ' processing_no)...');
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $logStmt = $pdo->prepare(
            "SELECT {$logSelectSql}
             FROM voucher_action_logs
             WHERE processing_no IN ({$placeholders})
             ORDER BY processing_no ASC, datetime_action ASC, id ASC"
        );
        foreach ($chunk as $index => $processingNoBind) {
            $logStmt->bindValue($index + 1, $processingNoBind, PDO::PARAM_STR);
        }
        $logStmt->execute();
        while ($row = $logStmt->fetch(PDO::FETCH_ASSOC)) {
            $pn = trim((string) ($row['processing_no'] ?? ''));
            if ($pn === '') {
                continue;
            }
            $logsByPn[$pn][] = $row;
        }

        $histStmt = $pdo->prepare(
            "SELECT processing_no, process_history
             FROM voucher_tracking
             WHERE processing_no IN ({$placeholders})"
        );
        foreach ($chunk as $index => $processingNoBind) {
            $histStmt->bindValue($index + 1, $processingNoBind, PDO::PARAM_STR);
        }
        $histStmt->execute();
        while ($row = $histStmt->fetch(PDO::FETCH_ASSOC)) {
            $pn = trim((string) ($row['processing_no'] ?? ''));
            if ($pn !== '') {
                $trackingHistory[$pn] = normalize_process_history((string) ($row['process_history'] ?? ''));
            }
        }
    }

    $insertStmt = $pdo->prepare("
        INSERT INTO voucher_action_logs (
            processing_no,
            ors_no,
            ada_check_no,
            dv_no,
            payee,
            address,
            tin_employee_no,
            particulars,
            amount,
            voucher_type,
            voucher_date,
            remarks,
            encoded_by,
            action,
            action_by,
            action_from,
            datetime_action,
            office_from,
            office_to,
            coa_options,
            coa_category,
            coa_subsection
        ) VALUES (
            :processing_no,
            :ors_no,
            :ada_check_no,
            :dv_no,
            :payee,
            :address,
            :tin_employee_no,
            :particulars,
            :amount,
            :voucher_type,
            :voucher_date,
            :remarks,
            :encoded_by,
            :action,
            :action_by,
            :action_from,
            :datetime_action,
            :office_from,
            :office_to,
            :coa_options,
            :coa_category,
            :coa_subsection
        )
    ");
    $officeCache = [];
    foreach ($processingNos as $pnIndex => $processingNo) {
        $processingNo = trim((string) $processingNo);
        if ($processingNo === '') {
            continue;
        }

        $logs = $logsByPn[$processingNo] ?? [];
        if ($logs === []) {
            continue;
        }

        $returnOccurrenceByName = [];
        $historyChanged = false;
        $voucherLogged = false;

        if (($pnIndex + 1) % 100 === 0) {
            out('  ... scanned ' . ($pnIndex + 1) . "/{$totalPn}");
        }

        $history = $trackingHistory[$processingNo] ?? '';

        foreach ($logs as $returnIndex => $returnLog) {
            if (!patch_is_returned_action((string) ($returnLog['action'] ?? ''))) {
                continue;
            }

            $returner = trim((string) ($returnLog['action_by'] ?? ''));
            if ($returner === '') {
                continue;
            }

            $occurrence = $returnOccurrenceByName[$returner] ?? 0;
            $returnOccurrenceByName[$returner] = $occurrence + 1;

            $reply = patch_next_return_reply($logs, (int) $returnIndex);
            if ($reply === null) {
                continue;
            }

            $nextLog = $reply['log'];
            $recipient = trim((string) ($nextLog['action_by'] ?? ''));
            if ($recipient === '') {
                continue;
            }

            $needsLog = !patch_receive_log_exists($logs, (int) $returnIndex, (int) $reply['index'], $recipient);
            $actionFrom = trim((string) ($nextLog['action_from'] ?? ''));
            if ($actionFrom === '') {
                $actionFrom = trim((string) ($returnLog['action_from'] ?? ''));
            }
            $officeFrom = trim((string) ($nextLog['office_from'] ?? ''));
            $officeTo = trim((string) ($nextLog['office_to'] ?? ''));
            $officeKey = strtolower($recipient) . '|' . $officeFrom . '|' . $officeTo;
            if (!isset($officeCache[$officeKey])) {
                $officeCache[$officeKey] = voucher_tracking_resolve_office_for_history(
                    $pdo,
                    $recipient,
                    $officeFrom !== '' ? $officeFrom : trim((string) ($returnLog['office_to'] ?? '')),
                    $officeTo
                );
            }
            $historyOffice = $officeCache[$officeKey];
            $receiveAction = 'Received by: ' . $recipient;
            $receiveLine = build_history_line(
                $recipient,
                $receiveAction,
                $actionFrom !== '' ? $actionFrom : 'TBD',
                $historyOffice !== '' ? $historyOffice : ($officeTo !== '' ? $officeTo : $officeFrom)
            );
            $newHistory = patch_history_insert_receive_after_nth_return(
                $history,
                $returner,
                $recipient,
                $receiveLine,
                $occurrence
            );
            $needsHistory = $newHistory !== $history;

            if (!$needsLog && !$needsHistory) {
                continue;
            }

            $receiveAt = patch_receive_datetime(
                (string) ($returnLog['datetime_action'] ?? ''),
                (string) ($nextLog['datetime_action'] ?? '')
            );

            if (!$voucherLogged) {
                $voucherLogged = true;
                $updatedVouchers++;
            }

            if ($needsLog) {
                out("  {$processingNo}: insert Received by {$recipient} after Returned by {$returner}");
                if ($apply) {
                    $source = $nextLog;
                    $insertStmt->execute([
                        ':processing_no' => $processingNo,
                        ':ors_no' => (string) ($source['ors_no'] ?? $returnLog['ors_no'] ?? 'TBD'),
                        ':ada_check_no' => (string) ($source['ada_check_no'] ?? $returnLog['ada_check_no'] ?? 'TBD'),
                        ':dv_no' => (string) ($source['dv_no'] ?? $returnLog['dv_no'] ?? 'TBD'),
                        ':payee' => (string) ($source['payee'] ?? $returnLog['payee'] ?? ''),
                        ':address' => (string) ($source['address'] ?? $returnLog['address'] ?? ''),
                        ':tin_employee_no' => (string) ($source['tin_employee_no'] ?? $returnLog['tin_employee_no'] ?? ''),
                        ':particulars' => (string) ($source['particulars'] ?? $returnLog['particulars'] ?? ''),
                        ':amount' => ensure_amount_two_decimals((string) ($source['amount'] ?? $returnLog['amount'] ?? '0')),
                        ':voucher_type' => (string) ($source['voucher_type'] ?? $returnLog['voucher_type'] ?? ''),
                        ':voucher_date' => (string) ($source['voucher_date'] ?? $returnLog['voucher_date'] ?? ''),
                        ':remarks' => '',
                        ':encoded_by' => (string) ($source['encoded_by'] ?? $returnLog['encoded_by'] ?? ''),
                        ':action' => $receiveAction,
                        ':action_by' => $recipient,
                        ':action_from' => $actionFrom,
                        ':datetime_action' => $receiveAt,
                        ':office_from' => $officeFrom !== '' ? $officeFrom : (string) ($returnLog['office_to'] ?? ''),
                        ':office_to' => $officeTo !== '' ? $officeTo : $officeFrom,
                        ':coa_options' => $source['coa_options'] ?? $returnLog['coa_options'] ?? null,
                        ':coa_category' => $source['coa_category'] ?? $returnLog['coa_category'] ?? null,
                        ':coa_subsection' => $source['coa_subsection'] ?? $returnLog['coa_subsection'] ?? null,
                    ]);
                }
                $insertedLogs++;
            }

            if ($needsHistory) {
                out("  {$processingNo}: insert Received by line in process_history after Returned by {$returner}");
                $history = $newHistory;
                $historyChanged = true;
            }
        }

        if (!$historyChanged || $history === '') {
            continue;
        }

        $updatedRows += patch_history_update_tables($pdo, $processingNo, $history, $apply);
    }

    return [
        'inserted_logs' => $insertedLogs,
        'converted_returns' => $convertedReturns,
        'inserted_forwards' => $insertedForwards,
        'updated_vouchers' => $updatedVouchers,
        'updated_rows' => $updatedRows,
    ];
}

function patch_history_strip_duplicate_receives(string $history): string
{
    $rawLines = preg_split('/\n/', normalize_process_history($history)) ?: [];
    $out = [];
    $lastReceiveName = '';

    foreach ($rawLines as $raw) {
        $line = trim($raw);
        if ($line === '') {
            continue;
        }
        if (strpos($line, '|') === false) {
            $out[] = $raw;
            $lastReceiveName = '';
            continue;
        }

        $parts = preg_split('/\s*\|\s*/', $line, 4);
        $name = trim((string) ($parts[0] ?? ''));
        $action = trim((string) ($parts[1] ?? ''));
        $kind = patch_action_kind($action);

        if ($kind === 'receive') {
            if ($lastReceiveName !== '' && patch_names_match($lastReceiveName, $name)) {
                continue;
            }
            $lastReceiveName = $name;
            $out[] = $raw;
            continue;
        }

        $lastReceiveName = '';
        $out[] = $raw;
    }

    $trimmed = $out;
    while ($trimmed !== []) {
        $last = trim((string) $trimmed[count($trimmed) - 1]);
        if ($last === '' || strpos($last, '|') === false) {
            break;
        }
        $parts = preg_split('/\s*\|\s*/', $last, 4);
        $kind = patch_action_kind(trim((string) ($parts[1] ?? '')));
        $hasEarlierTerminal = false;
        foreach ($trimmed as $candidate) {
            $cand = trim((string) $candidate);
            if ($cand === '' || strpos($cand, '|') === false) {
                continue;
            }
            $candParts = preg_split('/\s*\|\s*/', $cand, 4);
            $candKind = patch_action_kind(trim((string) ($candParts[1] ?? '')));
            $candAction = trim((string) ($candParts[1] ?? ''));
            if ($candKind === 'archive' || preg_match('/\bpaid\b/i', $candAction)) {
                $hasEarlierTerminal = true;
                break;
            }
        }
        if ($kind === 'receive' && $hasEarlierTerminal) {
            array_pop($trimmed);
            continue;
        }
        break;
    }

    return trim(implode("\n", $trimmed));
}

/**
 * @param list<array<string, mixed>> $logs
 */
function patch_build_history_from_logs(PDO $pdo, array $logs): string
{
    $out = [];
    $lastReceiveName = '';

    foreach ($logs as $log) {
        $name = trim((string) ($log['action_by'] ?? ''));
        $action = trim((string) ($log['action'] ?? ''));
        if ($name === '' || $action === '') {
            continue;
        }

        $kind = patch_action_kind($action);
        if ($kind === 'receive' && $lastReceiveName !== '' && patch_names_match($lastReceiveName, $name)) {
            continue;
        }
        $lastReceiveName = $kind === 'receive' ? $name : '';

        $section = trim((string) ($log['action_from'] ?? ''));
        $officeFrom = trim((string) ($log['office_from'] ?? ''));
        $officeTo = trim((string) ($log['office_to'] ?? ''));
        $office = $officeTo !== '' ? $officeTo : $officeFrom;

        $out[] = build_history_line(
            $name,
            $action,
            $section !== '' ? $section : 'TBD',
            $office !== '' ? $office : 'TBD'
        );
    }

    return trim(implode("\n", $out));
}

/**
 * @param list<array<string, mixed>> $logs
 * @return list<int>
 */
function patch_count_history_receives(string $history): int
{
    $count = 0;
    foreach (preg_split('/\n/', normalize_process_history($history)) ?: [] as $raw) {
        $line = trim($raw);
        if ($line === '' || strpos($line, '|') === false) {
            continue;
        }
        $parts = preg_split('/\s*\|\s*/', $line, 4);
        if (patch_action_kind(trim((string) ($parts[1] ?? ''))) === 'receive') {
            $count++;
        }
    }

    return $count;
}

/**
 * @param list<array<string, mixed>> $logs
 */
function patch_count_log_receives(array $logs): int
{
    $count = 0;
    $lastReceiveName = '';
    foreach ($logs as $log) {
        $kind = patch_action_kind((string) ($log['action'] ?? ''));
        if ($kind === 'other') {
            continue;
        }
        if ($kind !== 'receive') {
            $lastReceiveName = '';
            continue;
        }
        $actor = trim((string) ($log['action_by'] ?? ''));
        if ($actor !== '' && $lastReceiveName !== '' && patch_names_match($lastReceiveName, $actor)) {
            continue;
        }
        $lastReceiveName = $actor;
        $count++;
    }

    return $count;
}

function patch_duplicate_consecutive_receive_log_ids(array $logs): array
{
    $deleteIds = [];
    $lastReceiveName = '';
    foreach ($logs as $log) {
        $kind = patch_action_kind((string) ($log['action'] ?? ''));
        if ($kind === 'other') {
            continue;
        }
        if ($kind !== 'receive') {
            $lastReceiveName = '';
            continue;
        }

        $actor = trim((string) ($log['action_by'] ?? ''));
        $id = (int) ($log['id'] ?? 0);
        if ($actor !== '' && $lastReceiveName !== '' && patch_names_match($lastReceiveName, $actor) && $id > 0) {
            $deleteIds[] = $id;
            continue;
        }
        $lastReceiveName = $actor;
    }

    return $deleteIds;
}

/**
 * @return array{deleted_logs: int, updated_vouchers: int, updated_rows: int}
 */
function fix_duplicate_consecutive_receives(PDO $pdo, bool $apply): array
{
    $deletedLogs = 0;
    $updatedVouchers = 0;
    $updatedRows = 0;

    $fromLogs = $pdo->query(
        "SELECT DISTINCT processing_no
         FROM voucher_action_logs
         WHERE TRIM(COALESCE(processing_no, '')) <> ''
           AND action LIKE 'Received%'"
    )?->fetchAll(PDO::FETCH_COLUMN) ?? [];
    $fromHistory = $pdo->query(
        "SELECT DISTINCT processing_no
         FROM voucher_tracking
         WHERE TRIM(COALESCE(processing_no, '')) <> ''
           AND process_history LIKE '%Received by%'"
    )?->fetchAll(PDO::FETCH_COLUMN) ?? [];

    $processingNos = [];
    foreach (array_merge($fromLogs, $fromHistory) as $pn) {
        $pn = trim((string) $pn);
        if ($pn !== '') {
            $processingNos[$pn] = $pn;
        }
    }
    $processingNos = array_values($processingNos);
    if (!empty($GLOBALS['PATCH_FIX_ONLY_PN'])) {
        $onlyPn = trim((string) $GLOBALS['PATCH_FIX_ONLY_PN']);
        $processingNos = $onlyPn !== '' ? [$onlyPn] : [];
    }
    $totalPn = count($processingNos);
    out("Scanning {$totalPn} processing_no(s) for duplicate consecutive Received by...");
    if ($processingNos === []) {
        return [
            'deleted_logs' => 0,
            'updated_vouchers' => 0,
            'updated_rows' => 0,
        ];
    }

    try {
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 180');
    } catch (Throwable $e) {
        // ignore
    }

    $deleteStmt = $pdo->prepare('DELETE FROM voucher_action_logs WHERE id = :id');
    $logsByPn = [];
    $trackingHistory = [];
    foreach (patch_chunks($processingNos, 250) as $chunkIndex => $chunk) {
        out('  loading chunk ' . ($chunkIndex + 1) . ' (' . count($chunk) . ' processing_no)...');
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $logStmt = $pdo->prepare(
            "SELECT id, processing_no, action, action_by, action_from, datetime_action, office_from, office_to
             FROM voucher_action_logs
             WHERE processing_no IN ({$placeholders})
             ORDER BY processing_no ASC, datetime_action ASC, id ASC"
        );
        foreach ($chunk as $index => $processingNoBind) {
            $logStmt->bindValue($index + 1, $processingNoBind, PDO::PARAM_STR);
        }
        $logStmt->execute();
        while ($row = $logStmt->fetch(PDO::FETCH_ASSOC)) {
            $pn = trim((string) ($row['processing_no'] ?? ''));
            if ($pn !== '') {
                $logsByPn[$pn][] = $row;
            }
        }

        $histStmt = $pdo->prepare(
            "SELECT processing_no, process_history
             FROM voucher_tracking
             WHERE processing_no IN ({$placeholders})"
        );
        foreach ($chunk as $index => $processingNoBind) {
            $histStmt->bindValue($index + 1, $processingNoBind, PDO::PARAM_STR);
        }
        $histStmt->execute();
        while ($row = $histStmt->fetch(PDO::FETCH_ASSOC)) {
            $pn = trim((string) ($row['processing_no'] ?? ''));
            if ($pn !== '') {
                $trackingHistory[$pn] = normalize_process_history((string) ($row['process_history'] ?? ''));
            }
        }
    }

    foreach ($processingNos as $pnIndex => $processingNo) {
        if (($pnIndex + 1) % 200 === 0) {
            out('  ... scanned ' . ($pnIndex + 1) . "/{$totalPn}");
        }

        $logs = $logsByPn[$processingNo] ?? [];
        $deleteIds = patch_duplicate_consecutive_receive_log_ids($logs);
        $history = $trackingHistory[$processingNo] ?? '';
        $stripped = patch_history_strip_duplicate_receives($history);
        $logReceiveCount = patch_count_log_receives($logs);
        $histReceiveCount = patch_count_history_receives($history);
        $newHistory = $history;
        $needsHistory = false;
        if ($histReceiveCount < $logReceiveCount) {
            $rebuilt = patch_build_history_from_logs($pdo, $logs);
            $newHistory = patch_history_strip_duplicate_receives($rebuilt !== '' ? $rebuilt : $history);
            $needsHistory = $newHistory !== $history;
        } elseif ($stripped !== $history) {
            $newHistory = $stripped;
            $needsHistory = true;
        }

        if ($deleteIds === [] && !$needsHistory) {
            continue;
        }

        $updatedVouchers++;
        foreach ($deleteIds as $id) {
            out("  {$processingNo}: delete duplicate consecutive Received by log id {$id}");
            if ($apply) {
                $deleteStmt->bindValue(':id', $id, PDO::PARAM_INT);
                $deleteStmt->execute();
            }
            $deletedLogs++;
        }
        if ($needsHistory) {
            $reason = $histReceiveCount < $logReceiveCount
                ? 'rebuild process_history from action logs (missing Received by lines)'
                : 'strip duplicate/orphan Received by lines from process_history';
            out("  {$processingNo}: {$reason}");
            $updatedRows += patch_history_update_tables($pdo, $processingNo, $newHistory, $apply);
        }
    }

    return [
        'deleted_logs' => $deletedLogs,
        'updated_vouchers' => $updatedVouchers,
        'updated_rows' => $updatedRows,
    ];
}

function patch_history_identity(string $name, string $action): string
{
    return strtolower(trim($name)) . "\n" . strtolower(trim($action));
}

/**
 * Prefer a history that starts at the first action log, then the longest one.
 *
 * @param list<array<string, mixed>> $logs
 */
function patch_best_history_source(array $logs, string $trackingHistory): string
{
    $firstName = trim((string) ($logs[0]['action_by'] ?? ''));
    $firstAction = trim((string) ($logs[0]['action'] ?? ''));
    $candidates = [];
    $trackingHistory = normalize_process_history($trackingHistory);
    if ($trackingHistory !== '') {
        $candidates[] = $trackingHistory;
    }
    foreach ($logs as $log) {
        $history = normalize_process_history((string) ($log['process_history'] ?? ''));
        if ($history !== '') {
            $candidates[] = $history;
        }
    }

    $best = '';
    $bestScore = -1;
    foreach ($candidates as $history) {
        $lines = parse_history_lines($history);
        if ($lines === []) {
            continue;
        }
        $startsAtFirst = patch_names_match($lines[0]['name'], $firstName)
            && strcasecmp($lines[0]['action'], $firstAction) === 0;
        $score = count($lines) + ($startsAtFirst ? 100000 : 0);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $history;
        }
    }

    return $best;
}

/**
 * @return array<string, list<string>>
 */
function patch_history_line_pool(string $history): array
{
    $pool = [];
    foreach (parse_history_lines($history) as $line) {
        if ($line['name'] === '' || $line['action'] === '') {
            continue;
        }
        $pool[patch_history_identity($line['name'], $line['action'])][] = build_history_line(
            $line['name'],
            $line['action'],
            $line['section'] !== '' ? $line['section'] : 'TBD',
            $line['office'] !== '' ? $line['office'] : 'TBD'
        );
    }

    return $pool;
}

/**
 * @param array<string, array{0: string, 1: string}> $cache
 */
function patch_synthesize_history_line(PDO $pdo, array $log, array &$cache): string
{
    $name = trim((string) ($log['action_by'] ?? ''));
    $action = trim((string) ($log['action'] ?? ''));
    $actionFrom = trim((string) ($log['action_from'] ?? ''));
    $officeFrom = trim((string) ($log['office_from'] ?? ''));
    $officeTo = trim((string) ($log['office_to'] ?? ''));
    $cacheKey = strtolower($name) . '|' . $actionFrom . '|' . $officeFrom . '|' . $officeTo;
    if (!isset($cache[$cacheKey])) {
        $section = voucher_tracking_resolve_action_from_for_history($pdo, $name, $actionFrom);
        $office = voucher_tracking_resolve_office_for_history($pdo, $name, $officeFrom, $officeTo);
        $cache[$cacheKey] = [
            $section !== '' ? $section : ($actionFrom !== '' ? $actionFrom : 'TBD'),
            $office !== '' ? $office : ($officeTo !== '' ? $officeTo : ($officeFrom !== '' ? $officeFrom : 'TBD')),
        ];
    }

    return build_history_line($name, $action, $cache[$cacheKey][0], $cache[$cacheKey][1]);
}

/**
 * Return followed by Return from the target: that second action is a receive,
 * plus a forward when another person acts next (return, return, received).
 *
 * @param list<array<string, mixed>> $logs
 * @return array{converted: int, forwards: int}
 */
function patch_repair_return_then_return(
    PDO $pdo,
    string $processingNo,
    array &$logs,
    bool $apply,
    PDOStatement $updateActionStmt,
    PDOStatement $insertStmt
): array {
    $converted = 0;
    $forwards = 0;
    $index = 0;

    while ($index < count($logs)) {
        if (!patch_is_returned_action((string) ($logs[$index]['action'] ?? ''))) {
            $index++;
            continue;
        }

        $mistaken = patch_next_mistaken_return_reply($logs, $index);
        if ($mistaken === null) {
            $index++;
            continue;
        }

        $targetIndex = (int) $mistaken['index'];
        $actor = trim((string) ($logs[$targetIndex]['action_by'] ?? ''));
        if ($actor === '') {
            $index++;
            continue;
        }

        $receiveAction = 'Received by: ' . $actor;
        $logId = (int) ($logs[$targetIndex]['id'] ?? 0);
        out("  {$processingNo}: convert Returned by {$actor} → Received by {$actor}");
        if ($apply && $logId > 0) {
            $updateActionStmt->bindValue(':action', $receiveAction, PDO::PARAM_STR);
            $updateActionStmt->bindValue(':id', $logId, PDO::PARAM_INT);
            $updateActionStmt->execute();
        }
        $logs[$targetIndex]['action'] = $receiveAction;
        $converted++;

        $nextIndex = null;
        for ($cursor = $targetIndex + 1, $logCount = count($logs); $cursor < $logCount; $cursor++) {
            if (patch_action_kind((string) ($logs[$cursor]['action'] ?? '')) === 'other') {
                continue;
            }
            $nextIndex = $cursor;
            break;
        }

        $needsForward = false;
        if ($nextIndex !== null) {
            $nextActor = trim((string) ($logs[$nextIndex]['action_by'] ?? ''));
            $nextKind = patch_action_kind((string) ($logs[$nextIndex]['action'] ?? ''));
            $alreadyForward = $nextKind === 'forward' && patch_names_match($nextActor, $actor);
            if (!$alreadyForward && $nextActor !== '' && !patch_names_match($nextActor, $actor)) {
                $needsForward = !patch_forward_log_exists($logs, $targetIndex, $nextIndex, $actor);
            }
        }

        if ($needsForward && $nextIndex !== null) {
            $officeTo = trim((string) ($logs[$nextIndex]['office_from'] ?? ''));
            if ($officeTo === '') {
                $officeTo = trim((string) ($logs[$targetIndex]['office_to'] ?? ''));
            }
            patch_queue_forward_log(
                $pdo,
                $processingNo,
                $logs,
                $targetIndex,
                $targetIndex + 1,
                (string) ($logs[$nextIndex]['datetime_action'] ?? ''),
                $officeTo,
                $apply,
                $insertStmt
            );
            $forwards++;
        }

        $index = $targetIndex + 1;
    }

    return [
        'converted' => $converted,
        'forwards' => $forwards,
    ];
}

/**
 * Insert Forwarded by the receiver immediately before the next person's receive.
 *
 * @param list<array<string, mixed>> $logs
 */
function patch_queue_forward_log(
    PDO $pdo,
    string $processingNo,
    array &$logs,
    int $sourceIndex,
    int $insertAt,
    string $nextAt,
    string $officeTo,
    bool $apply,
    PDOStatement $insertStmt
): void {
    $actor = trim((string) ($logs[$sourceIndex]['action_by'] ?? ''));
    $forwardAction = 'Forwarded by: ' . $actor;
    $prevAt = (string) ($logs[max(0, $insertAt - 1)]['datetime_action'] ?? $logs[$sourceIndex]['datetime_action'] ?? '');
    $forwardAt = patch_forward_datetime($prevAt, $nextAt);
    $newLog = $logs[$sourceIndex];
    $newLog['id'] = 0;
    $newLog['action'] = $forwardAction;
    $newLog['datetime_action'] = $forwardAt;
    $newLog['office_to'] = $officeTo;
    $newLog['process_history'] = '';
    $newLog['remarks'] = '';
    out("  {$processingNo}: insert Forwarded by {$actor} after Received by {$actor}");
    if ($apply) {
        $insertStmt->execute([
            ':processing_no' => $processingNo,
            ':ors_no' => (string) ($newLog['ors_no'] ?? 'TBD'),
            ':ada_check_no' => (string) ($newLog['ada_check_no'] ?? 'TBD'),
            ':dv_no' => (string) ($newLog['dv_no'] ?? 'TBD'),
            ':payee' => (string) ($newLog['payee'] ?? ''),
            ':address' => (string) ($newLog['address'] ?? ''),
            ':tin_employee_no' => (string) ($newLog['tin_employee_no'] ?? ''),
            ':particulars' => (string) ($newLog['particulars'] ?? ''),
            ':amount' => ensure_amount_two_decimals((string) ($newLog['amount'] ?? '0')),
            ':voucher_type' => (string) ($newLog['voucher_type'] ?? ''),
            ':voucher_date' => (string) ($newLog['voucher_date'] ?? ''),
            ':remarks' => '',
            ':encoded_by' => (string) ($newLog['encoded_by'] ?? ''),
            ':action' => $forwardAction,
            ':action_by' => $actor,
            ':action_from' => (string) ($newLog['action_from'] ?? ''),
            ':datetime_action' => $forwardAt,
            ':office_from' => (string) ($newLog['office_from'] ?? ''),
            ':office_to' => $officeTo,
            ':coa_options' => $newLog['coa_options'] ?? null,
            ':coa_category' => $newLog['coa_category'] ?? null,
            ':coa_subsection' => $newLog['coa_subsection'] ?? null,
        ]);
        $newLog['id'] = (int) $pdo->lastInsertId();
    }
    array_splice($logs, $insertAt, 0, [$newLog]);
}

/**
 * Received by one person, then Received by someone else, with no Forwarded by
 * the first receiver in between.
 *
 * @param list<array<string, mixed>> $logs
 */
function patch_repair_receive_then_receive(
    PDO $pdo,
    string $processingNo,
    array &$logs,
    bool $apply,
    PDOStatement $insertStmt
): int {
    $forwards = 0;
    $index = 0;

    while ($index < count($logs)) {
        if (patch_action_kind((string) ($logs[$index]['action'] ?? '')) !== 'receive') {
            $index++;
            continue;
        }

        $actor = trim((string) ($logs[$index]['action_by'] ?? ''));
        if ($actor === '') {
            $index++;
            continue;
        }

        $nextIndex = null;
        for ($cursor = $index + 1, $logCount = count($logs); $cursor < $logCount; $cursor++) {
            if (patch_action_kind((string) ($logs[$cursor]['action'] ?? '')) === 'other') {
                continue;
            }
            $nextIndex = $cursor;
            break;
        }
        if ($nextIndex === null) {
            break;
        }

        $nextActor = trim((string) ($logs[$nextIndex]['action_by'] ?? ''));
        $nextKind = patch_action_kind((string) ($logs[$nextIndex]['action'] ?? ''));
        if (
            $nextKind !== 'receive'
            || $nextActor === ''
            || patch_names_match($nextActor, $actor)
            || patch_forward_log_exists($logs, $index, $nextIndex, $actor)
        ) {
            $index++;
            continue;
        }

        $officeTo = trim((string) ($logs[$nextIndex]['office_from'] ?? ''));
        if ($officeTo === '') {
            $officeTo = trim((string) ($logs[$index]['office_to'] ?? ''));
        }
        patch_queue_forward_log(
            $pdo,
            $processingNo,
            $logs,
            $index,
            $nextIndex,
            (string) ($logs[$nextIndex]['datetime_action'] ?? ''),
            $officeTo,
            $apply,
            $insertStmt
        );
        $forwards++;
        $index = $nextIndex + 1;
    }

    return $forwards;
}

/**
 * Each action-log row keeps process_history stacked through its own action.
 * voucher_tracking.process_history is written to the same text as the latest
 * action-log row. Vouchers whose logs are entirely blank are left alone unless
 * a return-then-return or receive-then-receive repair changed their actions.
 *
 * @return array{vouchers: int, history_rows: int, converted_returns: int, inserted_forwards: int, tracking_rows: int}
 */
function fix_action_log_history_stack(PDO $pdo, bool $apply): array
{
    $vouchers = 0;
    $historyRows = 0;
    $convertedReturns = 0;
    $insertedForwards = 0;
    $trackingRows = 0;

    if (!empty($GLOBALS['PATCH_FIX_ONLY_PN'])) {
        $onlyPn = trim((string) $GLOBALS['PATCH_FIX_ONLY_PN']);
        $processingNos = $onlyPn !== '' ? [$onlyPn] : [];
    } else {
        $processingNos = $pdo->query(
            "SELECT DISTINCT processing_no
             FROM voucher_action_logs
             WHERE TRIM(COALESCE(processing_no, '')) <> ''
               AND (
                    TRIM(COALESCE(process_history, '')) <> ''
                    OR action LIKE 'Returned%'
               )"
        )?->fetchAll(PDO::FETCH_COLUMN) ?? [];
        $processingNos = array_values(array_unique(array_filter(array_map(
            static fn ($pn): string => trim((string) $pn),
            $processingNos
        ))));
    }

    $totalPn = count($processingNos);
    out("Scanning {$totalPn} processing_no(s) for per-row process_history stacks and return-then-return logs...");
    if ($processingNos === []) {
        return [
            'vouchers' => 0,
            'history_rows' => 0,
            'converted_returns' => 0,
            'inserted_forwards' => 0,
            'tracking_rows' => 0,
        ];
    }

    $logColumns = patch_table_columns($pdo, 'voucher_action_logs') ?? [];
    $logSelectCols = [
        'id', 'processing_no', 'action', 'action_by', 'action_from', 'datetime_action',
        'office_from', 'office_to', 'process_history', 'ors_no', 'ada_check_no', 'dv_no',
        'payee', 'address', 'tin_employee_no', 'particulars', 'amount', 'voucher_type',
        'voucher_date', 'encoded_by', 'remarks', 'coa_options', 'coa_category', 'coa_subsection',
    ];
    $logSelectCols = array_values(array_filter(
        $logSelectCols,
        static fn (string $col): bool => isset($logColumns[$col])
    ));
    $logSelectSql = $logSelectCols === []
        ? '*'
        : implode(', ', array_map(static fn (string $col): string => '`' . $col . '`', $logSelectCols));

    $updateHistoryStmt = $pdo->prepare(
        'UPDATE voucher_action_logs SET process_history = :process_history WHERE id = :id'
    );
    $updateActionStmt = $pdo->prepare(
        'UPDATE voucher_action_logs SET action = :action WHERE id = :id'
    );
    $updateTrackingStmt = $pdo->prepare(
        'UPDATE voucher_tracking
         SET process_history = :process_history
         WHERE processing_no = :processing_no
           AND COALESCE(process_history, \'\') <> :process_history_where'
    );
    $insertStmt = $pdo->prepare("
        INSERT INTO voucher_action_logs (
            processing_no, ors_no, ada_check_no, dv_no, payee, address, tin_employee_no,
            particulars, amount, voucher_type, voucher_date, remarks, encoded_by, action,
            action_by, action_from, datetime_action, office_from, office_to, coa_options,
            coa_category, coa_subsection
        ) VALUES (
            :processing_no, :ors_no, :ada_check_no, :dv_no, :payee, :address, :tin_employee_no,
            :particulars, :amount, :voucher_type, :voucher_date, :remarks, :encoded_by, :action,
            :action_by, :action_from, :datetime_action, :office_from, :office_to, :coa_options,
            :coa_category, :coa_subsection
        )
    ");

    $labelCache = [];
    foreach (patch_chunks($processingNos, 200) as $chunkIndex => $chunk) {
        out('  loading chunk ' . ($chunkIndex + 1) . ' (' . count($chunk) . ' processing_no)...');
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $logsByPn = [];
        $trackingHistory = [];

        $logStmt = $pdo->prepare(
            "SELECT {$logSelectSql}
             FROM voucher_action_logs
             WHERE processing_no IN ({$placeholders})
             ORDER BY processing_no ASC, datetime_action ASC, id ASC"
        );
        foreach ($chunk as $bindIndex => $processingNoBind) {
            $logStmt->bindValue($bindIndex + 1, $processingNoBind, PDO::PARAM_STR);
        }
        $logStmt->execute();
        while ($row = $logStmt->fetch(PDO::FETCH_ASSOC)) {
            $pn = trim((string) ($row['processing_no'] ?? ''));
            if ($pn !== '') {
                $logsByPn[$pn][] = $row;
            }
        }

        $histStmt = $pdo->prepare(
            "SELECT processing_no, process_history
             FROM voucher_tracking
             WHERE processing_no IN ({$placeholders})"
        );
        foreach ($chunk as $bindIndex => $processingNoBind) {
            $histStmt->bindValue($bindIndex + 1, $processingNoBind, PDO::PARAM_STR);
        }
        $histStmt->execute();
        while ($row = $histStmt->fetch(PDO::FETCH_ASSOC)) {
            $pn = trim((string) ($row['processing_no'] ?? ''));
            if ($pn !== '') {
                $trackingHistory[$pn] = normalize_process_history((string) ($row['process_history'] ?? ''));
            }
        }

        foreach ($chunk as $processingNo) {
            $logs = $logsByPn[$processingNo] ?? [];
            if ($logs === []) {
                continue;
            }

            $anyHistory = false;
            foreach ($logs as $log) {
                if (normalize_process_history((string) ($log['process_history'] ?? '')) !== '') {
                    $anyHistory = true;
                    break;
                }
            }

            $repair = patch_repair_return_then_return(
                $pdo,
                $processingNo,
                $logs,
                $apply,
                $updateActionStmt,
                $insertStmt
            );
            $receiveForwards = patch_repair_receive_then_receive(
                $pdo,
                $processingNo,
                $logs,
                $apply,
                $insertStmt
            );
            $convertedReturns += $repair['converted'];
            $insertedForwards += $repair['forwards'] + $receiveForwards;
            if (!$anyHistory && $repair['converted'] === 0 && $repair['forwards'] === 0 && $receiveForwards === 0) {
                continue;
            }

            $pool = patch_history_line_pool(patch_best_history_source(
                $logs,
                $trackingHistory[$processingNo] ?? ''
            ));
            $prefixLines = [];
            $rowUpdates = [];

            foreach ($logs as $log) {
                $name = trim((string) ($log['action_by'] ?? ''));
                $action = trim((string) ($log['action'] ?? ''));
                if ($name === '' || $action === '') {
                    continue;
                }

                $identity = patch_history_identity($name, $action);
                if (!empty($pool[$identity])) {
                    $line = array_shift($pool[$identity]);
                } else {
                    $line = patch_synthesize_history_line($pdo, $log, $labelCache);
                }
                $prefixLines[] = $line;
                $expected = trim(implode("\n", $prefixLines));
                $stored = normalize_process_history((string) ($log['process_history'] ?? ''));
                if ($stored === $expected) {
                    continue;
                }

                $rowUpdates[] = [
                    'id' => (int) ($log['id'] ?? 0),
                    'history' => $expected,
                    'action' => $action,
                ];
            }

            $fullHistory = trim(implode("\n", $prefixLines));
            $trackingNow = $trackingHistory[$processingNo] ?? '';
            $trackingChanged = $fullHistory !== '' && $trackingNow !== $fullHistory;

            if ($rowUpdates === [] && !$trackingChanged && $repair['converted'] === 0 && $repair['forwards'] === 0 && $receiveForwards === 0) {
                continue;
            }

            $vouchers++;
            if ($rowUpdates !== []) {
                out('  ' . $processingNo . ': restack ' . count($rowUpdates) . ' action-log process_history row(s) through each row\'s action');
            }
            foreach ($rowUpdates as $rowUpdate) {
                if ($apply && $rowUpdate['id'] > 0) {
                    $updateHistoryStmt->bindValue(':process_history', $rowUpdate['history'], PDO::PARAM_STR);
                    $updateHistoryStmt->bindValue(':id', $rowUpdate['id'], PDO::PARAM_INT);
                    $updateHistoryStmt->execute();
                }
                $historyRows++;
            }

            if ($trackingChanged) {
                out("  {$processingNo}: set voucher_tracking.process_history to the latest action-log stack");
                if (!empty($GLOBALS['PATCH_FIX_ONLY_PN'])) {
                    out($fullHistory);
                }
                $trackingWasEmpty = ($trackingHistory[$processingNo] ?? '') === '';
                if ($apply) {
                    $updateTrackingStmt->bindValue(':process_history', $fullHistory, PDO::PARAM_STR);
                    $updateTrackingStmt->bindValue(':process_history_where', $fullHistory, PDO::PARAM_STR);
                    $updateTrackingStmt->bindValue(':processing_no', $processingNo, PDO::PARAM_STR);
                    $updateTrackingStmt->execute();
                    if ($trackingWasEmpty) {
                        $trackingRows += $updateTrackingStmt->rowCount();
                    }
                } elseif ($trackingWasEmpty) {
                    $trackingRows++;
                }
                $trackingRows += patch_history_update_tables($pdo, $processingNo, $fullHistory, $apply);
            }
        }
    }

    return [
        'vouchers' => $vouchers,
        'history_rows' => $historyRows,
        'converted_returns' => $convertedReturns,
        'inserted_forwards' => $insertedForwards,
        'tracking_rows' => $trackingRows,
    ];
}

function processed_log_exists(PDO $pdo, string $processingNo, string $actionBy): bool
{
    $stmt = $pdo->prepare("
        SELECT 1
        FROM voucher_action_logs
        WHERE processing_no = :processing_no
          AND action_by = :action_by
          AND action LIKE 'Processed%'
        LIMIT 1
    ");
    $stmt->bindValue(':processing_no', $processingNo, PDO::PARAM_STR);
    $stmt->bindValue(':action_by', $actionBy, PDO::PARAM_STR);
    $stmt->execute();

    return (bool) $stmt->fetchColumn();
}

if (!empty($GLOBALS['PATCH_FIX_LIBRARY'])) {
    return;
}

if (!$isCli) {
    if (!empty($embed)) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Accel-Buffering: no');
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
            html,body{margin:0;background:#020617;color:#ffffff;font:12px/1.5 ui-monospace,Consolas,monospace;padding:14px;white-space:pre-wrap;color-scheme:dark;}
        </style></head><body>';
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<pre style="font-family:monospace">';
    }
}

out('Maintenance patch: Processed by logs + missing receive-after-return logs + per-row process_history stacks + process_history offices + amount decimals + combined remarks');
out('Mode: ' . ($apply ? 'APPLY (updates will be saved)' : 'DRY-RUN (preview only; pass --apply or ?apply=1 to commit)'));
if ($only !== '' && $only !== 'all') {
    out('Only: ' . $only);
}
out(str_repeat('-', 72));

$insertedLogs = 0;
$updatedTracking = 0;
$updatedArchives = 0;
$updatedProcessingTime = 0;
$skipped = 0;
$amountRowsFixed = 0;
$amountColumnsFixed = 0;
$historyOfficeVouchersFixed = 0;
$historyOfficeRowsFixed = 0;
$remarksVouchersFixed = 0;
$remarksRowsFixed = 0;
$receiveLogsInserted = 0;
$receiveConvertedReturns = 0;
$receiveInsertedForwards = 0;
$receiveHistoryVouchersFixed = 0;
$receiveHistoryRowsFixed = 0;
$dupReceiveLogsDeleted = 0;
$dupReceiveHistoryVouchersFixed = 0;
$dupReceiveHistoryRowsFixed = 0;
$stackVouchersFixed = 0;
$stackHistoryRowsFixed = 0;
$stackConvertedReturns = 0;
$stackInsertedForwards = 0;
$stackTrackingRowsFixed = 0;

try {
    $archives = [];
    $processedLogKeys = [];
    if (patch_should_run('processed')) {
        $archiveStmt = $pdo->query("
            SELECT
                processing_no,
                ors_no,
                ada_check_no,
                dv_no,
                payee,
                address,
                tin_employee_no,
                particulars,
                amount,
                voucher_type,
                voucher_date,
                encoded_by,
                office_from,
                office_to,
                remarks,
                datetime_encoded,
                datetime_action,
                action,
                action_by,
                process_history,
                coa_options,
                coa_category,
                coa_subsection
            FROM voucher_archives
            WHERE action LIKE 'Processed%'
            ORDER BY processing_no ASC
        ");
        $archives = $archiveStmt ? $archiveStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        out('Scanning ' . count($archives) . ' archive(s) with Processed action...');

        $processedLogStmt = $pdo->query(
            "SELECT processing_no, action_by
             FROM voucher_action_logs
             WHERE action LIKE 'Processed%'"
        );
        if ($processedLogStmt) {
            while ($processedLogRow = $processedLogStmt->fetch(PDO::FETCH_ASSOC)) {
                $key = strtolower(trim((string) ($processedLogRow['processing_no'] ?? '')) . '|' . trim((string) ($processedLogRow['action_by'] ?? '')));
                if ($key !== '|') {
                    $processedLogKeys[$key] = true;
                }
            }
        }
    }

    $insertStmt = $pdo->prepare("
        INSERT INTO voucher_action_logs (
            processing_no,
            ors_no,
            ada_check_no,
            dv_no,
            payee,
            address,
            tin_employee_no,
            particulars,
            amount,
            voucher_type,
            voucher_date,
            remarks,
            process_history,
            encoded_by,
            action,
            action_by,
            action_from,
            datetime_action,
            office_from,
            office_to,
            coa_options,
            coa_category,
            coa_subsection
        ) VALUES (
            :processing_no,
            :ors_no,
            :ada_check_no,
            :dv_no,
            :payee,
            :address,
            :tin_employee_no,
            :particulars,
            :amount,
            :voucher_type,
            :voucher_date,
            :remarks,
            :process_history,
            :encoded_by,
            :action,
            :action_by,
            :action_from,
            :datetime_action,
            :office_from,
            :office_to,
            :coa_options,
            :coa_category,
            :coa_subsection
        )
    ");

    $trackingStmt = $pdo->prepare("
        UPDATE voucher_tracking
        SET process_history = :process_history,
            total_processing_time = :total_processing_time
        WHERE processing_no = :processing_no
    ");

    $trackingCheck = $pdo->prepare("
        SELECT process_history, datetime_encoded, total_processing_time
        FROM voucher_tracking
        WHERE processing_no = :processing_no
        LIMIT 1
    ");

    $archiveHistoryStmt = $pdo->prepare("
        UPDATE voucher_archives
        SET process_history = :process_history
        WHERE processing_no = :processing_no
    ");

    $work = function (PDO $pdo) use (
        &$insertedLogs,
        &$updatedTracking,
        &$updatedArchives,
        &$updatedProcessingTime,
        &$skipped,
        &$amountRowsFixed,
        &$amountColumnsFixed,
        &$historyOfficeVouchersFixed,
        &$historyOfficeRowsFixed,
        &$remarksVouchersFixed,
        &$remarksRowsFixed,
        &$receiveLogsInserted,
        &$receiveConvertedReturns,
        &$receiveInsertedForwards,
        &$receiveHistoryVouchersFixed,
        &$receiveHistoryRowsFixed,
        &$dupReceiveLogsDeleted,
        &$dupReceiveHistoryVouchersFixed,
        &$dupReceiveHistoryRowsFixed,
        &$stackVouchersFixed,
        &$stackHistoryRowsFixed,
        &$stackConvertedReturns,
        &$stackInsertedForwards,
        &$stackTrackingRowsFixed,
        $archives,
        $insertStmt,
        $trackingStmt,
        $archiveHistoryStmt,
        $trackingCheck,
        $apply,
        $processedLogKeys
    ) {
    if (patch_should_run('processed')) {
    out('Phase 1: missing Processed by action logs');
    foreach ($archives as $archive) {
        $processingNo = trim((string) ($archive['processing_no'] ?? ''));
        $action = trim((string) ($archive['action'] ?? ''));
        $actionBy = trim((string) ($archive['action_by'] ?? ''));
        $officeFrom = trim((string) ($archive['office_from'] ?? ''));

        if ($processingNo === '' || $actionBy === '' || !is_processed_action($action)) {
            $skipped++;
            continue;
        }

        $baseHistory = normalize_process_history($archive['process_history'] ?? null);
        $historyLines = parse_history_lines($baseHistory);
        $actionFrom = resolve_action_from($historyLines, $actionBy);
        $historyOffice = voucher_tracking_resolve_office_for_history(
            $pdo,
            $actionBy,
            $officeFrom,
            trim((string) ($archive['office_to'] ?? ''))
        );
        $processedLine = build_history_line($actionBy, $action, $actionFrom, $historyOffice);

        $targetHistory = history_contains_processed_for($baseHistory, $actionBy)
            ? $baseHistory
            : append_history_line($baseHistory, $processedLine);

        $processedAt = trim((string) ($archive['datetime_action'] ?? ''));
        $encodedAt = trim((string) ($archive['datetime_encoded'] ?? ''));

        $needsLog = !isset($processedLogKeys[strtolower($processingNo . '|' . $actionBy)]);
        $needsArchiveHistory = $targetHistory !== $baseHistory;
        $needsTrackingHistory = false;
        $needsProcessingTime = false;
        $totalProcessingTime = 'TBD';

        $trackingCheck->bindValue(':processing_no', $processingNo, PDO::PARAM_STR);
        $trackingCheck->execute();
        $trackingRow = $trackingCheck->fetch(PDO::FETCH_ASSOC);

        if (is_array($trackingRow)) {
            if ($encodedAt === '') {
                $encodedAt = trim((string) ($trackingRow['datetime_encoded'] ?? ''));
            }
            if ($processedAt !== '') {
                $totalProcessingTime = voucher_tracking_calculate_total_processing_time(
                    $pdo,
                    $processingNo,
                    $processedAt,
                    '',
                    $encodedAt
                );
            }

            $current = normalize_process_history((string) ($trackingRow['process_history'] ?? ''));
            $needsTrackingHistory = $current !== $targetHistory
                && !history_contains_processed_for($current, $actionBy);

            $currentProcessingTime = trim((string) ($trackingRow['total_processing_time'] ?? ''));
            $needsProcessingTime = $totalProcessingTime !== 'TBD'
                && (
                    $currentProcessingTime === ''
                    || strcasecmp($currentProcessingTime, 'TBD') === 0
                    || $currentProcessingTime !== $totalProcessingTime
                );
        }

        if (!$needsLog && !$needsArchiveHistory && !$needsTrackingHistory && !$needsProcessingTime) {
            $skipped++;
            continue;
        }

        if ($needsLog) {
            out("  {$processingNo}: insert action log — {$action}");
            if ($apply) {
                $insertStmt->execute([
                    ':processing_no' => $processingNo,
                    ':ors_no' => (string) ($archive['ors_no'] ?? 'TBD'),
                    ':ada_check_no' => (string) ($archive['ada_check_no'] ?? 'TBD'),
                    ':dv_no' => (string) ($archive['dv_no'] ?? 'TBD'),
                    ':payee' => (string) ($archive['payee'] ?? ''),
                    ':address' => (string) ($archive['address'] ?? ''),
                    ':tin_employee_no' => (string) ($archive['tin_employee_no'] ?? ''),
                    ':particulars' => (string) ($archive['particulars'] ?? ''),
                    ':amount' => ensure_amount_two_decimals((string) ($archive['amount'] ?? '0')),
                    ':voucher_type' => (string) ($archive['voucher_type'] ?? ''),
                    ':voucher_date' => (string) ($archive['voucher_date'] ?? ''),
                    ':remarks' => trim((string) ($archive['remarks'] ?? '')) !== ''
                        ? (string) $archive['remarks']
                        : 'Payment Processed',
                    ':process_history' => $targetHistory,
                    ':encoded_by' => (string) ($archive['encoded_by'] ?? ''),
                    ':action' => $action,
                    ':action_by' => $actionBy,
                    ':action_from' => $actionFrom,
                    ':datetime_action' => trim((string) ($archive['datetime_action'] ?? '')) !== ''
                        ? (string) $archive['datetime_action']
                        : date('Y-m-d H:i:s'),
                    ':office_from' => $officeFrom,
                    ':office_to' => (string) ($archive['office_to'] ?? ''),
                    ':coa_options' => $archive['coa_options'] ?? null,
                    ':coa_category' => $archive['coa_category'] ?? null,
                    ':coa_subsection' => $archive['coa_subsection'] ?? null,
                ]);
            }
            $insertedLogs++;
        }

        if ($needsArchiveHistory) {
            out("  {$processingNo}: append Processed line to voucher_archives.process_history");
            if ($apply) {
                $archiveHistoryStmt->execute([
                    ':process_history' => $targetHistory,
                    ':processing_no' => $processingNo,
                ]);
            }
            $updatedArchives++;
        }

        if ($needsTrackingHistory || $needsProcessingTime) {
            $trackingMessages = [];
            if ($needsTrackingHistory) {
                $trackingMessages[] = 'process_history';
            }
            if ($needsProcessingTime) {
                $trackingMessages[] = "total_processing_time (first process receive → {$processedAt} = {$totalProcessingTime})";
            }
            out('  ' . $processingNo . ': update voucher_tracking — ' . implode(', ', $trackingMessages));

            if ($apply && is_array($trackingRow)) {
                $trackingStmt->execute([
                    ':process_history' => $needsTrackingHistory
                        ? $targetHistory
                        : normalize_process_history((string) ($trackingRow['process_history'] ?? '')),
                    ':total_processing_time' => $needsProcessingTime
                        ? $totalProcessingTime
                        : trim((string) ($trackingRow['total_processing_time'] ?? 'TBD')),
                    ':processing_no' => $processingNo,
                ]);
            }
            $updatedTracking++;
            if ($needsProcessingTime) {
                $updatedProcessingTime++;
            }
        }
    }
    }

    if (patch_should_run('receive')) {
        out(str_repeat('-', 72));
        out('Phase 2: missing Received by logs after Returned by, before the next Forwarded by');
        $receiveFix = fix_missing_receive_after_return($pdo, $apply);
        $receiveLogsInserted = $receiveFix['inserted_logs'];
        $receiveConvertedReturns = $receiveFix['converted_returns'];
        $receiveInsertedForwards = $receiveFix['inserted_forwards'];
        $receiveHistoryVouchersFixed = $receiveFix['updated_vouchers'];
        $receiveHistoryRowsFixed = $receiveFix['updated_rows'];
    }

    if (patch_should_run('dup_receive')) {
        out(str_repeat('-', 72));
        out('Phase 2b: duplicate consecutive Received by (same person) + orphan receive after Processed');
        $dupReceiveFix = fix_duplicate_consecutive_receives($pdo, $apply);
        $dupReceiveLogsDeleted = $dupReceiveFix['deleted_logs'];
        $dupReceiveHistoryVouchersFixed = $dupReceiveFix['updated_vouchers'];
        $dupReceiveHistoryRowsFixed = $dupReceiveFix['updated_rows'];
    }

    if (patch_should_run('offices')) {
        out(str_repeat('-', 72));
        out('Phase 3: process_history office labels from user_group');
        $historyOfficeFix = fix_process_history_offices($pdo, $apply);
        $historyOfficeVouchersFixed = $historyOfficeFix['updated_vouchers'];
        $historyOfficeRowsFixed = $historyOfficeFix['updated_rows'];
    }

    if (patch_should_run('stack')) {
        out(str_repeat('-', 72));
        out('Phase 3b: stack each action-log process_history through that row\'s action, and fix return-then-return and receive-then-receive');
        $stackFix = fix_action_log_history_stack($pdo, $apply);
        $stackVouchersFixed = $stackFix['vouchers'];
        $stackHistoryRowsFixed = $stackFix['history_rows'];
        $stackConvertedReturns = $stackFix['converted_returns'];
        $stackInsertedForwards = $stackFix['inserted_forwards'];
        $stackTrackingRowsFixed = $stackFix['tracking_rows'];
    }

    if (patch_should_run('amounts')) {
        out(str_repeat('-', 72));
        out('Phase 4: whole-number amounts → two decimal places');
        $amountFix = fix_whole_number_amounts($pdo, $apply);
        $amountRowsFixed = $amountFix['updated_rows'];
        $amountColumnsFixed = $amountFix['updated_columns'];
    }

    if (patch_should_run('remarks')) {
        out(str_repeat('-', 72));
        out('Phase 5: strip empty combined remarks, then rebuild from voucher_action_logs');
        $emptyRemarksFix = fix_empty_combined_remark_segments($pdo, $apply);
        $remarksFix = fix_combined_remarks_from_action_logs($pdo, $apply);
        $remarksVouchersFixed = $emptyRemarksFix['updated_vouchers'] + $remarksFix['updated_vouchers'];
        $remarksRowsFixed = $emptyRemarksFix['updated_rows'] + $remarksFix['updated_rows'];
    }
    };

    $tx = db_transaction($pdo, $work, !$apply || $dryRun);

    if (!$tx['ok']) {
        out('Migration failed: ' . ($tx['error']?->getMessage() ?? 'Unknown error'));
        if (!$isCli && empty($embed)) {
            echo '</pre>';
        } elseif (!empty($embed)) {
            echo '</body></html>';
        }
        exit(1);
    }

    out(str_repeat('-', 72));
    if (!$apply || $dryRun) {
        out("Preview complete. Would insert {$insertedLogs} processed log(s), insert {$receiveLogsInserted} receive-after-return log(s) for {$receiveHistoryVouchersFixed} voucher(s) / {$receiveHistoryRowsFixed} history row(s), convert {$stackConvertedReturns} return-then-return log(s) to Receive and insert {$stackInsertedForwards} Forward log(s), restack {$stackHistoryRowsFixed} action-log history row(s) on {$stackVouchersFixed} voucher(s) / {$stackTrackingRowsFixed} shared history row(s), delete {$dupReceiveLogsDeleted} duplicate Received by log(s) and fix {$dupReceiveHistoryVouchersFixed} voucher(s) / {$dupReceiveHistoryRowsFixed} history row(s), update {$updatedArchives} archive history row(s), update {$updatedTracking} tracking row(s) ({$updatedProcessingTime} with total_processing_time), fix {$historyOfficeVouchersFixed} voucher(s) / {$historyOfficeRowsFixed} row(s) with process_history office labels, fix {$amountRowsFixed} amount row(s) ({$amountColumnsFixed} column value(s)), fix {$remarksVouchersFixed} voucher(s) / {$remarksRowsFixed} row(s) with combined remarks, skipped {$skipped}.");
        out('Re-run with --apply (CLI) or ?apply=1 (browser) to save. Use --dry-run to execute then roll back.');
    } else {
        out("Done. Inserted {$insertedLogs} processed log(s), inserted {$receiveLogsInserted} receive-after-return log(s) for {$receiveHistoryVouchersFixed} voucher(s) / {$receiveHistoryRowsFixed} history row(s), converted {$stackConvertedReturns} return-then-return log(s) to Receive and inserted {$stackInsertedForwards} Forward log(s), restacked {$stackHistoryRowsFixed} action-log history row(s) on {$stackVouchersFixed} voucher(s) / {$stackTrackingRowsFixed} shared history row(s), deleted {$dupReceiveLogsDeleted} duplicate Received by log(s) and fixed {$dupReceiveHistoryVouchersFixed} voucher(s) / {$dupReceiveHistoryRowsFixed} history row(s), updated {$updatedArchives} archive history row(s), updated {$updatedTracking} tracking row(s) ({$updatedProcessingTime} with total_processing_time), fixed {$historyOfficeVouchersFixed} voucher(s) / {$historyOfficeRowsFixed} row(s) with process_history office labels, fixed {$amountRowsFixed} amount row(s) ({$amountColumnsFixed} column value(s)), fixed {$remarksVouchersFixed} voucher(s) / {$remarksRowsFixed} row(s) with combined remarks, skipped {$skipped}.");
    }
} catch (Throwable $e) {
    out('Migration failed: ' . $e->getMessage());
    if (!$isCli && empty($embed)) {
        echo '</pre>';
    } elseif (!empty($embed)) {
        echo '</body></html>';
    }
    exit(1);
}

if (!$isCli && empty($embed)) {
    echo '</pre>';
} elseif (!empty($embed)) {
    echo '</body></html>';
}
