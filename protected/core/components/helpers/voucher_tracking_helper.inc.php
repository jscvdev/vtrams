<?php

declare(strict_types=1);

require_once __DIR__ . '/processing_calendar_helper.inc.php';

/** @return 'no'|'yes'|'returned' */
function voucher_tracking_normalize_active_status(?string $status): string
{
    $s = strtolower(trim((string) $status));
    if ($s === 'yes' || $s === 'returned') {
        return $s;
    }

    return 'no';
}

/** Excluded from dashboard / voucher status counts only when encoded or pending at encoder. */
function voucher_tracking_is_excluded_from_counts(?string $status): bool
{
    return voucher_tracking_normalize_active_status($status) === 'no';
}

/** True when voucher_tracking.active_status is returned (matches voucher_status.php). */
function voucher_tracking_is_returned_active_status(?string $status): bool
{
    return voucher_tracking_normalize_active_status($status) === 'returned';
}

/**
 * SQL fragment for voucher_tracking listings that omit encoded/pending rows only.
 *
 * Includes active_status yes (forwarded/received) and returned (office return).
 */
function voucher_tracking_counts_include_sql(string $alias = 'vt'): string
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'vt';

    return " AND {$alias}.active_status <> 'no'";
}

/** True when a voucher identifier was never assigned (empty, TBD, etc.). */
function voucher_field_is_placeholder(string $value): bool
{
    $v = trim($value);
    if ($v === '') {
        return true;
    }
    $upper = strtoupper($v);

    return in_array($upper, ['TBD', 'N/A', 'NULL'], true);
}

/** Prefer the first non-placeholder candidate. */
function voucher_pick_field(string ...$candidates): string
{
    foreach ($candidates as $candidate) {
        $v = trim((string) $candidate);
        if (!voucher_field_is_placeholder($v)) {
            return $v;
        }
    }
    foreach ($candidates as $candidate) {
        $v = trim((string) $candidate);
        if ($v !== '') {
            return $v;
        }
    }

    return '';
}

/**
 * Read ors_no / dv_no / ada_check_no from a voucher table row, if present.
 *
 * @return array<string, string>
 */
function voucher_identifier_row(object $pdo, string $table, string $processing_no): array
{
    static $allowed = [
        'voucher_tracking' => ['ors_no', 'dv_no', 'ada_check_no'],
        'voucher_receiving' => ['ors_no', 'dv_no', 'ada_check_no'],
        'voucher_incoming' => ['ors_no', 'dv_no', 'ada_check_no'],
        'voucher_sent' => ['ors_no', 'dv_no', 'ada_check_no'],
        'dv_entries' => ['ors_no', 'dv_no', 'ada_check_no'],
        'vouchers' => ['dv_no', 'ada_check_no'],
    ];

    $processing_no = trim($processing_no);
    if ($processing_no === '' || !isset($allowed[$table])) {
        return [];
    }

    $cols = $allowed[$table];
    $select = implode(', ', $cols);

    try {
        $stmt = $pdo->prepare("SELECT {$select} FROM {$table} WHERE processing_no = :processing_no LIMIT 1");
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [];
        }

        $out = [];
        foreach ($cols as $col) {
            $out[$col] = trim((string) ($row[$col] ?? ''));
        }

        return $out;
    } catch (PDOException) {
        return [];
    }
}

/**
 * Best-known ORS/DV/ADA values across tracking, queue tables, dv_entries, and vouchers.
 *
 * @return array{ors_no: string, dv_no: string, ada_check_no: string}
 */
function voucher_fetch_identifiers(object $pdo, string $processing_no): array
{
    $processing_no = trim($processing_no);
    $result = ['ors_no' => '', 'dv_no' => '', 'ada_check_no' => ''];
    if ($processing_no === '') {
        return $result;
    }

    $tables = [
        'voucher_tracking',
        'voucher_receiving',
        'voucher_incoming',
        'voucher_sent',
        'dv_entries',
        'vouchers',
    ];

    $ors = [];
    $dv = [];
    $ada = [];
    foreach ($tables as $table) {
        $row = voucher_identifier_row($pdo, $table, $processing_no);
        if ($row !== []) {
            if (isset($row['ors_no'])) {
                $ors[] = $row['ors_no'];
            }
            if (isset($row['dv_no'])) {
                $dv[] = $row['dv_no'];
            }
            if (isset($row['ada_check_no'])) {
                $ada[] = $row['ada_check_no'];
            }
        }
    }

    $result['ors_no'] = voucher_pick_field(...$ors);
    $result['dv_no'] = voucher_pick_field(...$dv);
    $result['ada_check_no'] = voucher_pick_field(...$ada);

    return $result;
}

/** Persist known identifiers on voucher_tracking when returning or re-forwarding. */
function voucher_sync_tracking_identifiers(
    object $pdo,
    string $processing_no,
    string $ors_no,
    string $dv_no,
    string $ada_check_no
): void {
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return;
    }

    $current = voucher_identifier_row($pdo, 'voucher_tracking', $processing_no);
    if ($current === []) {
        return;
    }

    $finalOrs = voucher_pick_field($ors_no, $current['ors_no'] ?? '');
    $finalDv = voucher_pick_field($dv_no, $current['dv_no'] ?? '');
    $finalAda = voucher_pick_field($ada_check_no, $current['ada_check_no'] ?? '');

    if (
        voucher_field_is_placeholder($finalOrs)
        && voucher_field_is_placeholder($finalDv)
        && voucher_field_is_placeholder($finalAda)
    ) {
        return;
    }

    try {
        $stmt = $pdo->prepare(
            'UPDATE voucher_tracking
             SET ors_no = :ors_no, dv_no = :dv_no, ada_check_no = :ada_check_no
             WHERE processing_no = :processing_no'
        );
        $stmt->bindValue(':ors_no', $finalOrs, PDO::PARAM_STR);
        $stmt->bindValue(':dv_no', $finalDv, PDO::PARAM_STR);
        $stmt->bindValue(':ada_check_no', $finalAda, PDO::PARAM_STR);
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
    } catch (PDOException) {
        // tracking row may be absent on edge paths
    }
}

/** @return array<string, mixed>|null */
function voucher_tracking_fetch_by_processing_no(object $pdo, string $processing_no): ?array
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT voucher_status, active_status, process_history, ors_no, dv_no, ada_check_no
         FROM voucher_tracking WHERE processing_no = :processing_no LIMIT 1'
    );
    $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * True while the current holder received a return and has not forwarded it yet.
 * After the returner gets the voucher back (or anyone forwards after the return), Return is allowed again.
 * Returning to self is not a pending reply — Return stays available.
 */
function voucher_tracking_is_pending_return_reply(?array $tracking_row, ?string $logged_user_name = null): bool
{
    $status = (string) (($tracking_row ?? [])['voucher_status'] ?? '');
    if (voucher_tracking_is_self_return($status, $logged_user_name)) {
        return false;
    }

    $history = trim((string) (($tracking_row ?? [])['process_history'] ?? ''));
    $lines = voucher_tracking_parse_process_history_lines($history);
    $lastReturnIdx = -1;
    $returnerName = '';
    foreach ($lines as $index => $line) {
        if (voucher_tracking_action_kind((string) ($line['action'] ?? '')) !== 'return') {
            continue;
        }
        $lastReturnIdx = $index;
        $returnerName = trim((string) ($line['name'] ?? ''));
    }

    if ($lastReturnIdx < 0) {
        return voucher_tracking_normalize_active_status((string) (($tracking_row ?? [])['active_status'] ?? '')) === 'returned';
    }

    $logged = trim((string) ($logged_user_name ?? ($_SESSION['logged_user_emp_name'] ?? '')));
    if ($returnerName !== '' && $logged !== '' && strcasecmp($returnerName, $logged) === 0) {
        return false;
    }

    $forwardedAfterReturn = false;
    $lastKindAfter = '';
    $lastActorAfter = '';
    for ($i = $lastReturnIdx + 1, $n = count($lines); $i < $n; $i++) {
        $kind = voucher_tracking_action_kind((string) ($lines[$i]['action'] ?? ''));
        $name = trim((string) ($lines[$i]['name'] ?? ''));
        if ($kind === 'forward') {
            $forwardedAfterReturn = true;
        }
        if (in_array($kind, ['receive', 'forward', 'process', 'encode'], true)) {
            $lastKindAfter = $kind;
            $lastActorAfter = $name;
        }
    }

    if ($forwardedAfterReturn) {
        return false;
    }

    if ($lastKindAfter === '') {
        return true;
    }

    return $returnerName === '' || strcasecmp($lastActorAfter, $returnerName) !== 0;
}

/** True after anyone has received, returned, processed, or archived the voucher. */
function voucher_tracking_history_has_processing_hop(string $process_history): bool
{
    foreach (voucher_tracking_parse_process_history_lines($process_history) as $line) {
        $kind = voucher_tracking_action_kind((string) ($line['action'] ?? ''));
        if (in_array($kind, ['receive', 'return', 'process', 'archive'], true)) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<string> $processingNos
 * @return array<string, array<string, mixed>>
 */
function voucher_tracking_fetch_rows_map(object $pdo, array $processingNos): array
{
    $processingNos = array_values(array_unique(array_filter(array_map(
        static fn($pn): string => trim((string) $pn),
        $processingNos
    ))));
    if ($processingNos === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($processingNos), '?'));
    $stmt = $pdo->prepare(
        'SELECT processing_no, voucher_status, active_status, process_history
         FROM voucher_tracking
         WHERE processing_no IN (' . $placeholders . ')'
    );
    foreach ($processingNos as $index => $processingNo) {
        $stmt->bindValue($index + 1, $processingNo, PDO::PARAM_STR);
    }
    $stmt->execute();

    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $pn = trim((string) ($row['processing_no'] ?? ''));
        if ($pn !== '') {
            $map[$pn] = $row;
        }
    }

    return $map;
}

function voucher_tracking_fetch_process_history(object $pdo, string $processing_no): ?string
{
    $row = voucher_tracking_fetch_by_processing_no($pdo, $processing_no);
    if ($row === null) {
        return null;
    }
    $hist = trim((string) ($row['process_history'] ?? ''));
    return $hist !== '' ? $hist : null;
}

function voucher_tracking_parse_returned_by(?string $voucher_status): string
{
    $status = trim((string) $voucher_status);
    if ($status === '') {
        return '';
    }
    if (preg_match('/Returned\s+by:\s*(.+)$/i', $status, $m)) {
        return trim($m[1]);
    }

    return '';
}

/** True when the logged-in user returned their own voucher (e.g. encoder recall from Sent). */
function voucher_tracking_is_self_return(?string $tracking_voucher_status, ?string $logged_user_name = null): bool
{
    $returnedBy = voucher_tracking_parse_returned_by($tracking_voucher_status);
    if ($returnedBy === '') {
        return false;
    }
    $logged = trim((string) ($logged_user_name ?? ($_SESSION['logged_user_emp_name'] ?? '')));
    if ($logged === '') {
        return false;
    }

    return strcasecmp($returnedBy, $logged) === 0;
}

/** e.g. "Forwarded by: Jane Doe" → "Forwarded" */
function voucher_tracking_action_label(?string $voucher_status): string
{
    $status = trim((string) $voucher_status);
    if ($status === '') {
        return '';
    }
    if (preg_match('/^(.+?)\s+by\s*:/i', $status, $m)) {
        return trim($m[1]);
    }

    return $status;
}

/**
 * @return array{udc: string, designation: string, section: string, office: string, display_name: string}|null
 */
function voucher_tracking_lookup_user_by_display_name(object $pdo, string $displayName): ?array
{
    $name = trim($displayName);
    if ($name === '') {
        return null;
    }

    $normalizedName = strtolower(preg_replace('/\s+/', ' ', $name) ?? $name);
    $stmt = $pdo->prepare(
        'SELECT udc, designation, section, office,
            TRIM(CONCAT_WS(\' \', NULLIF(TRIM(emp_fn), \'\'), NULLIF(TRIM(emp_mi), \'\'), NULLIF(TRIM(emp_ln), \'\'))) AS display_name
         FROM user_group
         WHERE LOWER(TRIM(CONCAT_WS(\' \', NULLIF(TRIM(emp_fn), \'\'), NULLIF(TRIM(emp_mi), \'\'), NULLIF(TRIM(emp_ln), \'\')))) = :name
         LIMIT 1'
    );
    $stmt->bindValue(':name', $normalizedName, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    return [
        'udc' => trim((string) ($row['udc'] ?? '')),
        'designation' => trim((string) ($row['designation'] ?? '')),
        'section' => trim((string) ($row['section'] ?? '')),
        'office' => trim((string) ($row['office'] ?? '')),
        'display_name' => trim((string) ($row['display_name'] ?? $name)),
    ];
}

/** First designation token from comma-separated user_group.designation. */
function voucher_tracking_primary_designation(?string $designation): string
{
    $designation = trim((string) $designation);
    if ($designation === '') {
        return '';
    }
    $parts = array_map('trim', explode(',', $designation));

    return $parts[0] ?? '';
}

/**
 * Whether a user row includes a workflow designation (comma-separated designation field).
 *
 * @param array{designation?: string}|null $user
 */
function voucher_tracking_user_has_designation(?array $user, string $designation): bool
{
    if ($user === null || trim($designation) === '') {
        return false;
    }

    foreach (array_map('trim', explode(',', (string) ($user['designation'] ?? ''))) as $part) {
        if ($part !== '' && strcasecmp($part, $designation) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Designations stored in process_history section when the actor holds that role.
 *
 * @return list<string>
 */
function voucher_tracking_workflow_history_designations(): array
{
    return ['TSD-ENGP'];
}

/** Designations that count as Accounting Unit for dashboard timing (ICU merged into Accounting). */
function voucher_tracking_accounting_unit_designations(): array
{
    return ['Accounting Unit', 'Processor', 'Accountant III', 'ICU'];
}

/**
 * @param array{designation?: string}|null $user
 */
function voucher_tracking_user_is_icu_role(?array $user): bool
{
    return $user !== null && voucher_tracking_user_has_designation($user, 'ICU');
}

/**
 * @param array{designation?: string}|null $user
 */
function voucher_tracking_user_is_accounting_unit_role(?array $user): bool
{
    if ($user === null) {
        return false;
    }

    foreach (voucher_tracking_accounting_unit_designations() as $designation) {
        if (voucher_tracking_user_has_designation($user, $designation)) {
            return true;
        }
    }

    return false;
}

/**
 * Accounting Unit / Processor / Accountant III — not ICU (ICU is a checking hop).
 *
 * @param array{designation?: string}|null $user
 */
function voucher_tracking_user_is_accounting_processing_role(?array $user): bool
{
    if ($user === null || voucher_tracking_user_is_icu_role($user)) {
        return false;
    }

    return voucher_tracking_user_has_designation($user, 'Accounting Unit')
        || voucher_tracking_user_has_designation($user, 'Processor')
        || voucher_tracking_user_has_designation($user, 'Accountant III');
}

/**
 * Resolve section label for process_history (prefer workflow designations over generic section).
 */
function voucher_tracking_resolve_action_from_for_history(
    object $pdo,
    string $action_by,
    string $action_from
): string {
    $action_from = trim($action_from);
    $action_by = trim($action_by);

    if ($action_by !== '') {
        $user = voucher_tracking_lookup_user_by_display_name($pdo, $action_by);
        foreach (voucher_tracking_workflow_history_designations() as $designation) {
            if (voucher_tracking_user_has_designation($user, $designation)) {
                return $designation;
            }
        }
        if (voucher_tracking_user_is_accounting_unit_role($user)) {
            return 'Accounting Unit';
        }
    }

    return $action_from;
}

/**
 * Resolve office label for process_history from user_group (actor's registered office).
 */
function voucher_tracking_resolve_office_for_history(
    object $pdo,
    string $action_by,
    string $office_from,
    string $office_to = ''
): string {
    $action_by = trim($action_by);
    if ($action_by !== '') {
        $user = voucher_tracking_lookup_user_by_display_name($pdo, $action_by);
        if ($user !== null) {
            $office = trim((string) ($user['office'] ?? ''));
            if ($office !== '') {
                return $office;
            }
        }
    }

    $office_to = trim($office_to);
    if ($office_to !== '') {
        return $office_to;
    }

    return trim($office_from);
}

/**
 * Rewrite process_history section labels for return-to-previous UI
 * (e.g. legacy "TSD" steps by TSD-ENGP users → "TSD-ENGP").
 */
function voucher_tracking_enrich_process_history_for_return(
    object $pdo,
    string $process_history,
    string $voucher_type = ''
): string {
    $process_history = voucher_tracking_normalize_process_history($process_history);
    if ($process_history === '') {
        return '';
    }

    $userCache = [];
    $lines = [];
    foreach (preg_split('/\n/', $process_history) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (!str_contains($line, '|')) {
            $lines[] = $line;
            continue;
        }

        $parts = preg_split('/\s*\|\s*/', $line, 4);
        if (!isset($parts[0], $parts[1], $parts[2], $parts[3])) {
            $lines[] = $line;
            continue;
        }

        $section = trim($parts[2]);
        $userName = trim($parts[0]);
        $shouldUseTsdEngp = false;
        $user = null;

        if ($userName !== '') {
            if (!array_key_exists($userName, $userCache)) {
                $userCache[$userName] = voucher_tracking_lookup_user_by_display_name($pdo, $userName);
            }
            $user = $userCache[$userName];
            $shouldUseTsdEngp = voucher_tracking_user_has_designation($user, 'TSD-ENGP');
            if ($user !== null) {
                $userOffice = trim((string) ($user['office'] ?? ''));
                if ($userOffice !== '') {
                    $parts[3] = $userOffice;
                }
            }
        }

        if (
            !$shouldUseTsdEngp
            && strcasecmp($section, 'TSD') === 0
            && voucher_type_is_engp($voucher_type)
        ) {
            $shouldUseTsdEngp = true;
        }

        if ($shouldUseTsdEngp && in_array(strtoupper($section), ['TSD', 'ENGP FOCAL PERSON'], true)) {
            $parts[2] = 'TSD-ENGP';
        }

        $lines[] = implode(' | ', $parts);
    }

    return implode("\n", $lines);
}

/**
 * Office from the most recent "Returned by" entry in process_history.
 */
function voucher_tracking_history_last_return_office(string $process_history): string
{
    $lines = voucher_tracking_parse_process_history_lines($process_history);
    $lastOffice = '';
    foreach ($lines as $line) {
        if (stripos($line['action'], 'Returned by') === false) {
            continue;
        }
        $office = trim($line['office']);
        if ($office !== '') {
            $lastOffice = $office;
        }
    }

    return $lastOffice;
}

/** Name from the most recent "Returned by" line in process_history. */
function voucher_tracking_parse_last_returned_by_from_history(string $process_history): string
{
    $lines = voucher_tracking_parse_process_history_lines($process_history);
    $lastReturnedBy = '';
    foreach ($lines as $line) {
        if (stripos((string) ($line['action'] ?? ''), 'Returned by') === false) {
            continue;
        }
        $name = trim((string) ($line['name'] ?? ''));
        if ($name !== '') {
            $lastReturnedBy = $name;
        }
    }

    return $lastReturnedBy;
}

/** Resolve who returned the voucher from voucher_status and/or process_history. */
function voucher_tracking_resolve_returned_by(?string $voucher_status, string $process_history = ''): string
{
    $returnedBy = voucher_tracking_parse_returned_by($voucher_status);
    if ($returnedBy !== '') {
        return $returnedBy;
    }

    return voucher_tracking_parse_last_returned_by_from_history($process_history);
}

/**
 * True when a history return line is from a processing unit (Budget/Accounting/etc.).
 *
 * @param array{action?: string, name?: string, section?: string, office?: string} $line
 */
function voucher_tracking_history_line_is_processing_unit_return(array $line): bool
{
    $section = trim((string) ($line['section'] ?? ''));
    if ($section === '') {
        return false;
    }

    $normalized = voucher_tracking_normalize_section_label($section);
    $candidates = array_values(array_filter([$normalized, $section], static fn(string $v): bool => $v !== ''));

    return $candidates !== [] && voucher_tracking_user_has_workflow_process_role($candidates);
}

/**
 * Resolve who returned the voucher for encoder re-forward routing.
 * Skips encoder self-recalls (e.g. Sent queue) and uses the latest processing-unit return.
 */
function voucher_tracking_resolve_returned_by_for_encoder_reforward(
    ?string $tracking_voucher_status,
    string $process_history = '',
    ?string $encoder_name = null
): string {
    $encoder = trim((string) ($encoder_name ?? ($_SESSION['logged_user_emp_name'] ?? '')));

    $lines = voucher_tracking_parse_process_history_lines($process_history);
    $fallback = '';
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = $lines[$i];
        if (stripos((string) ($line['action'] ?? ''), 'Returned by') === false) {
            continue;
        }
        $name = trim((string) ($line['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        if ($encoder !== '' && strcasecmp($name, $encoder) === 0) {
            continue;
        }
        if (voucher_tracking_history_line_is_processing_unit_return($line)) {
            return $name;
        }
        if ($fallback === '') {
            $fallback = $name;
        }
    }

    if ($fallback !== '') {
        return $fallback;
    }

    $fromStatus = voucher_tracking_parse_returned_by($tracking_voucher_status);
    if ($fromStatus !== '' && !voucher_tracking_is_self_return('Returned by: ' . $fromStatus, $encoder)) {
        return $fromStatus;
    }

    return '';
}

/**
 * Whether Forward To should default to the return-forward target.
 * Pending return replies always qualify. Non-process users (encoders, etc.) also keep
 * the latest processor returner after self-return/receive cycles clear the pending flag.
 *
 * @param array{designation?: string, label?: string, returned_by?: string, udc?: string, office?: string} $return_target
 * @param list<string> $logged_user_designations
 */
function voucher_tracking_should_apply_return_forward_target(
    ?array $tracking_row,
    array $return_target,
    array $logged_user_designations,
    ?string $logged_user_name = null
): bool {
    if (voucher_tracking_is_pending_return_reply($tracking_row, $logged_user_name)) {
        return true;
    }

    if (voucher_tracking_user_has_workflow_process_role($logged_user_designations)) {
        return false;
    }

    $returnedBy = trim((string) ($return_target['returned_by'] ?? ''));
    if ($returnedBy === '') {
        return false;
    }

    $logged = trim((string) ($logged_user_name ?? ($_SESSION['logged_user_emp_name'] ?? '')));
    if ($logged !== '' && strcasecmp($returnedBy, $logged) === 0) {
        return false;
    }

    $designation = trim((string) ($return_target['designation'] ?? ''));
    if ($designation !== '' && voucher_tracking_user_has_workflow_process_role([$designation])) {
        return true;
    }

    $history = trim((string) (($tracking_row ?? [])['process_history'] ?? ''));
    if ($history === '') {
        return false;
    }

    $lines = voucher_tracking_parse_process_history_lines($history);
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = $lines[$i];
        if (stripos((string) ($line['action'] ?? ''), 'Returned by') === false) {
            continue;
        }
        $name = trim((string) ($line['name'] ?? ''));
        if ($name === '' || strcasecmp($name, $returnedBy) !== 0) {
            continue;
        }

        return voucher_tracking_history_line_is_processing_unit_return($line);
    }

    return false;
}

/** Office recorded on the most recent return line for a specific returner. */
function voucher_tracking_history_return_office_for_returner(string $process_history, string $returned_by): string
{
    $returned_by = trim($returned_by);
    if ($returned_by === '') {
        return '';
    }

    $lines = voucher_tracking_parse_process_history_lines($process_history);
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = $lines[$i];
        if (stripos((string) ($line['action'] ?? ''), 'Returned by') === false) {
            continue;
        }
        $name = trim((string) ($line['name'] ?? ''));
        if ($name !== '' && strcasecmp($name, $returned_by) === 0) {
            return trim((string) ($line['office'] ?? ''));
        }
    }

    return '';
}

/**
 * Resolve forward target when re-forwarding a returned voucher.
 *
 * @return array{designation: string, label: string, returned_by: string, udc: string, office: string}
 */
function voucher_tracking_return_forward_target(
    object $pdo,
    ?string $tracking_voucher_status,
    string $process_history = '',
    ?string $encoder_name = null
): array {
    $empty = ['designation' => '', 'label' => '', 'returned_by' => '', 'udc' => '', 'office' => ''];
    $returnedBy = $encoder_name !== null
        ? voucher_tracking_resolve_returned_by_for_encoder_reforward($tracking_voucher_status, $process_history, $encoder_name)
        : voucher_tracking_resolve_returned_by($tracking_voucher_status, $process_history);
    if ($returnedBy === '') {
        return $empty;
    }

    $user = voucher_tracking_lookup_user_by_display_name($pdo, $returnedBy);
    $designation = '';
    $udc = '';
    $office = '';
    if ($user !== null) {
        $udc = trim((string) ($user['udc'] ?? ''));
        $office = trim((string) ($user['office'] ?? ''));
        $designation = voucher_tracking_primary_designation($user['designation']);
        if ($designation === '' && $user['section'] !== '') {
            $designation = $user['section'];
        }
    }

    if ($office === '') {
        $office = voucher_tracking_history_return_office_for_returner($process_history, $returnedBy);
    }
    if ($office === '' && trim($process_history) !== '') {
        $office = voucher_tracking_history_last_return_office($process_history);
    }
    if ($office === '' && $designation !== '') {
        $office = voucher_resolve_office_for_designation_route($pdo, $designation, '');
    }

    $label = $returnedBy;
    if ($designation !== '') {
        $label .= ' (' . $designation . ')';
    }

    return [
        'designation' => $designation,
        'label' => $label,
        'returned_by' => $returnedBy,
        'udc' => $udc,
        'office' => $office,
    ];
}

/**
 * Processing-unit roles that may reroute a returned voucher (not liaison-only).
 *
 * @param list<string> $designations
 */
function voucher_tracking_user_has_workflow_process_role(array $designations): bool
{
    $roles = [
        'Processor',
        'Accounting Unit',
        'Accountant III',
        'Budget Unit',
        'Budget Officer',
        'Planning Section',
        'Planning Section Chief',
        'Cashiers Unit',
        'Cashier',
        'ICU',
        'Conservation & Development Section',
        'Office of the PENRO',
        'PENR Officer',
    ];
    foreach ($roles as $role) {
        if (voucher_user_has_designation($designations, $role)) {
            return true;
        }
    }

    return false;
}

/**
 * True when this user is a processing-unit actor on the voucher (name or unit in history).
 *
 * @param list<string> $user_designations
 */
function voucher_tracking_user_is_process_participant(
    object $pdo,
    array $user_designations,
    string $user_name,
    string $process_history
): bool {
    if (!voucher_tracking_user_has_workflow_process_role($user_designations)) {
        return false;
    }

    $user_name = trim($user_name);
    $lines = voucher_tracking_parse_process_history_lines($process_history);
    if ($lines === []) {
        return false;
    }

    $aliases = voucher_processing_office_route_role_aliases();
    $unitLabels = [];
    foreach ($user_designations as $designation) {
        $designation = trim((string) $designation);
        if ($designation === '') {
            continue;
        }
        $normalized = voucher_tracking_normalize_section_label($designation);
        $unitLabels[strtolower($designation)] = true;
        if ($normalized !== '') {
            $unitLabels[strtolower($normalized)] = true;
        }
        $mapped = (string) ($aliases[$designation] ?? '');
        if ($mapped !== '') {
            $unitLabels[strtolower($mapped)] = true;
            $mappedNorm = voucher_tracking_normalize_section_label($mapped);
            if ($mappedNorm !== '') {
                $unitLabels[strtolower($mappedNorm)] = true;
            }
        }
    }

    foreach ($lines as $line) {
        $kind = voucher_tracking_action_kind((string) ($line['action'] ?? ''));
        if (!in_array($kind, ['receive', 'forward', 'process', 'return'], true)) {
            continue;
        }
        $actor = trim((string) ($line['name'] ?? ''));
        if ($user_name !== '' && $actor !== '' && strcasecmp($actor, $user_name) === 0) {
            return true;
        }
        $section = voucher_tracking_normalize_section_label((string) ($line['section'] ?? ''));
        $rawSection = trim((string) ($line['section'] ?? ''));
        if ($section !== '' && isset($unitLabels[strtolower($section)])) {
            return true;
        }
        if ($rawSection !== '' && isset($unitLabels[strtolower($rawSection)])) {
            return true;
        }
    }

    return false;
}

/**
 * @param array{designation?: string, label?: string, returned_by?: string, udc?: string} $returnTarget
 */
function voucher_forward_destination_matches_return_target(string $document_to, array $returnTarget): bool
{
    $document_to = trim($document_to);
    if ($document_to === '') {
        return false;
    }

    foreach (['designation', 'label', 'returned_by', 'udc'] as $key) {
        $candidate = trim((string) ($returnTarget[$key] ?? ''));
        if ($candidate !== '' && strcasecmp($candidate, $document_to) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Map a section/unit label (e.g. Planning Section) to a forward designation.
 *
 * @return array{designation: string, label: string, returned_by: string}
 */
function voucher_tracking_forward_target_from_section(object $pdo, string $sectionOrUnit): array
{
    $sectionOrUnit = trim($sectionOrUnit);
    if ($sectionOrUnit === '') {
        return ['designation' => '', 'label' => '', 'returned_by' => '', 'udc' => ''];
    }

    $designation = $sectionOrUnit;
    $stmt = $pdo->prepare(
        'SELECT designation, section FROM user_group
         WHERE section = :s_section OR FIND_IN_SET(:s_designation, designation) > 0
         LIMIT 1'
    );
    $stmt->bindValue(':s_section', $sectionOrUnit, PDO::PARAM_STR);
    $stmt->bindValue(':s_designation', $sectionOrUnit, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $primary = voucher_tracking_primary_designation($row['designation'] ?? '');
        if ($primary !== '') {
            $designation = $primary;
        } elseif (trim((string) ($row['section'] ?? '')) !== '') {
            $designation = trim((string) $row['section']);
        }
    }

    return [
        'designation' => $designation,
        'label' => $sectionOrUnit,
        'returned_by' => '',
        'udc' => '',
    ];
}

/**
 * Resolve Forward To when encoder re-forwards after a return (active_status may be "no").
 *
 * @return array{designation: string, label: string, returned_by: string, udc: string, office: string}
 */
function voucher_tracking_resolve_return_forward_target(
    object $pdo,
    ?string $tracking_voucher_status,
    ?string $encoded_from,
    ?string $encoder_section = null,
    ?string $logged_user_name = null,
    string $process_history = ''
): array {
    $empty = ['designation' => '', 'label' => '', 'returned_by' => '', 'udc' => '', 'office' => ''];
    $returnedBy = voucher_tracking_resolve_returned_by_for_encoder_reforward(
        $tracking_voucher_status,
        $process_history,
        $logged_user_name
    );
    if ($returnedBy !== '') {
        return voucher_tracking_return_forward_target(
            $pdo,
            'Returned by: ' . $returnedBy,
            $process_history,
            $logged_user_name
        );
    }

    $encodedFrom = trim((string) $encoded_from);
    $encoderSection = trim((string) $encoder_section);
    $loggedOffice = voucher_logged_user_office();
    if ($encodedFrom === '') {
        return $empty;
    }
    if ($encoderSection !== '' && strcasecmp($encodedFrom, $encoderSection) === 0) {
        return $empty;
    }
    if ($loggedOffice !== '' && voucher_tracking_offices_match($encodedFrom, $loggedOffice)) {
        return $empty;
    }

    $target = voucher_tracking_forward_target_from_section($pdo, $encodedFrom);
    $target['office'] = $target['designation'] !== ''
        ? voucher_resolve_office_for_designation_route($pdo, $target['designation'], '')
        : '';

    return $target;
}

/** Receiver for encoder re-forward after "Returned by:" (specific person, then designation). */
function voucher_forward_receiver_for_return_target(
    object $pdo,
    ?string $tracking_voucher_status,
    string $forward_designation,
    string $office_to,
    string $exclude_udc = '',
    string $process_history = '',
    ?string $encoder_name = null
): array {
    $returnTarget = voucher_tracking_return_forward_target(
        $pdo,
        $tracking_voucher_status,
        $process_history,
        $encoder_name
    );
    $returnOffice = trim((string) ($returnTarget['office'] ?? ''));
    if ($returnOffice !== '') {
        $office_to = $returnOffice;
    }
    $returnedByUdc = trim((string) ($returnTarget['udc'] ?? ''));
    if ($returnedByUdc !== '') {
        $validatedUdc = voucher_filter_udcs_by_user_group_office($pdo, $returnedByUdc, $office_to);
        if ($validatedUdc !== '') {
            return [
                'receiver_udc' => $validatedUdc,
                'forwarded_to' => $returnTarget['label'] !== '' ? $returnTarget['label'] : $returnTarget['returned_by'],
                'temp_errors' => [],
            ];
        }
    }
    $designation = trim($forward_designation);
    if ($designation === '') {
        $designation = trim((string) ($returnTarget['designation'] ?? ''));
    }
    if ($designation === '') {
        return [
            'receiver_udc' => '',
            'forwarded_to' => '',
            'temp_errors' => ['unassigned_udc' => 'No user is assigned to accept'],
        ];
    }
    return voucher_forward_receiver_udcs_for_designation($pdo, $designation, $office_to, $exclude_udc);
}

/**
 * Resolve office from the first UDC in a comma-separated receiver list.
 */
function voucher_tracking_lookup_office_by_udc(object $pdo, string $udc_list): string
{
    $udcs = array_values(array_filter(array_map('trim', explode(',', $udc_list)), static fn(string $v): bool => $v !== ''));
    if ($udcs === []) {
        return '';
    }

    $stmt = $pdo->prepare(
        "SELECT TRIM(office) AS office FROM user_group
         WHERE udc = :udc AND TRIM(COALESCE(office, '')) <> ''
         LIMIT 1"
    );
    foreach ($udcs as $udc) {
        $stmt->bindValue(':udc', $udc, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }
        $office = trim((string) ($row['office'] ?? ''));
        if ($office !== '') {
            return $office;
        }
    }

    return '';
}

/**
 * Remove one or more UDCs from a comma-separated receiver list.
 */
function voucher_udcs_excluding(string $udc_list, string $exclude_udc): string
{
    $exclude = array_values(array_filter(array_map('trim', explode(',', $exclude_udc)), static fn(string $v): bool => $v !== ''));
    if ($exclude === []) {
        return trim($udc_list);
    }

    $parts = array_values(array_filter(array_map('trim', explode(',', $udc_list)), static function (string $udc) use ($exclude): bool {
        if ($udc === '') {
            return false;
        }
        foreach ($exclude as $blocked) {
            if (strcasecmp($udc, $blocked) === 0) {
                return false;
            }
        }

        return true;
    }));

    return implode(',', array_unique($parts));
}

/**
 * Pick designated_udc entries that belong to the given PENRO office when designated_office is CSV-aligned.
 */
function voucher_pick_designated_udcs_for_office(string $designated_udc, string $designated_office, string $penro_office): string
{
    $udcs = array_values(array_filter(array_map('trim', explode(',', $designated_udc)), static fn(string $v): bool => $v !== ''));
    if ($udcs === []) {
        return '';
    }

    $offices = array_map('trim', explode(',', $designated_office));
    $penro_office = trim($penro_office);
    if ($penro_office === '' || count($offices) <= 1) {
        return implode(',', array_unique($udcs));
    }

    $picked = [];
    foreach ($offices as $i => $off) {
        if (strcasecmp($off, $penro_office) !== 0) {
            continue;
        }
        if (isset($udcs[$i]) && $udcs[$i] !== '') {
            $picked[] = $udcs[$i];
        } elseif (count($udcs) === 1) {
            // Single assignee shared across multiple listed offices (e.g. Liaison Officer per CENRO).
            $picked[] = $udcs[0];
        }
    }

    if ($picked !== []) {
        return implode(',', array_values(array_unique($picked)));
    }

    return implode(',', array_unique($udcs));
}

/**
 * Keep UDCs that exist in user_group for the given office (cross-check after designation_limit).
 */
function voucher_filter_udcs_by_user_group_office(object $pdo, string $udc_list, string $office): string
{
    $office = trim($office);
    $udcs = array_values(array_filter(array_map('trim', explode(',', $udc_list)), static fn(string $v): bool => $v !== ''));
    if ($udcs === []) {
        return '';
    }

    $sql = "SELECT udc FROM user_group WHERE udc = :udc AND TRIM(udc) <> ''";
    if ($office !== '') {
        $sql .= ' AND office = :office';
    }
    $sql .= ' LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $validated = [];
    foreach ($udcs as $udc) {
        $stmt->bindValue(':udc', $udc, PDO::PARAM_STR);
        if ($office !== '') {
            $stmt->bindValue(':office', $office, PDO::PARAM_STR);
        }
        $stmt->execute();
        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
            $validated[] = $udc;
        }
    }

    return implode(',', array_values(array_unique($validated)));
}

/**
 * Pick designated_udc for a designation/office pair, validated in user_group.
 */
function voucher_designation_limit_receiver_udcs_for_office(
    object $pdo,
    string $designation,
    string $office
): string {
    $designation = trim($designation);
    $office = trim($office);
    if ($designation === '') {
        return '';
    }

    $limitStmt = $pdo->prepare(
        'SELECT designated_udc, designated_office FROM designation_limit
         WHERE LOWER(TRIM(designation)) = LOWER(TRIM(:designation)) LIMIT 1'
    );
    $limitStmt->bindValue(':designation', $designation, PDO::PARAM_STR);
    $limitStmt->execute();
    $limitRow = $limitStmt->fetch(PDO::FETCH_ASSOC);
    if (!$limitRow) {
        return '';
    }

    $designated_udc = (string) ($limitRow['designated_udc'] ?? '');
    $designated_office = (string) ($limitRow['designated_office'] ?? '');

    $picked = voucher_pick_designated_udcs_for_office($designated_udc, $designated_office, $office);
    // Extra UDCs beyond the designated_office CSV (e.g. 5 UDCs, 3 offices) resolve via user_group.office.
    $officeMatched = voucher_filter_udcs_by_user_group_office($pdo, $designated_udc, $office);

    $merged = [];
    foreach (
        array_merge(
            array_filter(array_map('trim', explode(',', $picked))),
            array_filter(array_map('trim', explode(',', $officeMatched)))
        ) as $udc
    ) {
        if ($udc !== '') {
            $merged[$udc] = $udc;
        }
    }

    return implode(',', array_values($merged));
}

/**
 * Resolve receiver_udc for a forward/return target (designation, section label, or UDC).
 * Uses designation_limit (same as voucher_receiving forward) then user_group fallbacks.
 */
function voucher_resolve_receiver_udc_for_destination(
    object $pdo,
    string $destination,
    string $penro_office,
    string $exclude_udc = ''
): string {
    $destination = trim($destination);
    $penro_office = trim($penro_office);
    $exclude_udc = trim($exclude_udc);
    if ($destination === '') {
        return '';
    }

    $finalize = static function (string $resolved) use ($exclude_udc): string {
        return voucher_udcs_excluding($resolved, $exclude_udc);
    };

    $candidates = [$destination];
    $mapped = voucher_tracking_forward_target_from_section($pdo, $destination);
    if (($mapped['designation'] ?? '') !== '' && !in_array($mapped['designation'], $candidates, true)) {
        $candidates[] = trim((string) $mapped['designation']);
    }

    $limitStmt = $pdo->prepare(
        'SELECT designated_udc, designated_office FROM designation_limit
         WHERE LOWER(TRIM(designation)) = LOWER(TRIM(:designation)) LIMIT 1'
    );

    foreach ($candidates as $candidate) {
        if ($penro_office !== '') {
            $designated = voucher_designation_limit_receiver_udcs_for_office($pdo, $candidate, $penro_office);
            if ($designated !== '') {
                $resolved = $finalize($designated);
                if ($resolved !== '') {
                    return $resolved;
                }
            }
        }

        $limitStmt->bindValue(':designation', $candidate, PDO::PARAM_STR);
        $limitStmt->execute();
        $limitRow = $limitStmt->fetch(PDO::FETCH_ASSOC);
        if (!$limitRow) {
            continue;
        }

        $listedOffices = array_values(array_filter(
            array_map('trim', explode(',', (string) ($limitRow['designated_office'] ?? ''))),
            static fn(string $office): bool => $office !== '' && strcasecmp($office, 'None') !== 0
        ));
        foreach ($listedOffices as $listedOffice) {
            if ($penro_office !== '' && strcasecmp($listedOffice, $penro_office) === 0) {
                continue;
            }
            $designated = voucher_designation_limit_receiver_udcs_for_office($pdo, $candidate, $listedOffice);
            if ($designated !== '') {
                $resolved = $finalize($designated);
                if ($resolved !== '') {
                    return $resolved;
                }
            }
        }
    }

    if ($penro_office !== '') {
        $udcStmt = $pdo->prepare(
            "SELECT udc FROM user_group
             WHERE udc = :dest AND office = :office AND TRIM(udc) <> ''
             LIMIT 1"
        );
        $udcStmt->bindValue(':dest', $destination, PDO::PARAM_STR);
        $udcStmt->bindValue(':office', $penro_office, PDO::PARAM_STR);
        $udcStmt->execute();
        $udcRow = $udcStmt->fetch(PDO::FETCH_ASSOC);
        if ($udcRow && trim((string) ($udcRow['udc'] ?? '')) !== '') {
            $resolved = $finalize(trim((string) $udcRow['udc']));
            if ($resolved !== '') {
                return $resolved;
            }
        }

        $groupStmt = $pdo->prepare(
            "SELECT udc FROM user_group
             WHERE office = :office AND TRIM(udc) <> ''
               AND (
                    section = :dest_section
                    OR FIND_IN_SET(:dest_designation, designation) > 0
                    OR FIND_IN_SET(:dest_designation_spaced, REPLACE(designation, ', ', ',')) > 0
               )"
        );
        foreach ($candidates as $candidate) {
            $groupStmt->bindValue(':office', $penro_office, PDO::PARAM_STR);
            $groupStmt->bindValue(':dest_section', $candidate, PDO::PARAM_STR);
            $groupStmt->bindValue(':dest_designation', $candidate, PDO::PARAM_STR);
            $groupStmt->bindValue(':dest_designation_spaced', $candidate, PDO::PARAM_STR);
            $groupStmt->execute();
            $udcs = [];
            while ($row = $groupStmt->fetch(PDO::FETCH_ASSOC)) {
                $udc = trim((string) ($row['udc'] ?? ''));
                if ($udc !== '') {
                    $udcs[] = $udc;
                }
            }
            if ($udcs !== []) {
                $resolved = $finalize(implode(',', array_values(array_unique($udcs))));
                if ($resolved !== '') {
                    return $resolved;
                }
            }
        }
    }

    $fallbackStmt = $pdo->prepare(
        "SELECT udc FROM user_group
         WHERE TRIM(udc) <> ''
           AND (
                section = :dest_section
                OR FIND_IN_SET(:dest_designation, designation) > 0
                OR FIND_IN_SET(:dest_designation_spaced, REPLACE(designation, ', ', ',')) > 0
           )"
    );
    foreach ($candidates as $candidate) {
        $fallbackStmt->bindValue(':dest_section', $candidate, PDO::PARAM_STR);
        $fallbackStmt->bindValue(':dest_designation', $candidate, PDO::PARAM_STR);
        $fallbackStmt->bindValue(':dest_designation_spaced', $candidate, PDO::PARAM_STR);
        $fallbackStmt->execute();
        $udcs = [];
        while ($row = $fallbackStmt->fetch(PDO::FETCH_ASSOC)) {
            $udc = trim((string) ($row['udc'] ?? ''));
            if ($udc !== '') {
                $udcs[] = $udc;
            }
        }
        if ($udcs !== []) {
            $resolved = $finalize(implode(',', array_values(array_unique($udcs))));
            if ($resolved !== '') {
                return $resolved;
            }
        }
    }

    return '';
}

/**
 * Logged-in user's office from session (trimmed).
 */
function voucher_logged_user_office(): string
{
    return trim((string) ($_SESSION['logged_user_office'] ?? ''));
}

/**
 * Logged-in user's designations as a trimmed list.
 *
 * @return list<string>
 */
function voucher_logged_user_designations(): array
{
    return array_values(array_filter(array_map(
        'trim',
        explode(',', (string) ($_SESSION['logged_user_designation'] ?? ''))
    ), static fn(string $value): bool => $value !== ''));
}

/**
 * Whether the user has a specific designation (case-insensitive).
 *
 * @param list<string> $designations
 */
function voucher_user_has_designation(array $designations, string $needle): bool
{
    $needle = trim($needle);
    if ($needle === '') {
        return false;
    }

    foreach ($designations as $designation) {
        if (strcasecmp(trim($designation), $needle) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the logged-in user belongs to a downstream voucher processing unit
 * (Planning, ICU, Budget, Accounting, Cashiers, etc.).
 *
 * @param list<string> $designations
 */
function voucher_user_is_process_unit_member(array $designations): bool
{
    foreach (voucher_tracking_dashboard_sections() as $section) {
        if (voucher_user_has_designation($designations, $section)) {
            return true;
        }
    }

    foreach (['Processor', 'Accountant III', 'Budget Officer', 'ICU'] as $role) {
        if (voucher_user_has_designation($designations, $role)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether the user may unlock payee on salary/locked voucher types.
 *
 * @param list<string> $designations
 */
function voucher_user_can_unlock_payee(array $designations): bool
{
    foreach (
        [
            'System Admin',
            'Accounting Unit',
            'Accountant III',
            'Cashiers Unit',
        ] as $role
    ) {
        if (voucher_user_has_designation($designations, $role)) {
            return true;
        }
    }

    return false;
}

/**
 * Resolve which office should be used when routing to a designation.
 * Prefers the logged user's office when registered, otherwise the first
 * designation_limit office that has an assigned UDC.
 */
function voucher_resolve_office_for_designation_route(object $pdo, string $designation, string $logged_user_office): string
{
    $logged_user_office = trim($logged_user_office);
    $designation = trim($designation);
    if ($designation === '') {
        return $logged_user_office;
    }

    if ($logged_user_office !== '' && voucher_designation_limit_office_registered($pdo, $logged_user_office, $designation)) {
        return $logged_user_office;
    }

    $stmt = $pdo->prepare(
        'SELECT designated_office, designated_udc FROM designation_limit
         WHERE LOWER(TRIM(designation)) = LOWER(TRIM(:designation))
         LIMIT 1'
    );
    $stmt->bindValue(':designation', $designation, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $logged_user_office;
    }

    $offices = array_values(array_filter(
        array_map('trim', explode(',', (string) ($row['designated_office'] ?? ''))),
        static fn(string $office): bool => $office !== '' && strcasecmp($office, 'None') !== 0
    ));
    $udcs = array_map('trim', explode(',', (string) ($row['designated_udc'] ?? '')));

    foreach ($offices as $i => $office) {
        if (trim((string) ($udcs[$i] ?? '')) !== '') {
            return $office;
        }
    }

    if ($offices !== []) {
        return $offices[0];
    }

    return $logged_user_office;
}

/**
 * Resolve ICU receiver for Liaison Officer forwards.
 *
 * @return array{receiver_udc: string, forwarded_to: string, office_to: string, temp_errors: array<string, string>}
 */
function voucher_forward_liaison_icu_receiver(object $pdo, string $logged_user_office): array
{
    require_once __DIR__ . '/utilities_office_helper.inc.php';
    utilities_office_ensure_schema($pdo);

    $targetTo = 'ICU';
    $processingOffice = utilities_office_liaison_forward_processing_office($pdo, $logged_user_office);
    $officeTo = voucher_resolve_office_for_designation_route(
        $pdo,
        $targetTo,
        $processingOffice !== '' ? $processingOffice : $logged_user_office
    );
    $resolved = voucher_forward_receiver_udcs_for_designation($pdo, $targetTo, $officeTo);

    return [
        'receiver_udc' => $resolved['receiver_udc'],
        'forwarded_to' => $resolved['forwarded_to'],
        'office_to' => $officeTo,
        'temp_errors' => $resolved['temp_errors'],
    ];
}

/**
 * Office where a Liaison Officer should receive encoder forwards.
 */
function voucher_encoder_liaison_route_office(object $pdo, string $encoder_office): string
{
    require_once __DIR__ . '/utilities_office_helper.inc.php';
    utilities_office_ensure_schema($pdo);

    $routeOffice = utilities_office_encoder_liaison_office($pdo, $encoder_office);
    if ($routeOffice !== '') {
        return $routeOffice;
    }

    return trim($encoder_office);
}

/**
 * Whether an office value appears in a designated_office CSV list.
 */
function voucher_designation_limit_office_matches(string $designated_office, string $office): bool
{
    $office = trim($office);
    if ($office === '') {
        return false;
    }

    foreach (array_map('trim', explode(',', $designated_office)) as $listedOffice) {
        if ($listedOffice !== '' && strcasecmp($listedOffice, $office) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * Whether a designation_limit row lists the given office in designated_office.
 */
function voucher_designation_limit_office_registered(object $pdo, string $office, string $designation): bool
{
    $office = trim($office);
    $designation = trim($designation);
    if ($office === '' || $designation === '') {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT designated_office FROM designation_limit
         WHERE LOWER(TRIM(designation)) = LOWER(TRIM(:designation))
         LIMIT 1'
    );
    $stmt->bindValue(':designation', $designation, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }

    return voucher_designation_limit_office_matches((string) ($row['designated_office'] ?? ''), $office);
}

/**
 * Resolve receiver_udc when the destination designation supports the logged user's office.
 *
 * @return array{receiver_udc: string, temp_errors: array<string, string>}
 */
function voucher_resolve_receiver_for_designation_at_office(object $pdo, string $designation, string $logged_user_office): array
{
    $designation = trim($designation);
    $logged_user_office = trim($logged_user_office);
    if ($designation === '' || $logged_user_office === '') {
        return ['receiver_udc' => '', 'temp_errors' => []];
    }

    if (!voucher_designation_limit_office_registered($pdo, $logged_user_office, $designation)) {
        return ['receiver_udc' => '', 'temp_errors' => []];
    }

    return voucher_forward_receiver_udcs_for_designation($pdo, $designation, $logged_user_office);
}

/**
 * Look up a payee within a specific office.
 *
 * @return array{found: bool, udc: string}
 */
function voucher_lookup_payee_at_office(object $pdo, string $payee, string $office): array
{
    $payee = trim($payee);
    $office = trim($office);
    if ($payee === '' || $office === '') {
        return ['found' => false, 'udc' => ''];
    }

    $stmt = $pdo->prepare(
        "SELECT udc FROM user_group
         WHERE office = :office
           AND TRIM(CONCAT(COALESCE(emp_fn,''), ' ', COALESCE(emp_mi,''), ' ', COALESCE(emp_ln,''))) = :payee
         LIMIT 1"
    );
    $stmt->bindValue(':office', $office, PDO::PARAM_STR);
    $stmt->bindValue(':payee', $payee, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['found' => false, 'udc' => ''];
    }

    return [
        'found' => true,
        'udc' => trim((string) ($row['udc'] ?? '')),
    ];
}

/**
 * Look up a payee's UDC within a specific office.
 */
function voucher_lookup_payee_udc_at_office(object $pdo, string $payee, string $office): string
{
    return voucher_lookup_payee_at_office($pdo, $payee, $office)['udc'];
}

function voucher_type_is_engp(string $voucher_type): bool
{
    $voucher_type = trim($voucher_type);
    if ($voucher_type === '') {
        return false;
    }

    // Matches eNGP, e-NGP, e-NGP Retention, e-NGP Seedling Production & MP, etc.
    if (preg_match('/e-?\s*ngp/i', $voucher_type)) {
        return true;
    }

    $collapsed = strtolower(preg_replace('/[^a-z0-9]+/i', '', $voucher_type) ?? '');

    return str_starts_with($collapsed, 'engp');
}

/** Voucher types configured for direct forward routing (Special Access utility). */
function voucher_type_has_special_access(object $pdo, string $voucher_type): bool
{
    return voucher_special_access_forward_targets($pdo, $voucher_type) !== [];
}

/**
 * Direct forward designation from Special Access utility (empty when none).
 */
function voucher_special_access_forward_target(object $pdo, string $voucher_type): string
{
    $targets = voucher_special_access_forward_targets($pdo, $voucher_type);

    return $targets[0] ?? '';
}

/**
 * All active direct-forward destinations for a voucher type.
 *
 * @return list<string>
 */
function voucher_special_access_forward_targets(object $pdo, string $voucher_type): array
{
    if (!voucher_type_is_configured($voucher_type)) {
        return [];
    }

    require_once __DIR__ . '/utilities_special_access_helper.inc.php';
    utilities_special_access_ensure_schema($pdo);

    return utilities_special_access_resolve_targets($pdo, $voucher_type);
}

/** Whether a voucher type string is non-empty (guards special-access lookups). */
function voucher_type_is_configured(string $voucher_type): bool
{
    return trim($voucher_type) !== '';
}

/**
 * Resolve special-access forward destination from configured rules (empty when not applicable).
 *
 * @return array{target: string, errors: array<string, string>}
 */
function voucher_forward_resolve_special_access_target(
    object $pdo,
    string $voucher_type,
    string $picked_designation
): array {
    if (!voucher_type_has_special_access($pdo, $voucher_type)) {
        return ['target' => '', 'errors' => []];
    }

    require_once __DIR__ . '/utilities_special_access_helper.inc.php';

    $targets = voucher_special_access_forward_targets($pdo, $voucher_type);
    if ($targets === []) {
        return ['target' => '', 'errors' => []];
    }

    if (count($targets) === 1) {
        return ['target' => $targets[0], 'errors' => []];
    }

    $picked = utilities_special_access_normalize_value($picked_designation);
    if ($picked !== '' && in_array($picked, $targets, true)) {
        return ['target' => $picked, 'errors' => []];
    }

    return [
        'target' => '',
        'errors' => ['special_access_target' => 'Please select a forward destination.'],
    ];
}

/**
 * First encoder forward hop from voucher.php (excludes return re-forward).
 *
 * Priority:
 * 1. Special Access rules (voucher_special_access in Routing utilities) when configured for the type
 * 2. Liaison Officer user → ICU at the processing office
 * 3. Sub-office encoder → Liaison Officer (liaison forwards to ICU on the next hop)
 * 4. e-NGP (not direct-to-accounting special access) → TSD-ENGP at the processing office
 * 5. Processing office encoder → first hop of voucher-type flow (if configured) or Processing office flow
 *
 * @param list<string> $user_designations
 * @return array{receiver_udc: string, forwarded_to: string, office_to: string, target_to: string, temp_errors: array<string, string>}
 */
function voucher_forward_resolve_encoder_route(
    object $pdo,
    string $voucher_type,
    string $encoder_office,
    string $logged_user_office,
    string $sender_udc,
    string $picked_special_access_designation,
    array $user_designations
): array {
    $empty = [
        'receiver_udc' => '',
        'forwarded_to' => '',
        'office_to' => '',
        'target_to' => '',
        'temp_errors' => [],
    ];

    if (voucher_type_has_special_access($pdo, $voucher_type)) {
        $specialAccess = voucher_forward_resolve_special_access_target(
            $pdo,
            $voucher_type,
            $picked_special_access_designation
        );
        if ($specialAccess['errors'] !== []) {
            return array_merge($empty, ['temp_errors' => $specialAccess['errors']]);
        }
        if ($specialAccess['target'] !== '') {
            $target_to = $specialAccess['target'];
            $office_to = voucher_resolve_office_for_designation_route($pdo, $target_to, $encoder_office);
            $resolved = voucher_forward_receiver_udcs_for_designation($pdo, $target_to, $office_to, $sender_udc);

            return [
                'receiver_udc' => $resolved['receiver_udc'],
                'forwarded_to' => $resolved['forwarded_to'],
                'office_to' => $office_to,
                'target_to' => $target_to,
                'temp_errors' => $resolved['temp_errors'],
            ];
        }
    }

    if (voucher_user_has_designation($user_designations, 'Liaison Officer')) {
        $resolved = voucher_forward_liaison_icu_receiver($pdo, $logged_user_office);

        return [
            'receiver_udc' => $resolved['receiver_udc'],
            'forwarded_to' => $resolved['forwarded_to'],
            'office_to' => $resolved['office_to'],
            'target_to' => 'ICU',
            'temp_errors' => $resolved['temp_errors'],
        ];
    }

    if (voucher_encoder_forwards_to_liaison_first($pdo, $encoder_office)) {
        $target_to = 'Liaison Officer';
        $liaisonOffice = voucher_encoder_liaison_route_office($pdo, $encoder_office);
        $office_to = voucher_resolve_office_for_designation_route($pdo, $target_to, $liaisonOffice);
        $resolved = voucher_forward_receiver_udcs_for_designation($pdo, $target_to, $office_to, $sender_udc);

        return [
            'receiver_udc' => $resolved['receiver_udc'],
            'forwarded_to' => $resolved['forwarded_to'],
            'office_to' => $office_to,
            'target_to' => $target_to,
            'temp_errors' => $resolved['temp_errors'],
        ];
    }

    if (
        voucher_type_is_engp($voucher_type)
        && !voucher_special_access_routes_to_accounting($pdo, $voucher_type)
    ) {
        $target_to = 'TSD-ENGP';
        $office_to = voucher_resolve_office_for_designation_route($pdo, $target_to, $encoder_office);
        $resolved = voucher_forward_receiver_udcs_for_designation($pdo, $target_to, $office_to, $sender_udc);

        return [
            'receiver_udc' => $resolved['receiver_udc'],
            'forwarded_to' => $resolved['forwarded_to'],
            'office_to' => $office_to,
            'target_to' => $target_to,
            'temp_errors' => $resolved['temp_errors'],
        ];
    }

    $encoderForwardTarget = voucher_forward_encoder_default_target($pdo, $encoder_office, $voucher_type);
    if ($encoderForwardTarget !== '') {
        $target_to = $encoderForwardTarget;
        $office_to = voucher_resolve_office_for_designation_route($pdo, $target_to, $encoder_office);
        $resolved = voucher_forward_receiver_udcs_for_designation($pdo, $target_to, $office_to, $sender_udc);

        return [
            'receiver_udc' => $resolved['receiver_udc'],
            'forwarded_to' => $resolved['forwarded_to'],
            'office_to' => $office_to,
            'target_to' => $target_to,
            'temp_errors' => $resolved['temp_errors'],
        ];
    }

    return $empty;
}

/**
 * Sub-offices configured in Routing utilities (system_offices) forward to Liaison Officer first.
 */
function voucher_encoder_forwards_to_liaison_first(object $pdo, string $encoder_office): bool
{
    $encoder_office = trim($encoder_office);
    if ($encoder_office === '') {
        return false;
    }

    require_once __DIR__ . '/utilities_office_helper.inc.php';
    utilities_office_ensure_schema($pdo);

    return utilities_office_encoder_requires_liaison_first($pdo, $encoder_office);
}

function voucher_tracking_normalize_process_history(?string $value): string
{
    if ($value === null) {
        return '';
    }
    $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
    $value = preg_replace('/\\\\n/', "\n", $value) ?? $value;

    return trim($value);
}

/**
 * Stored process_history line: NAME | action | section | office.
 */
function voucher_tracking_build_stored_history_line(
    object $pdo,
    string $action_by,
    string $action,
    string $action_from,
    string $office_from,
    string $office_to = ''
): string {
    $historySection = voucher_tracking_resolve_action_from_for_history($pdo, $action_by, $action_from);
    $historyOffice = voucher_tracking_resolve_office_for_history($pdo, $action_by, $office_from, $office_to);

    return trim($action_by) . ' | ' . trim($action) . ' | ' . trim($historySection) . ' | ' . trim($historyOffice);
}

/**
 * Append one history line. A repeated last line is left as-is.
 */
function voucher_tracking_stack_process_history(string $base, string $line): string
{
    $base = voucher_tracking_normalize_process_history($base);
    $line = trim($line);
    if ($line === '' || trim(str_replace('|', '', $line)) === '') {
        return $base;
    }
    if ($base === '') {
        return $line;
    }

    $lines = preg_split('/\n/', $base) ?: [];
    $last = trim((string) end($lines));
    if ($last === $line) {
        return $base;
    }

    return $base . "\n" . $line;
}

/**
 * History through the latest action log. Tracking is used when that row has none.
 */
function voucher_tracking_previous_action_history(object $pdo, string $processing_no): string
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return '';
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT process_history
             FROM voucher_action_logs
             WHERE processing_no = :processing_no
             ORDER BY datetime_action DESC, id DESC
             LIMIT 1'
        );
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $fromLog = voucher_tracking_normalize_process_history((string) $stmt->fetchColumn());
        if ($fromLog !== '') {
            return $fromLog;
        }
    } catch (PDOException) {
        // process_history may be absent on a partial install.
    }

    return voucher_tracking_normalize_process_history(
        (string) (voucher_tracking_fetch_process_history($pdo, $processing_no) ?? '')
    );
}

/**
 * Stack through this action. Pass $base when the caller already replaced tracking
 * (retract resets it to the encode line before the retract log is written).
 */
function voucher_tracking_compose_action_process_history(
    object $pdo,
    string $processing_no,
    string $action,
    string $action_by,
    string $action_from,
    string $office_from,
    string $office_to = '',
    ?string $base = null
): string {
    $line = voucher_tracking_build_stored_history_line(
        $pdo,
        $action_by,
        $action,
        $action_from,
        $office_from,
        $office_to
    );
    $baseHistory = $base !== null
        ? voucher_tracking_normalize_process_history($base)
        : voucher_tracking_previous_action_history($pdo, $processing_no);

    return voucher_tracking_stack_process_history($baseHistory, $line);
}

/**
 * Copy one full stack onto voucher_tracking and the queue tables that already
 * have this processing number. Action-log rows are not rewritten here: each row
 * keeps the stack through its own action.
 */
function voucher_tracking_sync_stacked_process_history(object $pdo, string $processing_no, string $history): void
{
    $processing_no = trim($processing_no);
    $history = voucher_tracking_normalize_process_history($history);
    if ($processing_no === '' || $history === '') {
        return;
    }

    $tables = [
        'voucher_tracking',
        'voucher_archives',
        'voucher_incoming',
        'voucher_receiving',
        'voucher_sent',
        'voucher_temp',
        'vouchers',
    ];

    foreach ($tables as $table) {
        try {
            $existsStmt = $pdo->prepare(
                "SELECT 1 FROM `{$table}` WHERE processing_no = :processing_no LIMIT 1"
            );
            $existsStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
            $existsStmt->execute();
            if ($existsStmt->fetchColumn() === false) {
                continue;
            }

            $updateStmt = $pdo->prepare(
                "UPDATE `{$table}`
                 SET process_history = :process_history
                 WHERE processing_no = :processing_no"
            );
            $updateStmt->bindValue(':process_history', $history, PDO::PARAM_STR);
            $updateStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
            $updateStmt->execute();
        } catch (PDOException) {
            // Table or process_history column may be absent on partial installs.
        }
    }
}

/**
 * Build one display-oriented process-history line from an action log row.
 * Format: NAME | ACTION | SECTION | OFFICE | DATETIME
 *
 * @param array<string, mixed> $row
 */
function voucher_tracking_build_display_history_line_from_log(array $row): string
{
    return trim((string) ($row['action_by'] ?? '')) . ' | '
        . trim((string) ($row['action'] ?? '')) . ' | '
        . trim((string) ($row['action_from'] ?? '')) . ' | '
        . trim((string) ($row['office_from'] ?? '')) . ' | '
        . trim((string) ($row['datetime_action'] ?? ''));
}

/**
 * @param list<string> $processingNos
 * @return array<string, list<string>>
 */
function voucher_tracking_fetch_display_history_map(PDO $pdo, array $processingNos): array
{
    $processingNos = array_values(array_unique(array_filter(array_map(
        static fn($pn): string => trim((string) $pn),
        $processingNos
    ))));

    if ($processingNos === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($processingNos), '?'));
    $sql = '
        SELECT processing_no, action_by, action, action_from, office_from, datetime_action
        FROM voucher_action_logs
        WHERE processing_no IN (' . $placeholders . ')
        ORDER BY processing_no ASC, datetime_action ASC, id ASC
    ';

    $stmt = $pdo->prepare($sql);
    foreach ($processingNos as $index => $processingNo) {
        $stmt->bindValue($index + 1, $processingNo, PDO::PARAM_STR);
    }
    $stmt->execute();

    $map = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $processingNo = trim((string) ($row['processing_no'] ?? ''));
        if ($processingNo === '') {
            continue;
        }

        $line = voucher_tracking_build_display_history_line_from_log($row);
        if (trim(str_replace('|', '', $line)) === '') {
            continue;
        }

        if (!isset($map[$processingNo])) {
            $map[$processingNo] = [];
        }
        $map[$processingNo][] = $line;
    }

    return $map;
}

function voucher_tracking_process_history_for_display(
    PDO $pdo,
    string $processing_no,
    string $fallback = '',
    ?array $prefetchedMap = null
): string {
    $processing_no = trim($processing_no);
    $fallback = voucher_tracking_normalize_process_history($fallback);

    if ($processing_no === '') {
        return $fallback;
    }

    $map = $prefetchedMap ?? voucher_tracking_fetch_display_history_map($pdo, [$processing_no]);
    $lines = $map[$processing_no] ?? [];

    if ($lines !== []) {
        return implode("\n", $lines);
    }

    return $fallback;
}

/**
 * @param list<array<string, mixed>> $entries
 * @return list<array<string, mixed>>
 */
function voucher_tracking_attach_display_process_history(PDO $pdo, array $entries): array
{
    if ($entries === []) {
        return $entries;
    }

    $processingNos = [];
    foreach ($entries as $entry) {
        $pn = trim((string) ($entry['processing_no'] ?? ''));
        if ($pn !== '') {
            $processingNos[] = $pn;
        }
    }

    $map = voucher_tracking_fetch_display_history_map($pdo, $processingNos);
    foreach ($entries as $index => $entry) {
        $pn = trim((string) ($entry['processing_no'] ?? ''));
        $entries[$index]['process_history_display'] = voucher_tracking_process_history_for_display(
            $pdo,
            $pn,
            (string) ($entry['process_history'] ?? ''),
            $map
        );
    }

    return $entries;
}

/**
 * @return list<array{name: string, action: string, section: string, office: string}>
 */
function voucher_tracking_parse_process_history_lines(string $value): array
{
    $value = voucher_tracking_normalize_process_history($value);
    if ($value === '') {
        return [];
    }

    $parsed = [];
    foreach (preg_split('/\n/', $value) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '|')) {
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

function voucher_tracking_offices_match(string $left, string $right): bool
{
    $left = trim($left);
    $right = trim($right);
    if ($left === '' || $right === '') {
        return false;
    }

    return strcasecmp($left, $right) === 0;
}

/**
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_tracking_history_origin_office(array $lines): string
{
    foreach ($lines as $line) {
        if (stripos($line['action'], 'Encoded By') !== false) {
            return trim($line['office']);
        }
    }

    return trim((string) ($lines[0]['office'] ?? ''));
}

/**
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_tracking_history_has_planning_receive(array $lines): bool
{
    foreach ($lines as $line) {
        if (stripos($line['action'], 'Received by') === false) {
            continue;
        }
        if (voucher_tracking_normalize_section_label($line['section']) === 'Planning Section') {
            return true;
        }
    }

    return false;
}

/**
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_tracking_history_has_budget_receive(array $lines): bool
{
    foreach ($lines as $line) {
        if (stripos($line['action'], 'Received by') === false) {
            continue;
        }
        if (voucher_tracking_normalize_section_label($line['section']) === 'Budget Unit') {
            return true;
        }
    }

    return false;
}

/**
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_tracking_history_has_tsd_engp_receive(array $lines): bool
{
    foreach ($lines as $line) {
        if (stripos($line['action'], 'Received by') === false) {
            continue;
        }

        $section = voucher_tracking_normalize_section_label($line['section']);
        if ($section === 'TSD-ENGP') {
            return true;
        }

        $rawSection = strtoupper(trim($line['section']));
        if (in_array($rawSection, ['TSD', 'ENGP FOCAL PERSON'], true)) {
            return true;
        }
    }

    return false;
}

/** Whether special-access routing sends the voucher directly to accounting roles. */
function voucher_special_access_routes_to_accounting(object $pdo, string $voucher_type): bool
{
    if (!voucher_type_has_special_access($pdo, $voucher_type)) {
        return false;
    }

    $target = voucher_special_access_forward_target($pdo, $voucher_type);
    if ($target === '') {
        return false;
    }

    $normalized = voucher_tracking_normalize_section_label($target);

    return in_array($normalized, ['Accounting Unit', 'Processor', 'Accountant III'], true)
        || in_array($target, ['Accounting Unit', 'Processor', 'Accountant III'], true);
}

/**
 * e-NGP special-access routing that stops at TSD-ENGP before accounting (encoder → TSD-ENGP → accounting).
 */
function voucher_special_access_routes_via_tsd_engp(object $pdo, string $voucher_type): bool
{
    if (!voucher_type_has_special_access($pdo, $voucher_type)) {
        return false;
    }

    if (!voucher_type_is_engp($voucher_type) || voucher_special_access_routes_to_accounting($pdo, $voucher_type)) {
        return false;
    }

    foreach (voucher_special_access_forward_targets($pdo, $voucher_type) as $target) {
        if (voucher_tracking_normalize_section_label($target) === 'TSD-ENGP') {
            return true;
        }
    }

    return false;
}

/**
 * Planning/Budget have received the voucher, direct special-access to accounting,
 * or e-NGP has completed the TSD-ENGP hop.
 */
function voucher_forwarding_upstream_routing_complete(
    object $pdo,
    string $voucher_type,
    string $process_history
): bool {
    if (voucher_special_access_routes_to_accounting($pdo, $voucher_type)) {
        return true;
    }

    $lines = voucher_tracking_parse_process_history_lines($process_history);

    if (voucher_special_access_routes_via_tsd_engp($pdo, $voucher_type)) {
        return voucher_tracking_history_has_tsd_engp_receive($lines);
    }

    return voucher_tracking_history_has_planning_receive($lines)
        || voucher_tracking_history_has_budget_receive($lines);
}

function voucher_incoming_load_process_history(object $pdo, string $processing_no, string $process_history): string
{
    $process_history = voucher_tracking_normalize_process_history($process_history);
    if ($process_history !== '' || trim($processing_no) === '') {
        return $process_history;
    }

    $histStmt = $pdo->prepare(
        'SELECT process_history FROM voucher_incoming WHERE processing_no = :processing_no LIMIT 1'
    );
    $histStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $histStmt->execute();
    $histRow = $histStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($histRow)) {
        return '';
    }

    return voucher_tracking_normalize_process_history((string) ($histRow['process_history'] ?? ''));
}

/**
 * Status written to document tracking when a voucher is received on Incoming.
 */
function voucher_incoming_resolve_receive_status(
    array $target,
    string $voucher_type,
    string $process_history,
    object $pdo
): string {
    if (voucher_user_has_designation($target, 'Planning Section')) {
        return 'For Charging';
    }
    if (voucher_user_has_designation($target, 'Budget Unit')) {
        return 'Verifying Availability of Fund and Allotment';
    }
    if (voucher_user_has_designation($target, 'Office of the PENRO')) {
        $next = voucher_processing_office_next_route_step($pdo, 'Office of the PENRO', $process_history, $voucher_type);
        if ($next === 'Cashiers Unit' || voucher_tracking_history_has_post_budget_accounting_receive(
            $pdo,
            voucher_tracking_parse_process_history_lines($process_history)
        )) {
            return 'For Approval of the PENRO';
        }
        if (voucher_processing_office_standard_route_applies($pdo, $voucher_type, $process_history)) {
            return 'For Endorsement of the PENRO';
        }

        return 'For Approval of the PENRO';
    }
    if (voucher_user_has_designation($target, 'Cashiers Unit')) {
        return 'For Preparation of Check, ACIC or LDDAP-ADA';
    }

    $isAccountingRole = voucher_user_has_designation($target, 'Accounting Unit')
        || voucher_user_has_designation($target, 'Processor')
        || voucher_user_has_designation($target, 'Accountant III');
    $isIcu = voucher_user_has_designation($target, 'ICU');

    if ($isIcu || $isAccountingRole) {
        if (voucher_forwarding_upstream_routing_complete($pdo, $voucher_type, $process_history)) {
            return 'Processing the Disbursement Voucher';
        }

        return 'Checking of Requirements';
    }

    return '';
}

function voucher_forwarding_process_action_html(string $processStatus): string
{
    $processEmpty = $processStatus === '' || $processStatus === 'N/A';
    $processProcessing = $processStatus === 'Processing';

    if ($processEmpty) {
        return '<button class="btn voucher-table-action-btn pPop" id="openPopup" name="btn_process" type="button" aria-label="Process" title="Process"><i class="ri-play-circle-line" aria-hidden="true"></i><span>Process</span></button>';
    }
    if ($processProcessing) {
        return '<button class="btn voucher-table-action-btn pPop" id="openPopup" name="btn_process_confirm" type="button" aria-label="Confirm" title="Confirm"><i class="ri-check-line" aria-hidden="true"></i><span>Confirm</span></button>';
    }

    return '';
}

/** e-NGP types that always require DV No. at accounting receive. */
function voucher_type_requires_dv_no_always(string $voucher_type): bool
{
    static $types = [
        'e-NGP Retention',
        'e-NGP Seedling Production & MP',
    ];

    $voucher_type = trim($voucher_type);
    foreach ($types as $type) {
        if (strcasecmp($voucher_type, $type) === 0) {
            return true;
        }
    }

    return false;
}

/** Whether a user_group UDC is registered for a designation in designation_limit. */
function voucher_tracking_designation_limit_includes_udc(object $pdo, string $udc, string $designation): bool
{
    $udc = trim($udc);
    $designation = trim($designation);
    if ($udc === '' || $designation === '') {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT designated_udc FROM designation_limit
         WHERE LOWER(TRIM(designation)) = LOWER(TRIM(:designation))'
    );
    $stmt->bindValue(':designation', $designation, PDO::PARAM_STR);
    $stmt->execute();
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        foreach (array_map('trim', explode(',', (string) ($row['designated_udc'] ?? ''))) as $candidate) {
            if ($candidate !== '' && strcasecmp($candidate, $udc) === 0) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Resolve whether a process_history actor holds a designation using user_group + designation_limit
 * (not the section/unit stored on the history line).
 */
function voucher_tracking_history_actor_has_designation(object $pdo, string $displayName, string $designation): bool
{
    $user = voucher_tracking_lookup_user_by_display_name($pdo, $displayName);
    if ($user === null) {
        return false;
    }

    $udc = trim((string) ($user['udc'] ?? ''));
    if ($udc === '') {
        return false;
    }

    return voucher_tracking_designation_limit_includes_udc($pdo, $udc, $designation);
}

/**
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_tracking_history_has_designation_action(
    object $pdo,
    array $lines,
    string $actionNeedle,
    string $designation
): bool {
    foreach ($lines as $line) {
        if (stripos((string) ($line['action'] ?? ''), $actionNeedle) === false) {
            continue;
        }
        if (voucher_tracking_history_actor_has_designation($pdo, (string) ($line['name'] ?? ''), $designation)) {
            return true;
        }
    }

    return false;
}

/**
 * Cross-office vouchers forwarded by ICU then received by a downstream processing unit
 * (e.g. Budget Unit) require DV at accounting receive.
 *
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_tracking_cross_office_icu_routed_to_processing_unit(object $pdo, array $lines): bool
{
    $downstreamDesignations = [
        'Budget Unit',
        'Planning Section',
        'Conservation & Development Section',
    ];

    $seenIcuForward = false;
    foreach ($lines as $line) {
        $action = (string) ($line['action'] ?? '');
        if (stripos($action, 'Forwarded by') !== false) {
            if (voucher_tracking_history_actor_has_designation($pdo, (string) ($line['name'] ?? ''), 'ICU')) {
                $seenIcuForward = true;
            }
            continue;
        }

        if (!$seenIcuForward || stripos($action, 'Received by') === false) {
            continue;
        }

        foreach ($downstreamDesignations as $designation) {
            if (voucher_tracking_history_actor_has_designation($pdo, (string) ($line['name'] ?? ''), $designation)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Accounting receive requires DV No. based on process_history:
 * - Always for selected e-NGP types.
 * - Same processing office: after upstream routing is complete (Planning or Budget receive, or special-access routing to accounting).
 * - Other offices: after ICU forwards and a downstream processing unit receives.
 */
function voucher_incoming_requires_dv_no(
    object $pdo,
    string $voucher_type,
    string $process_history,
    string $logged_user_office = ''
): bool {
    if (voucher_type_requires_dv_no_always($voucher_type)) {
        return true;
    }

    $lines = voucher_tracking_parse_process_history_lines($process_history);
    if ($lines === []) {
        return false;
    }

    $sameOffice = $logged_user_office !== ''
        && voucher_history_origin_matches_logged_office($process_history, $logged_user_office);

    if ($sameOffice) {
        return voucher_forwarding_upstream_routing_complete($pdo, $voucher_type, $process_history);
    }

    return voucher_tracking_cross_office_icu_routed_to_processing_unit($pdo, $lines);
}

/** Whether process_history shows the voucher was encoded in the logged user's office. */
function voucher_history_origin_matches_logged_office(string $process_history, string $logged_user_office): bool
{
    $lines = voucher_tracking_parse_process_history_lines($process_history);
    if ($lines === []) {
        return false;
    }

    return voucher_tracking_offices_match(
        voucher_tracking_history_origin_office($lines),
        $logged_user_office
    );
}

/**
 * Forwarding workflow uses full in-office actions (Process, Transmit, all forward targets)
 * when encoded in the logged user's office or when the voucher type is e-NGP.
 */
function voucher_forwarding_treat_as_same_office_workflow(
    string $voucher_type,
    string $process_history,
    string $logged_user_office
): bool {
    if (voucher_type_is_engp($voucher_type)) {
        return true;
    }

    return voucher_history_origin_matches_logged_office($process_history, $logged_user_office);
}

/** Origin office from process history, falling back to encoded_from. */
function voucher_processing_office_origin_office(string $process_history, string $encoded_from = ''): string
{
    $lines = voucher_tracking_parse_process_history_lines($process_history);
    foreach ($lines as $line) {
        if (stripos((string) ($line['action'] ?? ''), 'Encoded By') === false) {
            continue;
        }
        $office = trim((string) ($line['office'] ?? ''));
        if ($office !== '') {
            return $office;
        }
    }

    $encoded_from = trim($encoded_from);
    if ($encoded_from !== '') {
        return $encoded_from;
    }

    return voucher_tracking_history_origin_office($lines);
}

/**
 * True when the voucher is on the configured processing-office hop list
 * (processing-office origin or liaison/CENRO origin after it reaches ICU).
 * Special-access skip paths stay unconstrained unless a voucher-type flow exists.
 */
function voucher_processing_office_origin_is_processing_office(
    object $pdo,
    string $process_history,
    string $encoded_from = ''
): bool {
    require_once __DIR__ . '/utilities_office_helper.inc.php';
    $origin = voucher_processing_office_origin_office($process_history, $encoded_from);

    return $origin !== '' && utilities_office_is_processing_encoder_office($pdo, $origin);
}

/**
 * @return list<string>
 */
function voucher_processing_office_route_steps_for_voucher(
    object $pdo,
    string $voucher_type,
    string $process_history,
    string $encoded_from = ''
): array {
    require_once __DIR__ . '/utilities_processing_office_route_helper.inc.php';
    $steps = utilities_processing_office_route_steps_for($pdo, $voucher_type);
    if (voucher_processing_office_origin_is_processing_office($pdo, $process_history, $encoded_from)) {
        return $steps;
    }

    return utilities_processing_office_route_steps_skip_local_planning($steps);
}

function voucher_processing_office_route_flow_label_for_voucher(
    object $pdo,
    string $voucher_type,
    string $process_history,
    string $encoded_from = ''
): string {
    require_once __DIR__ . '/utilities_processing_office_route_helper.inc.php';
    $steps = voucher_processing_office_route_steps_for_voucher(
        $pdo,
        $voucher_type,
        $process_history,
        $encoded_from
    );
    $viaLiaison = !voucher_processing_office_origin_is_processing_office($pdo, $process_history, $encoded_from);

    return utilities_processing_office_route_flow_label_from_steps($steps, $viaLiaison);
}

function voucher_processing_office_standard_route_applies(
    object $pdo,
    string $voucher_type,
    string $process_history,
    string $encoded_from = ''
): bool {
    require_once __DIR__ . '/utilities_voucher_type_route_helper.inc.php';
    $hasTypeRoute = utilities_voucher_type_route_has_steps($pdo, $voucher_type);
    if (!$hasTypeRoute && voucher_type_has_special_access($pdo, $voucher_type)) {
        return false;
    }

    $origin = voucher_processing_office_origin_office($process_history, $encoded_from);

    return $origin !== '';
}

/**
 * Accounting progress after Budget (ICU history lines are also stored as Accounting Unit).
 *
 * Budget Officer actions are often labeled ACCOUNTING, so actor designation is required.
 * Processed/forwarded after Budget also counts — not only Received by.
 */
function voucher_tracking_history_line_is_progress_action(string $action): bool
{
    return stripos($action, 'Received by') !== false
        || stripos($action, 'Processed by') !== false
        || stripos($action, 'Forwarded by') !== false;
}

/**
 * @param array{name?: string, action?: string, section?: string, office?: string} $line
 */
function voucher_tracking_history_line_is_budget_unit(object $pdo, array $line): bool
{
    $name = (string) ($line['name'] ?? '');
    if (
        voucher_tracking_history_actor_has_designation($pdo, $name, 'Budget Unit')
        || voucher_tracking_history_actor_has_designation($pdo, $name, 'Budget Officer')
    ) {
        return true;
    }

    $section = voucher_tracking_normalize_section_label((string) ($line['section'] ?? ''));
    $raw = strtoupper(trim((string) ($line['section'] ?? '')));

    return $section === 'Budget Unit' || in_array($raw, ['BUDGET', 'BUDGET UNIT'], true);
}

/**
 * @param array{name?: string, action?: string, section?: string, office?: string} $line
 */
function voucher_tracking_history_line_is_accounting_unit(object $pdo, array $line): bool
{
    $name = (string) ($line['name'] ?? '');
    if (voucher_tracking_history_line_is_budget_unit($pdo, $line)) {
        return false;
    }

    if (
        voucher_tracking_history_actor_has_designation($pdo, $name, 'Accounting Unit')
        || voucher_tracking_history_actor_has_designation($pdo, $name, 'Processor')
        || voucher_tracking_history_actor_has_designation($pdo, $name, 'Accountant III')
    ) {
        return true;
    }

    $section = voucher_tracking_normalize_section_label((string) ($line['section'] ?? ''));
    $raw = strtoupper(trim((string) ($line['section'] ?? '')));

    return $section === 'Accounting Unit'
        || in_array($raw, ['ACCOUNTING', 'ACCOUNTING UNIT', 'PROCESSOR', 'ACCOUNTANT III'], true);
}

function voucher_tracking_history_has_post_budget_accounting_receive(object $pdo, array $lines): bool
{
    $seenBudget = false;
    foreach ($lines as $line) {
        $action = (string) ($line['action'] ?? '');
        if (!voucher_tracking_history_line_is_progress_action($action)) {
            continue;
        }

        if (voucher_tracking_history_line_is_budget_unit($pdo, $line)) {
            $seenBudget = true;
            continue;
        }

        if ($seenBudget && voucher_tracking_history_line_is_accounting_unit($pdo, $line)) {
            return true;
        }
    }

    return false;
}

/** @return array<string, string> */
function voucher_processing_office_route_role_aliases(): array
{
    return [
        'Planning Section Chief' => 'Planning Section',
        'Budget Officer' => 'Budget Unit',
        'Processor' => 'Accounting Unit',
        'Accountant III' => 'Accounting Unit',
        'Cashier' => 'Cashiers Unit',
        'PENR Officer' => 'Office of the PENRO',
    ];
}

/**
 * @param list<string> $user_designations
 * @param list<string> $steps
 */
function voucher_processing_office_current_route_step(
    object $pdo,
    array $user_designations,
    array $steps,
    string $process_history = ''
): string {
    if ($steps === []) {
        return '';
    }

    $aliases = voucher_processing_office_route_role_aliases();
    $matched = [];
    foreach ($user_designations as $designation) {
        $designation = trim((string) $designation);
        if ($designation === '') {
            continue;
        }
        $mapped = $aliases[$designation] ?? $designation;
        if (in_array($mapped, $steps, true)) {
            $matched[$mapped] = true;
        }
    }

    $matchedSteps = [];
    foreach ($steps as $step) {
        if (isset($matched[$step]) && !in_array($step, $matchedSteps, true)) {
            $matchedSteps[] = $step;
        }
    }

    if ($matchedSteps === []) {
        return '';
    }
    if (count($matchedSteps) === 1) {
        return $matchedSteps[0];
    }

    $lines = voucher_tracking_parse_process_history_lines($process_history);
    for ($m = count($matchedSteps) - 1; $m >= 0; $m--) {
        $step = $matchedSteps[$m];
        if (voucher_processing_office_step_has_actor_progress($pdo, $lines, $step)) {
            return $step;
        }
    }

    $current = $matchedSteps[0];
    foreach ($matchedSteps as $step) {
        $firstIndex = array_search($step, $steps, true);
        if ($firstIndex === false) {
            continue;
        }
        $allPriorsReceived = true;
        $checkedPriors = [];
        for ($i = 0; $i < $firstIndex; $i++) {
            $unit = $steps[$i];
            if (isset($checkedPriors[$unit])) {
                continue;
            }
            $checkedPriors[$unit] = true;
            if (voucher_processing_office_step_has_receive($pdo, $lines, $unit)) {
                continue;
            }
            if (voucher_processing_office_later_route_step_completed($pdo, $lines, $steps, $i)) {
                continue;
            }
            $allPriorsReceived = false;
            break;
        }
        if ($allPriorsReceived) {
            $current = $step;
        }
    }

    return $current;
}

/**
 * True when a later distinct hop already happened (old vouchers skipped a hop such as first PENRO).
 * Units that already appear at or before $fromIndex are ignored — a receive there belongs to the
 * earlier occurrence (e.g. first Office of the PENRO must not mark Budget as skipped).
 *
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 * @param list<string> $steps
 */
function voucher_processing_office_later_route_step_completed(
    object $pdo,
    array $lines,
    array $steps,
    int $fromIndex
): bool {
    $prior = [];
    $count = count($steps);
    if ($fromIndex < 0 || $fromIndex >= $count) {
        return false;
    }

    for ($i = 0; $i <= $fromIndex; $i++) {
        $prior[$steps[$i]] = true;
    }

    $seen = [];
    for ($i = $fromIndex + 1; $i < $count; $i++) {
        $step = $steps[$i];
        if (isset($seen[$step]) || isset($prior[$step])) {
            continue;
        }
        $seen[$step] = true;
        if (voucher_processing_office_step_has_receive($pdo, $lines, $step)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether this route unit has Received/Processed/Forwarded in history.
 * Accounting "Processed by" counts even without a prior Budget hop (returns).
 * A plain ICU/Accounting *receive* does not — that is still the ICU checking hop.
 *
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_processing_office_step_has_actor_progress(object $pdo, array $lines, string $step): bool
{
    $step = trim($step);
    if ($step === '' || $lines === []) {
        return false;
    }

    foreach ($lines as $line) {
        if (!voucher_tracking_history_line_is_progress_action((string) ($line['action'] ?? ''))) {
            continue;
        }

        if ($step === 'Accounting Unit') {
            if (
                voucher_tracking_history_line_is_accounting_unit($pdo, $line)
                && voucher_tracking_action_kind((string) ($line['action'] ?? '')) === 'process'
            ) {
                return true;
            }
            continue;
        }

        if ($step === 'Budget Unit') {
            if (voucher_tracking_history_line_is_budget_unit($pdo, $line)) {
                return true;
            }
            continue;
        }

        if ($step === 'ICU') {
            $rawSection = trim((string) ($line['section'] ?? ''));
            $section = voucher_tracking_normalize_section_label($rawSection);
            if ($section === 'ICU' || strcasecmp($rawSection, 'ICU') === 0) {
                return true;
            }
            continue;
        }

        $section = voucher_tracking_normalize_section_label((string) ($line['section'] ?? ''));
        if ($section === $step) {
            return true;
        }
    }

    return voucher_processing_office_step_has_receive($pdo, $lines, $step);
}

/**
 * @param list<array{name: string, action: string, section: string, office: string}> $lines
 */
function voucher_processing_office_step_has_receive(object $pdo, array $lines, string $step): bool
{
    $step = trim($step);
    if ($step === '') {
        return false;
    }

    $roles = [$step];
    if ($step === 'Accounting Unit') {
        return voucher_tracking_history_has_post_budget_accounting_receive($pdo, $lines);
    } elseif ($step === 'Planning Section') {
        $roles = ['Planning Section', 'Planning Section Chief'];
    } elseif ($step === 'Budget Unit') {
        $roles = ['Budget Unit', 'Budget Officer'];
    } elseif ($step === 'Cashiers Unit') {
        $roles = ['Cashiers Unit', 'Cashier'];
    } elseif ($step === 'Office of the PENRO') {
        $roles = ['Office of the PENRO', 'PENR Officer'];
    }

    foreach ($roles as $role) {
        if (voucher_tracking_history_has_designation_action($pdo, $lines, 'Received by', $role)) {
            return true;
        }
    }

    return false;
}

/**
 * Next hop from Routing utilities (processing office flow). Null when unconstrained.
 */
function voucher_processing_office_next_route_step(
    object $pdo,
    string $current_step,
    string $process_history,
    string $voucher_type = '',
    string $encoded_from = ''
): ?string {
    $steps = voucher_processing_office_route_steps_for_voucher(
        $pdo,
        $voucher_type,
        $process_history,
        $encoded_from
    );
    $current_step = trim($current_step);
    if ($current_step === '' || $steps === []) {
        return null;
    }

    $indices = [];
    foreach ($steps as $index => $step) {
        if ($step === $current_step) {
            $indices[] = $index;
        }
    }
    if ($indices === []) {
        return null;
    }

    $lines = voucher_tracking_parse_process_history_lines($process_history);
    foreach ($indices as $occurrence => $idx) {
        $nextOccurrence = $indices[$occurrence + 1] ?? count($steps);
        $between = [];
        for ($i = $idx + 1; $i < $nextOccurrence; $i++) {
            $between[] = $steps[$i];
        }
        $allReceived = true;
        for ($i = $idx + 1; $i < $nextOccurrence; $i++) {
            $unit = $steps[$i];
            if (voucher_processing_office_step_has_receive($pdo, $lines, $unit)) {
                continue;
            }
            if (voucher_processing_office_later_route_step_completed($pdo, $lines, $steps, $i)) {
                continue;
            }
            $allReceived = false;
            break;
        }
        if (!$allReceived || $between === []) {
            return $steps[$idx + 1] ?? null;
        }
    }

    $last = (int) end($indices);

    return $steps[$last + 1] ?? null;
}

/**
 * Allowed Forward To values for processing-office origin, or null when the role is not constrained.
 *
 * @param list<string> $user_designations
 * @return list<string>|null
 */
function voucher_processing_office_allowed_forward_targets(
    object $pdo,
    array $user_designations,
    string $process_history,
    string $voucher_type = '',
    string $encoded_from = ''
): ?array {
    $steps = voucher_processing_office_route_steps_for_voucher(
        $pdo,
        $voucher_type,
        $process_history,
        $encoded_from
    );
    $current = voucher_processing_office_current_route_step(
        $pdo,
        $user_designations,
        $steps,
        $process_history
    );
    if ($current === '') {
        return null;
    }

    $next = voucher_processing_office_next_route_step(
        $pdo,
        $current,
        $process_history,
        $voucher_type,
        $encoded_from
    );
    if ($next === null || $next === '') {
        return null;
    }

    $targets = [$next];
    $has = static function (string $role) use ($user_designations): bool {
        return voucher_user_has_designation($user_designations, $role);
    };

    if ($current === 'Planning Section' && !$has('Planning Section Chief')) {
        $targets[] = 'Planning Section Chief';
    }
    if ($current === 'Budget Unit') {
        if (!$has('Budget Officer')) {
            $targets[] = 'Budget Officer';
        }
        if (!$has('Accountant III')) {
            $targets[] = 'Accountant III';
        }
    }
    if ($current === 'Accounting Unit') {
        if (!$has('Accountant III')) {
            $targets[] = 'Accountant III';
        }
        foreach (['4HyLy', 'YS9M3', 's1JxV'] as $udc) {
            $targets[] = $udc;
        }
    }

    return array_values(array_unique($targets));
}

function voucher_processing_office_forward_target_is_allowed(
    object $pdo,
    array $user_designations,
    string $process_history,
    string $document_to,
    string $voucher_type = '',
    string $encoded_from = ''
): bool {
    $document_to = trim($document_to);
    if ($document_to === '') {
        return false;
    }

    $allowed = voucher_processing_office_allowed_forward_targets(
        $pdo,
        $user_designations,
        $process_history,
        $voucher_type,
        $encoded_from
    );
    if ($allowed === null) {
        return true;
    }

    return in_array($document_to, $allowed, true);
}

/** Whether encoder forward should use the return/re-forward routing path. */
function voucher_tracking_needs_return_forward(
    ?array $tracking_row,
    ?string $tracking_voucher_status = null,
    ?string $logged_user_name = null
): bool {
    $status = $tracking_voucher_status;
    if ($status === null && $tracking_row !== null) {
        $status = (string) ($tracking_row['voucher_status'] ?? '');
    }

    $processHistory = trim((string) (($tracking_row ?? [])['process_history'] ?? ''));
    $returnedBy = voucher_tracking_resolve_returned_by_for_encoder_reforward($status, $processHistory, $logged_user_name);

    if ($returnedBy !== '') {
        return true;
    }

    $active = voucher_tracking_normalize_active_status((string) (($tracking_row ?? [])['active_status'] ?? ''));
    if ($active === 'returned') {
        return true;
    }

    return false;
}

/**
 * Stored voucher_type for a processing number (pending encode / tracking).
 */
function voucher_fetch_stored_voucher_type(object $pdo, string $processing_no): string
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return '';
    }

    foreach (['vouchers', 'voucher_tracking'] as $table) {
        $stmt = $pdo->prepare("SELECT voucher_type FROM {$table} WHERE processing_no = :processing_no LIMIT 1");
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stored = trim((string) ($row['voucher_type'] ?? ''));
        if ($stored !== '') {
            return $stored;
        }
    }

    return '';
}

/**
 * Resolve voucher type for encoder forward (POST fields, then stored record).
 */
function voucher_resolve_forward_voucher_type(object $pdo, string $processing_no, string $postedType, array $post = []): string
{
    $postedType = trim($postedType);
    if ($postedType !== '') {
        return $postedType;
    }

    foreach (['voucher_type', 'encoded_type'] as $field) {
        if (!isset($post[$field])) {
            continue;
        }
        $value = $post[$field];
        if (is_array($value)) {
            $value = end($value);
        }
        $value = trim((string) $value);
        if ($value !== '') {
            return $value;
        }
    }

    return voucher_fetch_stored_voucher_type($pdo, $processing_no);
}

/**
 * Default forward target for encoders based on Routing utilities (system_offices).
 * Sub-offices with liaison routing are handled by voucher_encoder_forwards_to_liaison_first().
 * e-NGP encoder routing is handled by voucher_forward_resolve_encoder_route() (TSD-ENGP).
 * Processing office encoders → first step in Routing utilities (Processing office flow).
 */
function voucher_forward_encoder_default_target(
    object $pdo,
    string $logged_user_office,
    string $voucher_type = ''
): string {
    $logged_user_office = trim($logged_user_office);
    if ($logged_user_office === '') {
        return '';
    }

    if (voucher_encoder_forwards_to_liaison_first($pdo, $logged_user_office)) {
        return '';
    }

    require_once __DIR__ . '/utilities_office_helper.inc.php';
    utilities_office_ensure_schema($pdo);
    if (utilities_office_is_processing_encoder_office($pdo, $logged_user_office)) {
        require_once __DIR__ . '/utilities_processing_office_route_helper.inc.php';
        require_once __DIR__ . '/utilities_voucher_type_route_helper.inc.php';
        $typeTarget = utilities_voucher_type_route_encoder_target($pdo, $voucher_type);
        if ($typeTarget !== '') {
            return $typeTarget;
        }

        return utilities_processing_office_route_encoder_target($pdo);
    }

    return '';
}

/**
 * Default next hop for encoder / basic-user forwards from Routing utilities.
 *
 * @param list<string> $user_designations
 * @return array{value: string, label: string}
 */
function voucher_forward_normal_route_option(
    object $pdo,
    string $voucher_type,
    string $office,
    array $user_designations
): array {
    if (voucher_user_has_designation($user_designations, 'Liaison Officer')) {
        return ['value' => 'ICU', 'label' => 'ICU'];
    }

    $office = trim($office);
    $voucher_type = trim($voucher_type);

    if ($office !== '' && voucher_encoder_forwards_to_liaison_first($pdo, $office)) {
        return ['value' => 'Liaison Officer', 'label' => 'Liaison Officer'];
    }

    if (
        $voucher_type !== ''
        && voucher_type_is_engp($voucher_type)
        && !voucher_special_access_routes_to_accounting($pdo, $voucher_type)
    ) {
        return ['value' => 'TSD-ENGP', 'label' => 'TSD-ENGP'];
    }

    $target = voucher_forward_encoder_default_target($pdo, $office, $voucher_type);
    if ($target !== '') {
        return ['value' => $target, 'label' => $target];
    }

    return ['value' => '', 'label' => ''];
}

/**
 * @return array{receiver_udc: string, forwarded_to: string, temp_errors: array<string, string>}
 */
function voucher_forward_receiver_udcs_for_designation(
    object $pdo,
    string $target_to,
    string $office_to,
    string $exclude_udc = ''
): array {
    $forwarded_to = trim($target_to);
    $receiver_udc = voucher_resolve_receiver_udc_for_destination($pdo, $target_to, $office_to, $exclude_udc);
    $temp_dump = [];
    if ($receiver_udc === '') {
        $temp_dump['unassigned_udc'] = 'No user is assigned to accept';
    }

    return [
        'receiver_udc' => $receiver_udc,
        'forwarded_to' => $forwarded_to,
        'temp_errors' => $temp_dump,
    ];
}

/** @return array<string, string> */
function voucher_tracking_section_label_map(): array
{
    return [
        'BUDGET' => 'Budget Unit',
        'BUDGET UNIT' => 'Budget Unit',
        'ACCOUNTING' => 'Accounting Unit',
        'ACCOUNTING UNIT' => 'Accounting Unit',
        'Accountant III' => 'Accounting Unit',
        'ACCOUNTANT III' => 'Accounting Unit',
        'PROCESSOR' => 'Accounting Unit',
        'Processor' => 'Accounting Unit',
        'PLANNING' => 'Planning Section',
        'PLANNING SECTION' => 'Planning Section',
        'CONSERVATION & DEVELOPMENT' => 'Conservation & Development Section',
        'CONSERVATION & DEVELOPMENT SECTION' => 'Conservation & Development Section',
        'CDS' => 'Conservation & Development Section',
        'CASHIERS' => 'Cashiers Unit',
        'CASHIERS UNIT' => 'Cashiers Unit',
        'CASHIER' => 'Cashiers Unit',
        'PENRO OFFICE' => 'Office of the PENRO',
        'PENRO' => 'Office of the PENRO',
        'OFFICE OF THE PENRO' => 'Office of the PENRO',
        'ICU' => 'Accounting Unit',
        'MSD' => 'MSD',
        'TSD' => 'TSD',
        'TSD-ENGP' => 'TSD-ENGP',
        'ENGP FOCAL PERSON' => 'TSD-ENGP',
        'ICT' => 'ICT',
        'RECORDS' => 'Records',
        'ADMIN AND FINANCE' => 'Admin and Finance',
    ];
}

function voucher_tracking_normalize_section_label(?string $section): string
{
    $section = trim((string) $section);
    if ($section === '') {
        return '';
    }
    $map = voucher_tracking_section_label_map();
    $upper = strtoupper($section);

    return $map[$upper] ?? $section;
}

/** @return 'receive'|'forward'|'return'|'archive'|'process'|'encode'|'other' */
function voucher_tracking_action_kind(?string $action): string
{
    $action = strtolower(trim((string) $action));
    if ($action === '') {
        return 'other';
    }
    if (str_contains($action, 'received by')) {
        return 'receive';
    }
    if (str_contains($action, 'encoded by')) {
        return 'encode';
    }
    if (str_contains($action, 'forwarded by')) {
        return 'forward';
    }
    if (str_contains($action, 'returned by')) {
        return 'return';
    }
    if (str_contains($action, 'archived by')) {
        return 'archive';
    }
    if (str_contains($action, 'processed by')) {
        return 'process';
    }
    if (str_contains($action, 'paid')) {
        return 'process';
    }

    return 'other';
}

/**
 * Dashboard section from the actor's role/designation (preferred over action_from section labels).
 *
 * @param array{designation?: string, section?: string}|null $user
 */
function voucher_tracking_dashboard_section_from_user_role(?array $user, string $actionFrom = ''): string
{
    if ($user === null) {
        return '';
    }

    foreach (voucher_tracking_workflow_history_designations() as $designation) {
        if (!voucher_tracking_user_has_designation($user, $designation)) {
            continue;
        }
        $section = voucher_tracking_normalize_section_label($designation);
        if ($section !== '' && voucher_tracking_is_dashboard_section($section)) {
            return $section;
        }
    }

    if (voucher_tracking_user_is_accounting_unit_role($user)) {
        return 'Accounting Unit';
    }

    foreach (array_map('trim', explode(',', (string) ($user['designation'] ?? ''))) as $candidate) {
        if ($candidate === '') {
            continue;
        }
        if (
            voucher_tracking_user_has_designation($user, $candidate)
            && in_array($candidate, voucher_tracking_accounting_unit_designations(), true)
        ) {
            continue;
        }
        $section = voucher_tracking_normalize_section_label($candidate);
        if ($section !== '' && voucher_tracking_is_dashboard_section($section)) {
            return $section;
        }
    }

    if (voucher_tracking_user_has_designation($user, 'TSD-ENGP')) {
        $normalizedFrom = voucher_tracking_normalize_section_label($actionFrom);
        if (in_array(strtoupper($normalizedFrom), ['TSD', 'ENGP FOCAL PERSON', 'TSD-ENGP'], true)) {
            return 'TSD-ENGP';
        }
    }

    $userSection = trim((string) ($user['section'] ?? ''));
    if ($userSection !== '' && !in_array(strtoupper($userSection), ['ACCOUNTING', 'ACCOUNTING UNIT'], true)) {
        $section = voucher_tracking_normalize_section_label($userSection);
        if ($section !== '' && voucher_tracking_is_dashboard_section($section)) {
            return $section;
        }
    }

    if (in_array(strtoupper($userSection), ['ACCOUNTING', 'ACCOUNTING UNIT'], true)) {
        return 'Accounting Unit';
    }

    return '';
}

/**
 * Resolve a dashboard section from an action log row (action_from, optional action_by lookup).
 * action_from is preferred when it maps to a dashboard section (e.g. CASHIER on receive logs).
 *
 * @param array{action_from?: string, action_by?: string} $row
 * @param array<string, array<string, mixed>|null> $userCache
 */
function voucher_tracking_dashboard_section_from_action_row(
    array $row,
    ?object $pdo = null,
    array &$userCache = []
): string {
    $actionFrom = trim((string) ($row['action_from'] ?? ''));
    $actionBy = trim((string) ($row['action_by'] ?? ''));
    $user = null;

    if ($pdo !== null && $actionBy !== '') {
        if (!array_key_exists($actionBy, $userCache)) {
            $userCache[$actionBy] = voucher_tracking_lookup_user_by_display_name($pdo, $actionBy);
        }
        $user = $userCache[$actionBy];
    }

    $candidates = $actionFrom !== '' ? [$actionFrom] : [];
    foreach (array_map('trim', explode(',', $actionFrom)) as $token) {
        if ($token !== '' && !in_array($token, $candidates, true)) {
            $candidates[] = $token;
        }
    }

    foreach ($candidates as $candidate) {
        $section = voucher_tracking_normalize_section_label($candidate);
        if ($section === '' || !voucher_tracking_is_dashboard_section($section)) {
            continue;
        }

        if ($section === 'Accounting Unit' && $user !== null && !voucher_tracking_user_is_accounting_unit_role($user)) {
            continue;
        }

        return $section;
    }

    if ($user !== null) {
        $sectionFromRole = voucher_tracking_dashboard_section_from_user_role($user, $actionFrom);
        if ($sectionFromRole !== '') {
            return $sectionFromRole;
        }

        if (voucher_tracking_user_is_accounting_unit_role($user)) {
            return 'Accounting Unit';
        }
    }

    return voucher_tracking_normalize_section_label($actionFrom);
}

function voucher_tracking_format_duration_seconds(int $seconds): string
{
    if ($seconds <= 0) {
        return '—';
    }

    $days = intdiv($seconds, 86400);
    $remainder = $seconds % 86400;
    $hours = intdiv($remainder, 3600);
    $remainder %= 3600;
    $minutes = intdiv($remainder, 60);
    $secs = $remainder % 60;

    $parts = [];
    if ($days > 0) {
        $parts[] = $days . ' day' . ($days === 1 ? '' : 's');
    }
    if ($hours > 0) {
        $parts[] = $hours . ' hr' . ($hours === 1 ? '' : 's');
    }
    if ($minutes > 0) {
        $parts[] = $minutes . ' min';
    }
    if ($parts === [] && $secs > 0) {
        $parts[] = $secs . ' sec';
    }
    if ($parts === []) {
        return '< 1 min';
    }

    return implode(' ', $parts);
}

/**
 * Human-readable turnaround label for voucher_tracking.total_processing_time.
 */
function voucher_tracking_format_turnaround_seconds(int $seconds): string
{
    if ($seconds <= 0) {
        return '0 seconds';
    }

    $days = intdiv($seconds, 86400);
    $remainder = $seconds % 86400;
    $hours = intdiv($remainder, 3600);
    $remainder %= 3600;
    $minutes = intdiv($remainder, 60);
    $secs = $remainder % 60;

    $parts = [];
    if ($days > 0) {
        $parts[] = $days . ' day' . ($days > 1 ? 's' : '');
    }
    if ($hours > 0) {
        $parts[] = $hours . ' hour' . ($hours > 1 ? 's' : '');
    }
    if ($minutes > 0) {
        $parts[] = $minutes . ' minute' . ($minutes > 1 ? 's' : '');
    }
    if ($secs > 0) {
        $parts[] = $secs . ' second' . ($secs > 1 ? 's' : '');
    }

    return implode(' ', $parts);
}

/** First workflow section that starts total processing time for a voucher type. */
function voucher_tracking_total_processing_start_section(string $voucher_type): string
{
    return voucher_type_is_engp($voucher_type)
        ? 'TSD-ENGP'
        : 'Planning Section';
}

/**
 * Earliest receive timestamp at the given dashboard section from action logs.
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 */
function voucher_tracking_first_receive_at_section(
    array $actions,
    string $targetSection,
    ?object $pdo = null
): ?int {
    $targetSection = voucher_tracking_normalize_section_label($targetSection);
    if ($targetSection === '') {
        return null;
    }

    $userCache = [];
    $earliest = null;
    foreach ($actions as $row) {
        if (voucher_tracking_action_kind($row['action'] ?? '') !== 'receive') {
            continue;
        }

        $section = voucher_tracking_dashboard_section_from_action_row($row, $pdo, $userCache);
        if ($section !== $targetSection) {
            continue;
        }

        $ts = strtotime((string) ($row['datetime_action'] ?? ''));
        if ($ts === false) {
            continue;
        }

        if ($earliest === null || $ts < $earliest) {
            $earliest = $ts;
        }
    }

    return $earliest;
}

/**
 * Earliest receive at any dashboard process section (used when the type's start section
 * never logged a receive, e.g. e-NGP received at TSD instead of CDS).
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 */
function voucher_tracking_first_dashboard_receive_ts(array $actions, ?object $pdo = null): ?int
{
    $userCache = [];
    $earliest = null;
    foreach ($actions as $row) {
        if (voucher_tracking_action_kind($row['action'] ?? '') !== 'receive') {
            continue;
        }

        $section = voucher_tracking_dashboard_section_from_action_row($row, $pdo, $userCache);
        if (!voucher_tracking_is_dashboard_section($section)) {
            continue;
        }

        $ts = strtotime((string) ($row['datetime_action'] ?? ''));
        if ($ts === false) {
            continue;
        }

        if ($earliest === null || $ts < $earliest) {
            $earliest = $ts;
        }
    }

    return $earliest;
}

/**
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @return array{start_ts: ?int, start_section: string, start_source: string}
 */
function voucher_tracking_resolve_total_processing_start(
    array $actions,
    string $voucher_type,
    string $fallbackStartTimestamp = '',
    ?object $pdo = null
): array {
    $startSection = voucher_tracking_total_processing_start_section($voucher_type);
    $startTs = voucher_tracking_first_receive_at_section($actions, $startSection, $pdo);
    $startSource = 'voucher_action_logs — earliest "Received by" at ' . voucher_tracking_dashboard_section_label($startSection);

    if ($startTs === null) {
        $startTs = voucher_tracking_first_dashboard_receive_ts($actions, $pdo);
        if ($startTs !== null) {
            $startSource = 'voucher_action_logs — earliest "Received by" at a process section (start section had no receive)';
        }
    }

    if ($startTs === null && trim($fallbackStartTimestamp) !== '') {
        $fallbackTs = strtotime(trim($fallbackStartTimestamp));
        if ($fallbackTs !== false) {
            $startTs = $fallbackTs;
            $startSource = 'voucher_tracking.datetime_encoded (fallback when no process-section receive log)';
        }
    }

    return [
        'start_ts' => $startTs,
        'start_section' => $startSection,
        'start_source' => $startSource,
    ];
}

/**
 * First receive by Accounting for processing (Accounting Unit / Processor / Accountant III).
 * ICU receives are excluded — that hop is checking, not accounting processing.
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @param array<string, array<string, mixed>|null> $userCache
 */
function voucher_tracking_first_accounting_processing_receive_ts(
    array $actions,
    ?object $pdo = null,
    array &$userCache = []
): ?int {
    $earliest = null;
    foreach ($actions as $row) {
        if (voucher_tracking_action_kind((string) ($row['action'] ?? '')) !== 'receive') {
            continue;
        }

        $actionBy = trim((string) ($row['action_by'] ?? ''));
        $user = null;
        if ($pdo !== null && $actionBy !== '') {
            if (!array_key_exists($actionBy, $userCache)) {
                $userCache[$actionBy] = voucher_tracking_lookup_user_by_display_name($pdo, $actionBy);
            }
            $user = $userCache[$actionBy];
        }

        if (voucher_tracking_user_is_icu_role($user)) {
            continue;
        }

        $rawFrom = trim((string) ($row['action_from'] ?? ''));
        if (strcasecmp($rawFrom, 'ICU') === 0 || voucher_tracking_normalize_section_label($rawFrom) === 'ICU') {
            continue;
        }

        $isAccountingProcessor = voucher_tracking_user_is_accounting_processing_role($user);
        if (!$isAccountingProcessor) {
            continue;
        }

        $ts = strtotime((string) ($row['datetime_action'] ?? ''));
        if ($ts === false) {
            continue;
        }
        if ($earliest === null || $ts < $earliest) {
            $earliest = $ts;
        }
    }

    return $earliest;
}

/**
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @return array{
 *   gross_seconds: int,
 *   pause_seconds: int,
 *   seconds: int,
 *   gross_label: string,
 *   pause_label: string,
 *   label: string,
 *   pause_intervals: list<array{start: string, end: string, seconds: int, label: string}>
 * }
 */
function voucher_tracking_measure_work_window(
    int $startTs,
    int $endTs,
    array $actions,
    mixed $pdo = null
): array {
    $gross = voucher_tracking_elapsed_work_seconds($startTs, $endTs, $pdo);
    $pauseIntervals = [];
    $paused = 0;
    foreach (voucher_tracking_return_wait_intervals($actions, $startTs, $endTs) as [$waitStart, $waitEnd]) {
        $sec = voucher_tracking_elapsed_work_seconds($waitStart, $waitEnd, $pdo);
        if ($sec <= 0) {
            continue;
        }
        $paused += $sec;
        $pauseIntervals[] = [
            'start' => date('Y-m-d H:i:s', $waitStart),
            'end' => date('Y-m-d H:i:s', $waitEnd),
            'seconds' => $sec,
            'label' => voucher_tracking_format_turnaround_seconds($sec),
        ];
    }
    $paused = min($gross, max(0, $paused));
    $net = max(0, $gross - $paused);

    return [
        'gross_seconds' => $gross,
        'pause_seconds' => $paused,
        'seconds' => $net,
        'gross_label' => $gross > 0 ? voucher_tracking_format_turnaround_seconds($gross) : '0 seconds',
        'pause_label' => $paused > 0 ? voucher_tracking_format_turnaround_seconds($paused) : '0 seconds',
        'label' => $net > 0 ? voucher_tracking_format_turnaround_seconds($net) : '',
        'pause_intervals' => $pauseIntervals,
    ];
}

/**
 * Total processing time: first receive at the workflow start section (Planning or TSD-ENGP)
 * through paid/processed by cashier. Time while returned and waiting to be received is excluded.
 */
function voucher_tracking_calculate_total_processing_time(
    object $pdo,
    string $processing_no,
    string $endTimestamp,
    string $voucher_type = '',
    string $fallbackStartTimestamp = ''
): string {
    $endTs = strtotime(trim($endTimestamp));
    if ($endTs === false) {
        return 'TBD';
    }

    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return 'TBD';
    }

    if (trim($voucher_type) === '') {
        $voucher_type = voucher_fetch_stored_voucher_type($pdo, $processing_no);
    }

    $logs = voucher_tracking_fetch_action_logs_grouped($pdo, [$processing_no]);
    $actions = $logs[$processing_no] ?? [];
    $resolved = voucher_tracking_resolve_total_processing_start(
        $actions,
        $voucher_type,
        $fallbackStartTimestamp,
        $pdo
    );
    $startTs = $resolved['start_ts'];

    if ($startTs === null || $endTs < $startTs) {
        return 'TBD';
    }

    $measured = voucher_tracking_elapsed_work_seconds_excluding_return_waits($startTs, $endTs, $actions, $pdo);

    return voucher_tracking_format_turnaround_seconds($measured['seconds']);
}

/** Whether a voucher_tracking row represents a paid (archived) voucher. */
function voucher_tracking_is_paid(object $pdo, array $row, ?array $archivedProcessingNos = null): bool
{
    if (strcasecmp(trim((string) ($row['status'] ?? '')), 'Paid') === 0) {
        return true;
    }

    $processingNo = trim((string) ($row['processing_no'] ?? ''));
    if ($processingNo === '') {
        return false;
    }

    if ($archivedProcessingNos !== null) {
        return isset($archivedProcessingNos[$processingNo]);
    }

    static $archiveStmt = null;
    if ($archiveStmt === null) {
        $archiveStmt = $pdo->prepare('SELECT 1 FROM voucher_archives WHERE processing_no = :processing_no LIMIT 1');
    }
    $archiveStmt->bindValue(':processing_no', $processingNo, PDO::PARAM_STR);
    $archiveStmt->execute();

    return (bool) $archiveStmt->fetchColumn();
}

/**
 * @param list<string> $processingNos
 * @return array<string, true>
 */
function voucher_tracking_archived_processing_nos(object $pdo, array $processingNos): array
{
    $processingNos = array_values(array_unique(array_filter(array_map(
        static fn($pn): string => trim((string) $pn),
        $processingNos
    ))));
    if ($processingNos === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($processingNos), '?'));
    $stmt = $pdo->prepare("SELECT processing_no FROM voucher_archives WHERE processing_no IN ({$placeholders})");
    foreach ($processingNos as $i => $pn) {
        $stmt->bindValue($i + 1, $pn, PDO::PARAM_STR);
    }
    $stmt->execute();

    $archived = [];
    while ($pn = $stmt->fetchColumn()) {
        $pn = trim((string) $pn);
        if ($pn !== '') {
            $archived[$pn] = true;
        }
    }

    return $archived;
}

function voucher_tracking_dashboard_recent_voucher_limit(): int
{
    return 15;
}

/** Default recent vouchers on admin calculation breakdown (with filters). */
function voucher_tracking_dashboard_calculation_recent_limit(): int
{
    return 10;
}

/** Max vouchers returned from a full-database calculation breakdown search. */
function voucher_tracking_dashboard_calculation_search_limit(): int
{
    return 25;
}

/**
 * SQL fragment for dashboard voucher search (unique placeholders for PDO).
 */
function voucher_tracking_dashboard_search_sql(string $alias = 'vt'): string
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'vt';

    return " AND ({$alias}.processing_no LIKE :search_pn
        OR {$alias}.payee LIKE :search_payee
        OR {$alias}.dv_no LIKE :search_dv
        OR {$alias}.ors_no LIKE :search_ors)";
}

/** @param array<string, mixed> $params */
function voucher_tracking_dashboard_bind_search_params(array &$params, string $search): void
{
    $like = '%' . trim($search) . '%';
    $params[':search_pn'] = $like;
    $params[':search_payee'] = $like;
    $params[':search_dv'] = $like;
    $params[':search_ors'] = $like;
}

/** Sections included in voucher dashboard processing-time analytics. */
function voucher_tracking_dashboard_sections(): array
{
    return [
        'Planning Section',
        'Conservation & Development Section',
        'TSD-ENGP',
        'Office of the PENRO',
        'Budget Unit',
        'Accounting Unit',
        'Cashiers Unit',
    ];
}

/** Sections omitted from dashboard timing breakdowns (chart, summary, per-voucher columns). */
function voucher_tracking_dashboard_breakdown_excluded_sections(): array
{
    return [
        'Conservation & Development Section',
    ];
}

/**
 * Sections shown in dashboard section processing breakdowns.
 *
 * @return list<string>
 */
function voucher_tracking_dashboard_breakdown_sections(): array
{
    $exclude = array_flip(voucher_tracking_dashboard_breakdown_excluded_sections());

    return array_values(array_filter(
        voucher_tracking_dashboard_sections(),
        static fn(string $section): bool => !isset($exclude[$section])
    ));
}

/**
 * Column order for dashboard per-voucher section breakdown.
 *
 * @return list<string>
 */
function voucher_tracking_dashboard_breakdown_voucher_column_sections(): array
{
    $preferred = [
        'Planning Section',
        'TSD-ENGP',
        'Office of the PENRO',
        'Budget Unit',
        'Accounting Unit',
        'Cashiers Unit',
    ];
    $available = array_flip(voucher_tracking_dashboard_breakdown_sections());

    return array_values(array_filter(
        $preferred,
        static fn(string $section): bool => isset($available[$section])
    ));
}

/** @return array<string, string> */
function voucher_tracking_dashboard_section_labels(): array
{
    return [
        'Planning Section' => 'Planning',
        'Conservation & Development Section' => 'CDS',
        'TSD-ENGP' => 'TSD-ENGP',
        'Budget Unit' => 'Budget',
        'Accounting Unit' => 'Accounting',
        'Office of the PENRO' => 'Office of the PENRO',
        'Cashiers Unit' => 'Cashiers',
    ];
}

function voucher_tracking_dashboard_section_label(string $section): string
{
    $labels = voucher_tracking_dashboard_section_labels();

    return $labels[$section] ?? $section;
}

/**
 * Dashboard sections that appear in process history (workflow order preserved).
 *
 * @return list<string>
 */
function voucher_tracking_sections_from_process_history(
    object $pdo,
    string $process_history,
    string $voucher_type = '',
    array &$userCache = []
): array {
    $process_history = voucher_tracking_enrich_process_history_for_return($pdo, $process_history, $voucher_type);
    $process_history = voucher_tracking_normalize_process_history($process_history);
    if ($process_history === '') {
        return [];
    }

    $seen = [];
    $ordered = [];
    foreach (preg_split('/\n/', $process_history) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '|')) {
            continue;
        }

        $parts = preg_split('/\s*\|\s*/', $line, 4);
        if (!isset($parts[0], $parts[2])) {
            continue;
        }

        $section = voucher_tracking_dashboard_section_from_action_row(
            [
                'action_by' => trim($parts[0]),
                'action_from' => trim($parts[2]),
            ],
            $pdo,
            $userCache
        );
        if ($section === '' || !voucher_tracking_is_dashboard_section($section) || isset($seen[$section])) {
            continue;
        }

        $seen[$section] = true;
        $ordered[] = $section;
    }

    return $ordered;
}

function voucher_tracking_is_dashboard_section(string $section): bool
{
    return in_array($section, voucher_tracking_dashboard_sections(), true);
}

/**
 * Workflow order for dashboard section columns.
 *
 * @return array<string, int>
 */
function voucher_tracking_section_sort_ranks(): array
{
    $ranks = [];
    foreach (voucher_tracking_dashboard_sections() as $i => $label) {
        $ranks[$label] = $i;
    }

    return $ranks;
}

function voucher_tracking_section_sort_key(string $section): string
{
    $ranks = voucher_tracking_section_sort_ranks();
    $rank = $ranks[$section] ?? 999;

    return sprintf('%03d-%s', $rank, strtolower($section));
}

/** Whether a calendar day is a regular office weekday (Monday–Thursday). */
function voucher_tracking_is_work_day(DateTimeInterface $date): bool
{
    $dayOfWeek = (int) $date->format('N');

    return $dayOfWeek >= 1 && $dayOfWeek <= 4;
}

/**
 * Elapsed seconds between two timestamps, counting only Monday–Thursday office hours
 * (7:00 AM to 6:00 PM, counting until 7:00 PM max). Fridays, Saturdays, Sundays,
 * holidays, and special-order days from the processing calendar are excluded.
 */
function voucher_tracking_elapsed_work_seconds(int $startTs, int $endTs, mixed $pdo = null): int
{
    if ($startTs <= 0 || $endTs <= 0 || $endTs <= $startTs) {
        return 0;
    }

    if (!($pdo instanceof PDO) && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        $pdo = $GLOBALS['pdo'];
    }

    $exceptions = [];
    if ($pdo instanceof PDO) {
        $exceptions = processing_calendar_all_exceptions($pdo);
    }

    $timezoneName = date_default_timezone_get() ?: 'Asia/Manila';
    try {
        $tz = new DateTimeZone($timezoneName);
    } catch (Exception) {
        $tz = new DateTimeZone('Asia/Manila');
    }

    $cursorDay = (new DateTimeImmutable('@' . $startTs))->setTimezone($tz)->setTime(0, 0, 0);
    $lastDay = (new DateTimeImmutable('@' . $endTs))->setTimezone($tz)->setTime(0, 0, 0);
    $total = 0;

    while ($cursorDay <= $lastDay) {
        $ymd = $cursorDay->format('Y-m-d');
        $window = processing_calendar_work_window_for_date($cursorDay, $exceptions[$ymd] ?? null);
        if ($window !== null) {
            $segmentStart = max($startTs, $window['start']);
            $segmentEnd = min($endTs, $window['end']);
            if ($segmentEnd > $segmentStart) {
                $total += $segmentEnd - $segmentStart;
            }
        }
        $cursorDay = $cursorDay->modify('+1 day');
    }

    return $total;
}

/**
 * Work-hour windows while a voucher is returned and waiting to be received.
 * The clock pauses at Returned by and resumes only when the next processor
 * (anyone other than the returner) logs Received by.
 *
 * @param list<array<string, mixed>> $actions
 * @return list<array{0: int, 1: int}>
 */
function voucher_tracking_return_wait_intervals(array $actions, int $rangeStart, int $rangeEnd): array
{
    if ($rangeEnd <= $rangeStart) {
        return [];
    }

    $pausedAt = null;
    $returner = '';
    $intervals = [];

    foreach ($actions as $row) {
        $ts = strtotime((string) ($row['datetime_action'] ?? ''));
        if ($ts === false) {
            continue;
        }

        $kind = voucher_tracking_action_kind((string) ($row['action'] ?? ''));
        $actor = trim((string) ($row['action_by'] ?? ''));

        if ($kind === 'return') {
            if ($pausedAt === null) {
                $pausedAt = $ts;
                $returner = $actor;
            }
            continue;
        }

        if ($kind !== 'receive' || $pausedAt === null) {
            continue;
        }

        if ($returner !== '' && $actor !== '' && strcasecmp($actor, $returner) === 0) {
            continue;
        }

        $waitStart = max($pausedAt, $rangeStart);
        $waitEnd = min($ts, $rangeEnd);
        if ($waitEnd > $waitStart) {
            $intervals[] = [$waitStart, $waitEnd];
        }
        $pausedAt = null;
        $returner = '';
    }

    if ($pausedAt !== null) {
        $waitStart = max($pausedAt, $rangeStart);
        $waitEnd = $rangeEnd;
        if ($waitEnd > $waitStart) {
            $intervals[] = [$waitStart, $waitEnd];
        }
    }

    return $intervals;
}

/**
 * Calendar tab days that fall inside a processing-time window.
 *
 * @return list<array{
 *   date: string,
 *   title: string,
 *   event_type: string,
 *   type_label: string,
 *   coverage: string,
 *   work_label: string,
 *   applied: bool,
 *   note: string
 * }>
 */
function voucher_tracking_calendar_days_in_range(int $startTs, int $endTs, mixed $pdo = null): array
{
    if (!($pdo instanceof PDO) && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        $pdo = $GLOBALS['pdo'];
    }
    if (!($pdo instanceof PDO) || $startTs <= 0 || $endTs <= 0 || $endTs < $startTs) {
        return [];
    }

    $timezoneName = date_default_timezone_get() ?: 'Asia/Manila';
    try {
        $tz = new DateTimeZone($timezoneName);
    } catch (Exception) {
        $tz = new DateTimeZone('Asia/Manila');
    }

    $startDay = (new DateTimeImmutable('@' . $startTs))->setTimezone($tz)->format('Y-m-d');
    $endDay = (new DateTimeImmutable('@' . $endTs))->setTimezone($tz)->format('Y-m-d');
    $typeLabels = processing_calendar_event_types();
    $out = [];

    foreach (processing_calendar_all_exceptions($pdo) as $date => $row) {
        if ($date < $startDay || $date > $endDay) {
            continue;
        }

        try {
            $day = new DateTimeImmutable($date . ' 00:00:00', $tz);
        } catch (Exception) {
            continue;
        }

        $weekday = (int) $day->format('N');
        $applied = $weekday >= 1 && $weekday <= 4;
        $eventType = (string) ($row['event_type'] ?? 'other');

        $out[] = [
            'date' => $date,
            'title' => (string) ($row['title'] ?? ''),
            'event_type' => $eventType,
            'type_label' => $typeLabels[$eventType] ?? $eventType,
            'coverage' => (string) ($row['coverage'] ?? 'whole_day'),
            'work_label' => processing_calendar_work_label($row),
            'applied' => $applied,
            'note' => $applied
                ? 'Applied to total processing time'
                : 'Not applied (Friday–Sunday already excluded)',
        ];
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $actions
 * @return array{seconds: int, pause_seconds: int}
 */
function voucher_tracking_elapsed_work_seconds_excluding_return_waits(
    int $startTs,
    int $endTs,
    array $actions,
    mixed $pdo = null
): array {
    $gross = voucher_tracking_elapsed_work_seconds($startTs, $endTs, $pdo);
    $paused = 0;
    foreach (voucher_tracking_return_wait_intervals($actions, $startTs, $endTs) as [$waitStart, $waitEnd]) {
        $paused += voucher_tracking_elapsed_work_seconds($waitStart, $waitEnd, $pdo);
    }
    $paused = min($gross, max(0, $paused));

    return [
        'seconds' => max(0, $gross - $paused),
        'pause_seconds' => $paused,
    ];
}

/**
 * Dashboard total processing time (Mon–Thu): first receive at workflow start through last status time.
 * Time while returned and waiting to be received is excluded.
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 */
function voucher_tracking_dashboard_total_processing_seconds(
    object $pdo,
    string $processing_no,
    int $endTs,
    string $voucher_type,
    string $fallbackStartTimestamp,
    array $actions
): ?int {
    $processing_no = trim($processing_no);
    if ($processing_no === '' || $endTs <= 0) {
        return null;
    }

    if (trim($voucher_type) === '') {
        $voucher_type = voucher_fetch_stored_voucher_type($pdo, $processing_no);
    }

    $resolved = voucher_tracking_resolve_total_processing_start(
        $actions,
        $voucher_type,
        $fallbackStartTimestamp,
        $pdo
    );
    $startTs = $resolved['start_ts'];

    if ($startTs === null || $endTs < $startTs) {
        return null;
    }

    $measured = voucher_tracking_elapsed_work_seconds_excluding_return_waits($startTs, $endTs, $actions, $pdo);
    $seconds = $measured['seconds'];

    return $seconds > 0 ? $seconds : null;
}

/**
 * @param array<string, int> $totals
 */
function voucher_tracking_add_section_duration(
    array &$totals,
    string $section,
    int $startTs,
    int $endTs,
    mixed $pdo = null
): void {
    if ($startTs <= 0 || $endTs <= 0 || $endTs < $startTs) {
        return;
    }

    $delta = voucher_tracking_elapsed_work_seconds($startTs, $endTs, $pdo);
    if ($delta > 0) {
        $totals[$section] = ($totals[$section] ?? 0) + $delta;
    }
}

/**
 * Close the most recent pending forward when the next office/section receives the voucher.
 *
 * @param array<string, int> $open
 * @param array<string, int> $pendingForward
 * @param array<string, int> $totals
 */
function voucher_tracking_complete_pending_forward_on_handoff(
    array &$open,
    array &$pendingForward,
    array &$totals,
    string $receivingSection,
    int $receiveTs,
    mixed $pdo = null,
    ?array &$trace = null
): void {
    $bestSection = null;
    $bestForwardTs = -1;

    foreach ($pendingForward as $fromSection => $forwardTs) {
        if ($receivingSection !== '' && $fromSection === $receivingSection) {
            continue;
        }
        if (!isset($open[$fromSection])) {
            continue;
        }
        if ($receiveTs < $open[$fromSection] || $forwardTs > $receiveTs) {
            continue;
        }
        if ($forwardTs > $bestForwardTs) {
            $bestForwardTs = $forwardTs;
            $bestSection = $fromSection;
        }
    }

    if ($bestSection === null) {
        return;
    }

    $startTs = $open[$bestSection];
    voucher_tracking_add_section_duration(
        $totals,
        $bestSection,
        $startTs,
        $receiveTs,
        $pdo
    );
    if ($trace !== null) {
        $seconds = voucher_tracking_elapsed_work_seconds($startTs, $receiveTs, $pdo);
        if ($seconds > 0) {
            $trace['segments'][] = [
                'section' => $bestSection,
                'start' => date('Y-m-d H:i:s', $startTs),
                'end' => date('Y-m-d H:i:s', $receiveTs),
                'seconds' => $seconds,
                'label' => voucher_tracking_format_duration_seconds($seconds),
                'start_reason' => 'Section received voucher',
                'end_reason' => 'Next section received voucher (handoff confirmed)',
            ];
        }
    }
    unset($open[$bestSection], $pendingForward[$bestSection]);
}

/**
 * @param array{action_from?: string, action_by?: string} $row
 * @param array<string, array<string, mixed>|null> $userCache
 */
function voucher_tracking_resolve_cashiers_process_section(
    array $row,
    string $resolvedSection,
    ?object $pdo = null,
    array &$userCache = []
): string {
    if ($resolvedSection === 'Cashiers Unit') {
        return 'Cashiers Unit';
    }

    $fromAction = voucher_tracking_normalize_section_label(trim((string) ($row['action_from'] ?? '')));
    if ($fromAction === 'Cashiers Unit') {
        return 'Cashiers Unit';
    }

    if ($pdo === null) {
        return '';
    }

    $actionBy = trim((string) ($row['action_by'] ?? ''));
    if ($actionBy === '') {
        return '';
    }

    if (!array_key_exists($actionBy, $userCache)) {
        $userCache[$actionBy] = voucher_tracking_lookup_user_by_display_name($pdo, $actionBy);
    }
    $user = $userCache[$actionBy];
    if ($user === null) {
        return '';
    }

    foreach (
        array_filter([
            trim((string) ($user['section'] ?? '')),
            ...array_map('trim', explode(',', (string) ($user['designation'] ?? ''))),
        ]) as $candidate
    ) {
        if (voucher_tracking_normalize_section_label($candidate) === 'Cashiers Unit') {
            return 'Cashiers Unit';
        }
    }

    return '';
}

/**
 * Section dwell time: received at section start → successful handoff end.
 * Non-cashier sections end when the next section/process receives, or at forward if still in transit.
 * Cashiers Unit ends when processed/paid (or latest activity while still at cashier).
 *
 * Encode-and-forward from a process section (e.g. Cashiers) does not start dwell time; only
 * "Received by" at that section does (except after a return when receive may be skipped).
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @param array<string, array<string, mixed>|null> $userCache
 * @param array<string, mixed>|null $trace When set, populated with events/segments for dashboard breakdown.
 * @return array<string, int> normalized section => total seconds
 */
function voucher_tracking_section_durations_from_actions(
    array $actions,
    ?int $openEndTs = null,
    ?object $pdo = null,
    array &$userCache = [],
    ?string $trackingStatus = null,
    ?string $totalProcessingTime = null,
    ?array &$trace = null
): array {
    $cashiersSection = 'Cashiers Unit';
    $open = [];
    $pendingForward = [];
    $totals = [];
    $tracing = $trace !== null;
    if ($tracing) {
        $trace = [
            'events' => [],
            'segments' => [],
        ];
    }

    $recordTraceEvent = static function (
        array $row,
        string $kind,
        string $section,
        int $ts,
        string $note
    ) use (&$trace, $tracing): void {
        if (!$tracing) {
            return;
        }
        $trace['events'][] = [
            'datetime' => (string) ($row['datetime_action'] ?? ''),
            'action' => (string) ($row['action'] ?? ''),
            'kind' => $kind,
            'section' => $section,
            'note' => $note,
        ];
    };

    $recordTraceSegment = static function (
        string $section,
        int $startTs,
        int $endTs,
        string $startReason,
        string $endReason
    ) use (&$trace, $tracing, &$totals, $pdo): void {
        if ($startTs <= 0 || $endTs <= 0 || $endTs < $startTs) {
            return;
        }
        $seconds = voucher_tracking_elapsed_work_seconds($startTs, $endTs, $pdo);
        if ($seconds <= 0) {
            return;
        }
        if ($tracing) {
            $trace['segments'][] = [
                'section' => $section,
                'start' => date('Y-m-d H:i:s', $startTs),
                'end' => date('Y-m-d H:i:s', $endTs),
                'seconds' => $seconds,
                'label' => voucher_tracking_format_duration_seconds($seconds),
                'start_reason' => $startReason,
                'end_reason' => $endReason,
            ];
        }
        voucher_tracking_add_section_duration($totals, $section, $startTs, $endTs, $pdo);
    };

    foreach ($actions as $row) {
        $section = voucher_tracking_dashboard_section_from_action_row($row, $pdo, $userCache);
        $ts = strtotime((string) ($row['datetime_action'] ?? ''));
        if ($ts === false) {
            if ($tracing) {
                $recordTraceEvent($row, voucher_tracking_action_kind($row['action'] ?? ''), $section, 0, 'Skipped — invalid datetime');
            }
            continue;
        }

        $kind = voucher_tracking_action_kind($row['action'] ?? '');

        if ($kind === 'encode') {
            $recordTraceEvent(
                $row,
                $kind,
                $section,
                $ts,
                $section !== '' && voucher_tracking_is_dashboard_section($section)
                    ? 'Excluded — encoding by a process-section user does not start processing time'
                    : 'Excluded — encoding is not counted toward section processing time'
            );
            continue;
        }

        if ($kind === 'receive') {
            if ($section !== '' && voucher_tracking_is_dashboard_section($section)) {
                if (isset($pendingForward[$section], $open[$section])) {
                    $recordTraceSegment(
                        $section,
                        $open[$section],
                        $pendingForward[$section],
                        'Section received voucher',
                        'Section forwarded voucher (same-section re-receive before next hop)'
                    );
                    unset($pendingForward[$section]);
                }
            }

            if ($tracing) {
                voucher_tracking_complete_pending_forward_on_handoff(
                    $open,
                    $pendingForward,
                    $totals,
                    $section,
                    $ts,
                    $pdo,
                    $trace
                );
            } else {
                voucher_tracking_complete_pending_forward_on_handoff(
                    $open,
                    $pendingForward,
                    $totals,
                    $section,
                    $ts,
                    $pdo
                );
            }

            if ($section !== '' && voucher_tracking_is_dashboard_section($section)) {
                $open[$section] = $ts;
                unset($pendingForward[$section]);
                $recordTraceEvent($row, $kind, $section, $ts, 'Processing clock started — received by section');
            } else {
                $recordTraceEvent($row, $kind, $section, $ts, 'Receive logged (non-dashboard section — not timed)');
            }
            continue;
        }

        if ($kind === 'process' && isset($open[$cashiersSection])) {
            $processSection = voucher_tracking_resolve_cashiers_process_section(
                $row,
                $section,
                $pdo,
                $userCache
            );
            if ($processSection === $cashiersSection) {
                $recordTraceSegment(
                    $cashiersSection,
                    $open[$cashiersSection],
                    $ts,
                    'Cashiers Unit received voucher',
                    'Processed / paid by Cashiers Unit'
                );
                unset($open[$cashiersSection], $pendingForward[$cashiersSection]);
                $recordTraceEvent($row, $kind, $cashiersSection, $ts, 'Closed Cashiers Unit processing time');
                continue;
            }
        }

        if ($kind === 'return') {
            if ($section !== '' && voucher_tracking_is_dashboard_section($section) && isset($open[$section])) {
                $recordTraceSegment(
                    $section,
                    $open[$section],
                    $ts,
                    'Section received voucher',
                    'Returned by section'
                );
            }
            unset($open[$section], $pendingForward[$section]);
            $recordTraceEvent(
                $row,
                $kind,
                $section,
                $ts,
                'Return logged — section clock stopped; total processing time paused until the next processor receives it'
            );
            continue;
        }

        if ($section === '' || !voucher_tracking_is_dashboard_section($section)) {
            if ($kind !== 'other') {
                $recordTraceEvent($row, $kind, $section, $ts, 'Excluded — action not mapped to a dashboard process section');
            }
            continue;
        }

        if ($kind === 'forward') {
            if (!isset($open[$section])) {
                $recordTraceEvent(
                    $row,
                    $kind,
                    $section,
                    $ts,
                    'Excluded — forward without prior receive (clock does not restart on return; wait until received)'
                );
            } else {
                $recordTraceEvent($row, $kind, $section, $ts, 'Forward logged — pending handoff to next section');
            }
            if ($section !== $cashiersSection && isset($open[$section])) {
                $pendingForward[$section] = $ts;
            }
            continue;
        }

        if ($kind === 'archive' && $section === $cashiersSection && isset($open[$section])) {
            $recordTraceSegment(
                $section,
                $open[$section],
                $ts,
                'Cashiers Unit received voucher',
                'Archived / paid by Cashiers Unit'
            );
            unset($open[$section], $pendingForward[$section]);
            $recordTraceEvent($row, $kind, $section, $ts, 'Closed Cashiers Unit processing time');
            continue;
        }

        if ($kind === 'archive') {
            unset($open[$section], $pendingForward[$section]);
            $recordTraceEvent($row, $kind, $section, $ts, 'Archive logged — section clock cleared');
        }
    }

    foreach ($pendingForward as $section => $forwardTs) {
        if ($section === $cashiersSection || !isset($open[$section])) {
            continue;
        }
        $recordTraceSegment(
            $section,
            $open[$section],
            $forwardTs,
            'Section received voucher',
            'Section forwarded voucher (in transit — counted until forward)'
        );
        unset($open[$section], $pendingForward[$section]);
    }

    if ($open !== []) {
        $inProgress = ($openEndTs === null || $openEndTs <= 0);
        $fallbackEnd = $inProgress ? time() : $openEndTs;
        foreach ($open as $section => $startTs) {
            if ($startTs <= 0 || (!$inProgress && $fallbackEnd <= $startTs)) {
                continue;
            }
            $endTs = $inProgress && $fallbackEnd <= $startTs ? time() : $fallbackEnd;
            $recordTraceSegment(
                $section,
                $startTs,
                $endTs,
                'Section received voucher',
                ($openEndTs !== null && $openEndTs > 0)
                    ? 'Voucher status datetime (still open at section)'
                    : 'Latest activity / current time (still open at section)'
            );
        }
    }

    return $totals;
}

/**
 * Parse "Name: text, Name2: text2" combined remarks into ordered segments.
 *
 * @return list<string>
 */
function voucher_tracking_remark_body_is_empty(string $body): bool
{
    $body = trim($body);
    $body = trim($body, " \t\n\r\0\x0B,;");
    if ($body === '' || strcasecmp($body, 'N/A') === 0) {
        return true;
    }

    // "JESSA F. BANJAWAN:" or "JESSA F. BANJAWAN:, JESSA F. BANJAWAN:"
    if (preg_match('/^[^,]+?:\s*$/u', $body)) {
        return true;
    }

    return (bool) preg_match('/^(?:[^,]+?:\s*,\s*)*[^,]+?:\s*$/u', $body);
}

function voucher_tracking_parse_combined_remark_segments(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '' || strcasecmp($raw, 'N/A') === 0) {
        return [];
    }

    if (!preg_match_all('/(?:^|,\s*)([^,]+?):/', $raw, $matches, PREG_OFFSET_CAPTURE) || empty($matches[0])) {
        return voucher_tracking_remark_body_is_empty($raw) ? [] : [$raw];
    }

    $segments = [];
    $count = count($matches[0]);
    for ($i = 0; $i < $count; $i++) {
        $name = trim((string) ($matches[1][$i][0] ?? ''));
        $full = (string) ($matches[0][$i][0] ?? '');
        $fullStart = (int) ($matches[0][$i][1] ?? 0);
        $bodyStart = $fullStart + strlen($full);
        $bodyEnd = ($i + 1 < $count) ? (int) $matches[0][$i + 1][1] : strlen($raw);
        $body = trim(substr($raw, $bodyStart, max(0, $bodyEnd - $bodyStart)));
        $body = preg_replace('/(?:,\s*[^,]+?:\s*)+$/', '', $body) ?? $body;
        $body = trim($body, " \t\n\r\0\x0B,;");
        if ($name === '' || voucher_tracking_remark_body_is_empty($body)) {
            continue;
        }
        $segments[] = $name . ': ' . $body;
    }

    return $segments;
}

/** Drop "Name:" / "Name: , Name:" segments with no remark text. */
function voucher_tracking_strip_empty_combined_remark_segments(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || strcasecmp($raw, 'N/A') === 0) {
        return $raw === '' ? '' : $raw;
    }

    $segments = voucher_tracking_parse_combined_remark_segments($raw);
    if ($segments === []) {
        return '';
    }

    return implode(', ', $segments);
}

/** Latest "Name: text" segment from combined remarks (for badge display). */
function voucher_tracking_parse_latest_remark_segment(string $raw): string
{
    $segments = voucher_tracking_parse_combined_remark_segments($raw);
    if ($segments === []) {
        return '';
    }

    return (string) end($segments);
}

/**
 * Build combined remarks from voucher_action_logs rows (chronological, de-duplicated segments).
 *
 * @param list<array{remarks?: string, action_by?: string, datetime_action?: string}> $logs
 */
function voucher_tracking_build_combined_remarks_from_action_logs(array $logs): string
{
    if ($logs === []) {
        return '';
    }

    usort($logs, static function (array $a, array $b): int {
        $tsA = strtotime(trim((string) ($a['datetime_action'] ?? '')));
        $tsB = strtotime(trim((string) ($b['datetime_action'] ?? '')));
        if ($tsA !== false && $tsB !== false && $tsA !== $tsB) {
            return $tsA <=> $tsB;
        }

        return 0;
    });

    $seen = [];
    $ordered = [];
    foreach ($logs as $log) {
        $raw = trim((string) ($log['remarks'] ?? ''));
        if ($raw === '' || strcasecmp($raw, 'N/A') === 0) {
            continue;
        }

        foreach (voucher_tracking_parse_combined_remark_segments($raw) as $segment) {
            if ($segment === '' || isset($seen[$segment])) {
                continue;
            }
            $seen[$segment] = true;
            $ordered[] = $segment;
        }
    }

    return implode(', ', $ordered);
}

/**
 * Prefer action-log history when tracking remarks are empty or pay-overwritten.
 *
 * @param list<array{remarks?: string, action_by?: string, datetime_action?: string}> $logs
 */
function voucher_tracking_resolve_combined_remarks(string $trackingRemarks, array $logs): string
{
    $trackingRemarks = trim($trackingRemarks);
    $fromLogs = voucher_tracking_build_combined_remarks_from_action_logs($logs);

    if ($fromLogs === '') {
        return voucher_tracking_strip_empty_combined_remark_segments($trackingRemarks);
    }

    if ($trackingRemarks === '' || strcasecmp($trackingRemarks, 'N/A') === 0) {
        return voucher_tracking_strip_empty_combined_remark_segments($fromLogs);
    }

    if (strcasecmp($trackingRemarks, 'Payment Processed') === 0) {
        return voucher_tracking_strip_empty_combined_remark_segments($fromLogs);
    }

    $merged = voucher_tracking_build_combined_remarks_from_action_logs(
        array_merge(
            [['remarks' => $trackingRemarks, 'datetime_action' => '']],
            $logs
        )
    );

    $resolved = $merged !== '' ? $merged : $trackingRemarks;

    return voucher_tracking_strip_empty_combined_remark_segments($resolved);
}

/**
 * @param list<string> $processingNos
 * @return array<string, list<array{action: string, action_by: string, action_from: string, datetime_action: string, remarks: string}>>
 */
function voucher_tracking_fetch_action_logs_grouped(object $pdo, array $processingNos): array
{
    $processingNos = array_values(array_unique(array_filter(array_map(
        static fn($pn): string => trim((string) $pn),
        $processingNos
    ))));
    if ($processingNos === []) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($processingNos), '?'));
    $sql = "SELECT processing_no, action, action_by, action_from, datetime_action, remarks
            FROM voucher_action_logs
            WHERE processing_no IN ({$placeholders})
            ORDER BY processing_no ASC, datetime_action ASC, id ASC";

    $stmt = $pdo->prepare($sql);
    foreach ($processingNos as $i => $pn) {
        $stmt->bindValue($i + 1, $pn, PDO::PARAM_STR);
    }
    $stmt->execute();

    $grouped = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $pn = trim((string) ($row['processing_no'] ?? ''));
        if ($pn === '') {
            continue;
        }
        if (!isset($grouped[$pn])) {
            $grouped[$pn] = [];
        }
        $grouped[$pn][] = [
            'action' => (string) ($row['action'] ?? ''),
            'action_by' => (string) ($row['action_by'] ?? ''),
            'action_from' => (string) ($row['action_from'] ?? ''),
            'datetime_action' => (string) ($row['datetime_action'] ?? ''),
            'remarks' => (string) ($row['remarks'] ?? ''),
        ];
    }

    return $grouped;
}

/**
 * Most recent processing activity for dashboard-unit actions on a voucher.
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 */
function voucher_tracking_voucher_last_processed_ts(array $trackingRow, array $actions, ?object $pdo = null): int
{
    $statusTs = strtotime((string) ($trackingRow['datetime_status'] ?? ''));
    if ($statusTs !== false) {
        return $statusTs;
    }

    $max = 0;
    $userCache = [];
    foreach ($actions as $row) {
        $section = voucher_tracking_dashboard_section_from_action_row($row, $pdo, $userCache);
        if (!voucher_tracking_is_dashboard_section($section)) {
            continue;
        }

        $kind = voucher_tracking_action_kind($row['action'] ?? '');
        if (!in_array($kind, ['receive', 'forward', 'return', 'archive', 'process'], true)) {
            continue;
        }

        $ts = strtotime((string) ($row['datetime_action'] ?? ''));
        if ($ts !== false && $ts > $max) {
            $max = $ts;
        }
    }

    $encodedTs = strtotime((string) ($trackingRow['datetime_encoded'] ?? ''));
    if ($encodedTs !== false && $encodedTs > $max) {
        return $encodedTs;
    }

    return $max;
}

/**
 * Explain total processing time for dashboard breakdown (paid vouchers).
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @return array{
 *   start_section: string,
 *   start: string,
 *   end: string,
 *   seconds: int,
 *   label: string,
 *   start_source: string,
 *   end_source: string,
 *   pause_seconds: int,
 *   calendar_days: list<array<string, mixed>>,
 *   data_sources: list<string>
 * }
 */
function voucher_tracking_build_total_processing_breakdown(
    object $pdo,
    array $trackingRow,
    array $actions,
    ?int $endTs
): array {
    $pn = trim((string) ($trackingRow['processing_no'] ?? ''));
    $voucherType = trim((string) ($trackingRow['voucher_type'] ?? ''));
    if ($voucherType === '' && $pn !== '') {
        $voucherType = voucher_fetch_stored_voucher_type($pdo, $pn);
    }

    $resolved = voucher_tracking_resolve_total_processing_start(
        $actions,
        $voucherType,
        (string) ($trackingRow['datetime_encoded'] ?? ''),
        $pdo
    );
    $startSection = $resolved['start_section'];
    $startTs = $resolved['start_ts'];
    $startSource = $resolved['start_source'];

    $dataSources = [
        'voucher_action_logs (action, action_by, action_from, datetime_action)',
        'voucher_tracking (datetime_encoded, datetime_status, total_processing_time)',
        'processing_calendar_days (holidays, special orders, half days, custom hours from the dashboard Calendar tab)',
        'user_group (actor designation/section for section mapping)',
    ];

    if ($endTs === null || $endTs <= 0) {
        $statusTs = strtotime((string) ($trackingRow['datetime_status'] ?? ''));
        $endTs = $statusTs !== false ? $statusTs : null;
    }

    $emptyMeasured = [
        'gross_seconds' => 0,
        'pause_seconds' => 0,
        'seconds' => 0,
        'gross_label' => '0 seconds',
        'pause_label' => '0 seconds',
        'label' => '',
        'pause_intervals' => [],
    ];

    if ($startTs === null || $endTs === null || $endTs < $startTs) {
        return array_merge($emptyMeasured, [
            'metric' => 'TPT',
            'start_section' => $startSection,
            'start' => '',
            'end' => $endTs !== null ? date('Y-m-d H:i:s', $endTs) : '',
            'start_source' => $startSource,
            'end_source' => 'voucher_tracking.datetime_status (paid/processed)',
            'calendar_days' => [],
            'data_sources' => $dataSources,
        ]);
    }

    $measured = voucher_tracking_measure_work_window($startTs, $endTs, $actions, $pdo);
    $calendarDays = voucher_tracking_calendar_days_in_range($startTs, $endTs, $pdo);
    $appliedCalendar = 0;
    foreach ($calendarDays as $calendarDay) {
        if (!empty($calendarDay['applied'])) {
            $appliedCalendar++;
        }
    }
    $endSource = 'voucher_tracking.datetime_status (paid/processed)';
    if ($measured['pause_seconds'] > 0) {
        $endSource .= '; excludes ' . $measured['pause_label']
            . ' while returned and waiting to be received';
    }
    if ($appliedCalendar > 0) {
        $endSource .= '; applies ' . $appliedCalendar . ' dashboard Calendar day(s) in this window';
    }

    return array_merge($measured, [
        'metric' => 'TPT',
        'start_section' => $startSection,
        'start' => date('Y-m-d H:i:s', $startTs),
        'end' => date('Y-m-d H:i:s', $endTs),
        'start_source' => $startSource,
        'end_source' => $endSource,
        'calendar_days' => $calendarDays,
        'data_sources' => $dataSources,
    ]);
}

/**
 * Post-Accounting Processing Time: first Accounting processing receive (not ICU) through paid.
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @param array<string, array<string, mixed>|null> $userCache
 * @return array<string, mixed>
 */
function voucher_tracking_build_papt_breakdown(
    object $pdo,
    array $trackingRow,
    array $actions,
    ?int $endTs,
    array &$userCache = []
): array {
    $startTs = voucher_tracking_first_accounting_processing_receive_ts($actions, $pdo, $userCache);
    $startSource = 'voucher_action_logs — earliest "Received by" at Accounting Unit for processing (excludes ICU)';
    $dataSources = [
        'voucher_action_logs (Received by Accounting Unit / Processor / Accountant III)',
        'voucher_tracking.datetime_status (paid/processed)',
        'processing_calendar_days',
        'user_group (ICU vs Accounting designations)',
    ];

    if ($endTs === null || $endTs <= 0) {
        $statusTs = strtotime((string) ($trackingRow['datetime_status'] ?? ''));
        $endTs = $statusTs !== false ? $statusTs : null;
    }

    $emptyMeasured = [
        'gross_seconds' => 0,
        'pause_seconds' => 0,
        'seconds' => 0,
        'gross_label' => '0 seconds',
        'pause_label' => '0 seconds',
        'label' => '',
        'pause_intervals' => [],
    ];

    if ($startTs === null || $endTs === null || $endTs < $startTs) {
        return array_merge($emptyMeasured, [
            'metric' => 'PAPT',
            'start_section' => 'Accounting Unit',
            'start' => '',
            'end' => $endTs !== null ? date('Y-m-d H:i:s', $endTs) : '',
            'start_source' => $startSource,
            'end_source' => 'voucher_tracking.datetime_status (paid/processed)',
            'calendar_days' => [],
            'data_sources' => $dataSources,
        ]);
    }

    $measured = voucher_tracking_measure_work_window($startTs, $endTs, $actions, $pdo);
    $calendarDays = voucher_tracking_calendar_days_in_range($startTs, $endTs, $pdo);

    return array_merge($measured, [
        'metric' => 'PAPT',
        'start_section' => 'Accounting Unit',
        'start' => date('Y-m-d H:i:s', $startTs),
        'end' => date('Y-m-d H:i:s', $endTs),
        'start_source' => $startSource,
        'end_source' => 'voucher_tracking.datetime_status (paid/processed)',
        'calendar_days' => $calendarDays,
        'data_sources' => $dataSources,
    ]);
}

/**
 * Worked example for the dashboard formula tab (one voucher).
 *
 * @param list<array{action?: string, action_from?: string, action_by?: string, datetime_action?: string}> $actions
 * @return array<string, mixed>
 */
function voucher_tracking_build_formula_sample(object $pdo, array $trackingRow, array $actions): array
{
    $userCache = [];
    $trace = [];
    $statusTs = strtotime((string) ($trackingRow['datetime_status'] ?? ''));
    $endTs = $statusTs !== false ? $statusTs : null;
    voucher_tracking_section_durations_from_actions(
        $actions,
        $endTs,
        $pdo,
        $userCache,
        trim((string) ($trackingRow['status'] ?? '')),
        trim((string) ($trackingRow['total_processing_time'] ?? '')),
        $trace
    );

    $tpt = voucher_tracking_build_total_processing_breakdown($pdo, $trackingRow, $actions, $endTs);
    $papt = voucher_tracking_build_papt_breakdown($pdo, $trackingRow, $actions, $endTs, $userCache);

    return [
        'processing_no' => trim((string) ($trackingRow['processing_no'] ?? '')),
        'payee' => trim((string) ($trackingRow['payee'] ?? '')),
        'dv_no' => trim((string) ($trackingRow['dv_no'] ?? '')),
        'voucher_type' => trim((string) ($trackingRow['voucher_type'] ?? '')),
        'tpt' => $tpt,
        'papt' => $papt,
        'section_trace' => is_array($trace) ? $trace : ['events' => [], 'segments' => []],
    ];
}

/** Slim columns for dashboard fetch (avoids loading unused wide/text columns). */
function voucher_tracking_dashboard_fetch_columns_sql(): string
{
    return 'vt.processing_no, vt.payee, vt.dv_no, vt.voucher_type, vt.amount, vt.charged_amount, vt.voucher_date,'
        . ' vt.status, vt.datetime_status, vt.total_processing_time, vt.datetime_encoded';
}

/**
 * Aggregate chart/stat metrics from dashboard voucher rows (server-side).
 *
 * @param list<array<string, mixed>> $rows
 * @return array{
 *   voucherType: array<string, int>,
 *   amountByType: array<string, float>,
 *   amountByTypeGross: array<string, float>,
 *   amountByTypeNet: array<string, float>,
 *   monthly: array<string, int>,
 *   totalEntries: int,
 *   totalAmount: float,
 *   totalGross: float,
 *   totalNet: float,
 *   hasDistinctNet: bool
 * }
 */
function voucher_tracking_dashboard_build_analytics_stats(array $rows): array
{
    require_once __DIR__ . '/amount_helper.inc.php';

    $stats = [
        'voucherType' => [],
        'amountByType' => [],
        'amountByTypeGross' => [],
        'amountByTypeNet' => [],
        'monthly' => [],
        'totalEntries' => 0,
        'totalAmount' => 0.0,
        'totalGross' => 0.0,
        'totalNet' => 0.0,
        'hasDistinctNet' => false,
    ];

    foreach ($rows as $row) {
        $voucherType = trim((string) ($row['voucher_type'] ?? ''));
        if ($voucherType === '') {
            $voucherType = 'Unknown';
        }
        $stats['voucherType'][$voucherType] = ($stats['voucherType'][$voucherType] ?? 0) + 1;

        $grossRaw = amount_pdo_value_to_string($row['amount'] ?? '');
        $grossNormalized = normalize_amount_string($grossRaw);
        $grossAmount = $grossNormalized !== '' ? (float) $grossNormalized : 0.0;

        $effective = amount_resolve_charged_or_amount($row['charged_amount'] ?? '', $row['amount'] ?? '');
        $netNormalized = normalize_amount_string($effective);
        $netAmount = $netNormalized !== '' ? (float) $netNormalized : 0.0;

        if (
            amount_is_non_zero($row['charged_amount'] ?? null)
            && !amounts_equal_string($grossRaw, amount_pdo_value_to_string($row['charged_amount'] ?? ''))
        ) {
            $stats['hasDistinctNet'] = true;
        }

        $stats['amountByTypeGross'][$voucherType] = ($stats['amountByTypeGross'][$voucherType] ?? 0.0) + $grossAmount;
        $stats['amountByTypeNet'][$voucherType] = ($stats['amountByTypeNet'][$voucherType] ?? 0.0) + $netAmount;
        $stats['amountByType'][$voucherType] = ($stats['amountByType'][$voucherType] ?? 0.0) + $netAmount;

        $voucherDate = trim((string) ($row['voucher_date'] ?? ''));
        if ($voucherDate !== '') {
            $ts = strtotime($voucherDate);
            if ($ts !== false) {
                $monthYear = date('M Y', $ts);
                $stats['monthly'][$monthYear] = ($stats['monthly'][$monthYear] ?? 0) + 1;
            }
        }

        $stats['totalEntries']++;
        $stats['totalGross'] += $grossAmount;
        $stats['totalNet'] += $netAmount;
        $stats['totalAmount'] += $netAmount;
    }

    return $stats;
}

/** Static rules text for dashboard processing-time calculation breakdown. */
function voucher_tracking_dashboard_timing_calculation_rules(): array
{
    return [
        'Section time starts when a voucher is received by that section (Received by log).',
        'Encoding and forwarding by a process-section user (e.g. Cashiers) before receive does not count.',
        'After a return, total processing time pauses until the next processor receives the voucher.',
        'Non-cashier sections end when the next section receives the voucher, or at forward if still in transit.',
        'Cashiers Unit ends when the voucher is processed or paid.',
        'Only Monday through Thursday office hours count (7:00 AM to 6:00 PM, until 7:00 PM max). Fridays, Saturdays, and Sundays are excluded.',
        'Days on the dashboard Calendar tab (national/local holidays, special orders, half days, custom hours) are excluded or reduced in both section time and total processing time.',
        'Total processing time (TPT) runs from first receive at Planning (or TSD-ENGP for e-NGP) through paid/processed datetime. Encoding time before the first process-section receive is not counted.',
        'Post-Accounting Processing Time (PAPT) starts at the first Received by Accounting Unit / Processor / Accountant III for processing. ICU receive is not a PAPT start.',
    ];
}

/**
 * Build section timing summary and per-voucher breakdown for dashboard analytics.
 *
 * @param list<array<string, mixed>> $voucherRows voucher_tracking rows
 * @return array{
 *   sections: list<string>,
 *   summary: list<array{section: string, count: int, avg_seconds: int, min_seconds: int, max_seconds: int, avg_label: string, min_label: string, max_label: string}>,
 *   by_voucher: list<array{processing_no: string, payee: string, dv_no: string, total_processing_time: string, sections: array<string, int>, sections_label: array<string, string>}>
 * }
 */
function voucher_tracking_build_section_timing_report(
    object $pdo,
    array $voucherRows,
    ?array $breakdownSections = null,
    ?int $recentVoucherLimit = null,
    bool $includeCalculationBreakdown = false,
    bool $includeFormulaSample = false,
    bool $includeCalculationTraces = false
): array {
    $processingNos = [];
    $rowByPn = [];
    foreach ($voucherRows as $row) {
        $pn = trim((string) ($row['processing_no'] ?? ''));
        if ($pn === '') {
            continue;
        }
        $processingNos[] = $pn;
        $rowByPn[$pn] = $row;
    }

    $logsByPn = voucher_tracking_fetch_action_logs_grouped($pdo, $processingNos);
    $archivedProcessingNos = voucher_tracking_archived_processing_nos($pdo, $processingNos);
    $sections = $breakdownSections ?? voucher_tracking_dashboard_breakdown_sections();
    $sectionLookup = array_flip($sections);
    $sectionBuckets = [];
    $allSections = [];
    $byVoucher = [];
    $calculationBreakdown = [];
    $userCache = [];

    foreach ($processingNos as $pn) {
        $trackingRow = $rowByPn[$pn] ?? [];
        $openEndTs = null;
        $statusTs = strtotime((string) ($trackingRow['datetime_status'] ?? ''));
        if ($statusTs !== false) {
            $openEndTs = $statusTs;
        }

        $calculationTrace = $includeCalculationTraces ? [] : null;
        $durations = [];
        if (!$includeCalculationBreakdown || $includeCalculationTraces) {
            $durations = voucher_tracking_section_durations_from_actions(
                $logsByPn[$pn] ?? [],
                $openEndTs,
                $pdo,
                $userCache,
                trim((string) ($trackingRow['status'] ?? '')),
                trim((string) ($trackingRow['total_processing_time'] ?? '')),
                $calculationTrace
            );
        }
        $labels = [];
        foreach ($durations as $section => $seconds) {
            if ($seconds <= 0 || !isset($sectionLookup[$section])) {
                continue;
            }
            $allSections[$section] = true;
            $sectionBuckets[$section] = $sectionBuckets[$section] ?? [];
            $sectionBuckets[$section][] = $seconds;
            $labels[$section] = voucher_tracking_format_duration_seconds($seconds);
        }

        $totalProcessingTime = '';
        $paptLabel = '';
        $isPaid = voucher_tracking_is_paid($pdo, $trackingRow, $archivedProcessingNos);
        $voucherActions = $logsByPn[$pn] ?? [];
        if ($isPaid) {
            if ($openEndTs !== null && $openEndTs > 0) {
                $totalSeconds = voucher_tracking_dashboard_total_processing_seconds(
                    $pdo,
                    $pn,
                    $openEndTs,
                    trim((string) ($trackingRow['voucher_type'] ?? '')),
                    trim((string) ($trackingRow['datetime_encoded'] ?? '')),
                    $voucherActions
                );
                if ($totalSeconds !== null) {
                    $totalProcessingTime = voucher_tracking_format_turnaround_seconds($totalSeconds);
                }
                $paptStartTs = voucher_tracking_first_accounting_processing_receive_ts(
                    $voucherActions,
                    $pdo,
                    $userCache
                );
                if ($paptStartTs !== null && $openEndTs >= $paptStartTs) {
                    $paptMeasured = voucher_tracking_measure_work_window(
                        $paptStartTs,
                        $openEndTs,
                        $voucherActions,
                        $pdo
                    );
                    if ($paptMeasured['seconds'] > 0) {
                        $paptLabel = $paptMeasured['label'];
                    }
                }
            }
            if ($totalProcessingTime === '') {
                $totalProcessingTime = trim((string) ($trackingRow['total_processing_time'] ?? ''));
            }
        }

        $voucherEntry = [
            'processing_no' => $pn,
            'payee' => trim((string) ($trackingRow['payee'] ?? '')),
            'dv_no' => trim((string) ($trackingRow['dv_no'] ?? '')),
            'total_processing_time' => $totalProcessingTime,
            'papt' => $paptLabel,
            'sections' => array_intersect_key($durations, $sectionLookup),
            'sections_label' => $labels,
            'last_processed_ts' => $openEndTs
                ?? (strtotime((string) ($trackingRow['datetime_encoded'] ?? '')) ?: 0),
        ];
        if ($includeCalculationTraces) {
            $voucherEntry['calculation'] = [
                'section_trace' => is_array($calculationTrace) ? $calculationTrace : ['events' => [], 'segments' => []],
                'total' => $isPaid
                    ? voucher_tracking_build_total_processing_breakdown(
                        $pdo,
                        $trackingRow,
                        $voucherActions,
                        $openEndTs
                    )
                    : null,
                'papt' => $isPaid
                    ? voucher_tracking_build_papt_breakdown(
                        $pdo,
                        $trackingRow,
                        $voucherActions,
                        $openEndTs,
                        $userCache
                    )
                    : null,
            ];
        }
        $byVoucher[] = $voucherEntry;
    }

    foreach ($sections as $section) {
        if (!isset($allSections[$section])) {
            $allSections[$section] = false;
        }
    }

    $summary = [];
    foreach ($sections as $section) {
        $values = $sectionBuckets[$section] ?? [];
        if ($values === []) {
            continue;
        }
        $avg = (int) round(array_sum($values) / count($values));
        $min = min($values);
        $max = max($values);
        $summary[] = [
            'section' => $section,
            'count' => count($values),
            'avg_seconds' => $avg,
            'min_seconds' => $min,
            'max_seconds' => $max,
            'avg_label' => voucher_tracking_format_duration_seconds($avg),
            'min_label' => voucher_tracking_format_duration_seconds($min),
            'max_label' => voucher_tracking_format_duration_seconds($max),
        ];
    }

    usort($byVoucher, static function (array $a, array $b): int {
        $cmp = ($b['last_processed_ts'] ?? 0) <=> ($a['last_processed_ts'] ?? 0);
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp((string) ($b['processing_no'] ?? ''), (string) ($a['processing_no'] ?? ''));
    });

    $recentLimit = $recentVoucherLimit ?? voucher_tracking_dashboard_recent_voucher_limit();
    $maxLimit = max(
        voucher_tracking_dashboard_recent_voucher_limit(),
        voucher_tracking_dashboard_calculation_search_limit()
    );
    $recentLimit = max(1, min($maxLimit, $recentLimit));
    $byVoucherRecent = array_slice($byVoucher, 0, $recentLimit);

    $result = [
        'sections' => $sections,
        'by_voucher_sections' => voucher_tracking_dashboard_breakdown_voucher_column_sections(),
        'summary' => $summary,
        'by_voucher' => $byVoucherRecent,
        'by_voucher_limit' => $recentLimit,
    ];

    if ($includeFormulaSample) {
        $sampleCandidates = $byVoucher;
        usort(
            $sampleCandidates,
            static fn(array $a, array $b): int => strcmp(
                (string) ($a['processing_no'] ?? ''),
                (string) ($b['processing_no'] ?? '')
            )
        );
        $samplePn = trim((string) (($sampleCandidates[0]['processing_no'] ?? '')));
        if ($samplePn !== '' && isset($rowByPn[$samplePn])) {
            $result['formula_sample'] = voucher_tracking_build_formula_sample(
                $pdo,
                $rowByPn[$samplePn],
                $logsByPn[$samplePn] ?? []
            );
        }
    }

    if ($includeCalculationBreakdown) {
        $calculationBreakdown = array_map(
            static fn(array $row): array => [
                'processing_no' => $row['processing_no'] ?? '',
                'payee' => $row['payee'] ?? '',
                'dv_no' => $row['dv_no'] ?? '',
                'total_processing_time' => $row['total_processing_time'] ?? '',
                'papt' => $row['papt'] ?? '',
                'sections_label' => $row['sections_label'] ?? [],
                'calculation' => $row['calculation'] ?? null,
            ],
            $byVoucherRecent
        );
        $result['calculation_breakdown'] = [
            'rules' => voucher_tracking_dashboard_timing_calculation_rules(),
            'data_sources' => [
                'voucher_action_logs',
                'voucher_tracking',
                'processing_calendar_days',
                'user_group',
            ],
            'vouchers' => $calculationBreakdown,
        ];
    }

    return $result;
}
