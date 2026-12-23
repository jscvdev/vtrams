<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/components/helpers/amount_helper.inc.php';
require_once __DIR__ . '/../../core/components/helpers/voucher_tracking_helper.inc.php';
require_once __DIR__ . '/../../core/components/helpers/voucher_retract_schema_helper.inc.php';
require_once __DIR__ . '/../voucher_module/voucher.model.inc.php';

function incoming_voucher_sent_delete_from_incoming(object $pdo, string $processing_no) {
    $query = "DELETE FROM voucher_incoming WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function incoming_voucher_delete_from_sent(object $pdo, string $processing_no) {
    $query = "DELETE FROM voucher_sent WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

/**
 * Mirror a returned voucher into Sent so the returner can recall a routing mistake
 * until the target receives it.
 */
function voucher_return_copy_incoming_to_sent(object $pdo, string $processing_no): bool
{
    incoming_voucher_delete_from_sent($pdo, $processing_no);

    $select = $pdo->prepare('SELECT * FROM voucher_incoming WHERE processing_no = :processing_no LIMIT 1');
    $select->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $select->execute();
    $row = $select->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }

    $processHistory = (string) ($row['process_history'] ?? '');
    if ($processHistory === '' && function_exists('voucher_tracking_fetch_process_history')) {
        $processHistory = voucher_tracking_fetch_process_history($pdo, $processing_no);
    }

    $query = 'INSERT INTO voucher_sent (
                    processing_no,
                    dv_no,
                    ors_no,
                    ada_check_no,
                    payee,
                    address,
                    particulars,
                    amount,
                    charged_amount,
                    voucher_type,
                    voucher_date,
                    tin_employee_no,
                    datetime_forwarded,
                    sender_udc,
                    receiver_udc,
                    office_from,
                    office_to,
                    encoded_by,
                    encoded_from,
                    datetime_encoded,
                    forwarded_by,
                    process_status,
                    remarks,
                    sender_remarks,
                    supporting_documents,
                    coa_options,
                    coa_category,
                    coa_subsection,
                    process_history
                ) VALUES (
                    :processing_no,
                    :dv_no,
                    :ors_no,
                    :ada_check_no,
                    :payee,
                    :address,
                    :particulars,
                    :amount,
                    :charged_amount,
                    :voucher_type,
                    :voucher_date,
                    :tin_employee_no,
                    :datetime_forwarded,
                    :sender_udc,
                    :receiver_udc,
                    :office_from,
                    :office_to,
                    :encoded_by,
                    :encoded_from,
                    :datetime_encoded,
                    :forwarded_by,
                    :process_status,
                    :remarks,
                    :sender_remarks,
                    :supporting_documents,
                    :coa_options,
                    :coa_category,
                    :coa_subsection,
                    :process_history
                )';
    $statement = $pdo->prepare($query);
    $statement->bindValue(':processing_no', (string) ($row['processing_no'] ?? $processing_no), PDO::PARAM_STR);
    $statement->bindValue(':dv_no', (string) ($row['dv_no'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':ors_no', (string) ($row['ors_no'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':ada_check_no', (string) ($row['ada_check_no'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':payee', (string) ($row['payee'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':address', (string) ($row['address'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':particulars', (string) ($row['particulars'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':amount', (string) ($row['amount'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':charged_amount', $row['charged_amount'] ?? null);
    $statement->bindValue(':voucher_type', (string) ($row['voucher_type'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':voucher_date', (string) ($row['voucher_date'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':tin_employee_no', (string) ($row['tin_employee_no'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':datetime_forwarded', (string) ($row['datetime_forwarded'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':sender_udc', (string) ($row['sender_udc'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':receiver_udc', (string) ($row['receiver_udc'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':office_from', (string) ($row['office_from'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':office_to', (string) ($row['office_to'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':encoded_by', (string) ($row['encoded_by'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':encoded_from', (string) ($row['encoded_from'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':datetime_encoded', (string) ($row['datetime_encoded'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':forwarded_by', (string) ($row['forwarded_by'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':process_status', (string) ($row['process_status'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':remarks', (string) ($row['remarks'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':sender_remarks', (string) ($row['sender_remarks'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':supporting_documents', $row['supporting_documents'] ?? null);
    $statement->bindValue(':coa_options', $row['coa_options'] ?? null);
    $statement->bindValue(':coa_category', $row['coa_category'] ?? null);
    $statement->bindValue(':coa_subsection', $row['coa_subsection'] ?? null);
    $statement->bindValue(':process_history', $processHistory, PDO::PARAM_STR);
    $statement->execute();

    return $statement->rowCount() > 0;
}

function voucher_incoming_sent_to_receiving(object $pdo, string $ors_no, string $ada_check_no, string $processing_no, string $dv_no, string $payee, string $address, string $particulars, string $tin_employee_no, string $amount, string $voucher_type, string $voucher_date, string $datetime_action, string $office_from, string $office_to, string $sender_udc, string $receiver_udc, 
string $encoded_by, string $encoded_from, string $datetime_encoded, string $process_status, string $combined_remarks) {
    $grossAmount = $amount;
    $charged_amount = null;
    $supporting_documents = null;
    $process_history = null;
    $transmit = 'No';

    // Preserve gross/charged from incoming; POST amount may be the effective net value.
    $selectQuery = 'SELECT amount, charged_amount, supporting_documents, process_history FROM voucher_incoming WHERE processing_no = :processing_no';
    $selectStmt = $pdo->prepare($selectQuery);
    $selectStmt->bindParam(':processing_no', $processing_no);
    $selectStmt->execute();
    if ($row = $selectStmt->fetch(PDO::FETCH_ASSOC)) {
        $resolvedAmounts = voucher_resolve_stored_amounts($row, $grossAmount);
        $grossAmount = $resolvedAmounts['gross'];
        $charged_amount = $resolvedAmounts['charged'];
        $supporting_documents = $row['supporting_documents'] ?? null;
        $histValue = trim((string) ($row['process_history'] ?? ''));
        if ($histValue !== '') {
            $process_history = $histValue;
        }
    }
    if ($process_history === null) {
        try {
            $histStmt = $pdo->prepare('SELECT process_history FROM voucher_tracking WHERE processing_no = :processing_no LIMIT 1');
            $histStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
            $histStmt->execute();
            $histRow = $histStmt->fetch(PDO::FETCH_ASSOC);
            $histValue = trim((string) ($histRow['process_history'] ?? ''));
            if ($histValue !== '') {
                $process_history = $histValue;
            }
        } catch (PDOException $e) {
            // Best-effort: proceed without process_history if unavailable.
        }
    }

    $amount = voucher_prepare_stored_amount($pdo, $grossAmount);

    $query = "INSERT INTO voucher_receiving (processing_no, ors_no, ada_check_no, dv_no, payee, address, particulars, tin_employee_no, amount, charged_amount, voucher_type, voucher_date, datetime_forwarded, office_from, office_to, sender_udc, receiver_udc, encoded_by, encoded_from, datetime_encoded, forwarded_by, transmit, process_status, remarks, sender_remarks, supporting_documents, process_history) 
                        VALUES (:processing_no, :ors_no, :ada_check_no, :dv_no, :payee, :address, :particulars, :tin_employee_no, :amount, :charged_amount, :voucher_type, :voucher_date, :datetime_forwarded, :office_from, :office_to, :sender_udc, :receiver_udc, :encoded_by, :encoded_from, :datetime_encoded, :forwarded_by, :transmit, :process_status, :remarks, :sender_remarks, :supporting_documents, :process_history)";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);
    $statement->bindParam(":ors_no",$ors_no);
    $statement->bindParam(":ada_check_no",$ada_check_no);
    $statement->bindParam(":dv_no",$dv_no);
    $statement->bindParam(":payee",$payee);
    $statement->bindParam(":address",$address);
    $statement->bindParam(":particulars",$particulars);
    $statement->bindParam(":tin_employee_no",$tin_employee_no);
    $statement->bindValue(":amount", $amount, PDO::PARAM_STR);
    $statement->bindValue(':charged_amount', $charged_amount, $charged_amount === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindParam(":voucher_type",$voucher_type);
    $statement->bindParam(":voucher_date",$voucher_date);
    $statement->bindParam(":datetime_forwarded",$datetime_action);
    $statement->bindParam(":office_from",$office_from);
    $statement->bindParam(":office_to",$office_to);
    $statement->bindParam(":sender_udc",$sender_udc);
    $statement->bindParam(":receiver_udc",$receiver_udc);
    $statement->bindParam(":encoded_by",$encoded_by);
    $statement->bindParam(":encoded_from",$encoded_from);
    $statement->bindParam(":datetime_encoded",$datetime_encoded);
    $statement->bindParam(":forwarded_by",$encoded_by);
    $statement->bindParam(":transmit",$transmit);
    $statement->bindParam(":process_status",$process_status);
    $statement->bindParam(":remarks",$combined_remarks);
    $statement->bindParam(":sender_remarks",$combined_remarks);
    $statement->bindParam(":supporting_documents",$supporting_documents);
    $statement->bindParam(":process_history", $process_history);

    $statement->execute();

    return $statement->rowCount() > 0;
}

/** Section/unit of the user returning a voucher (same source as encode "encoded_from"). */
function voucher_return_returner_encoded_from(): string
{
    $section = trim((string) ($_SESSION['logged_user_section'] ?? ''));
    if ($section !== '') {
        return $section;
    }
    $designation = trim((string) ($_SESSION['logged_user_designation'] ?? ''));
    if ($designation === '') {
        return '';
    }
    $parts = array_map('trim', explode(',', $designation));

    return $parts[0] ?? '';
}

/**
 * Keep voucher origin offices from the row; never substitute the returner's office.
 *
 * @return array{office_from: string, encoded_from: string}
 */
function voucher_return_resolve_preserved_offices(string $posted_office_from, string $posted_encoded_from): array
{
    $encoded_from = trim($posted_encoded_from);
    $office_from = voucher_pick_field(trim($posted_office_from), $encoded_from);

    if ($encoded_from === '' && $office_from !== '') {
        $encoded_from = $office_from;
    }

    return [
        'office_from' => $office_from,
        'encoded_from' => $encoded_from,
    ];
}

/**
 * Preserve origin offices from POST, falling back to queue/tracking snapshot (not returner session).
 *
 * @return array{office_from: string, encoded_from: string}
 */
function voucher_return_load_origin_offices(
    object $pdo,
    string $processing_no,
    string $return_source,
    string $posted_office_from,
    string $posted_encoded_from
): array {
    $preserved = voucher_return_resolve_preserved_offices($posted_office_from, $posted_encoded_from);
    if ($preserved['office_from'] !== '' && $preserved['encoded_from'] !== '') {
        return $preserved;
    }

    $snapshot = voucher_return_fetch_encoder_return_snapshot($pdo, $processing_no, $return_source);
    $office_from = voucher_pick_field(
        $preserved['office_from'],
        (string) ($snapshot['office_from'] ?? ''),
        (string) ($snapshot['encoded_from'] ?? '')
    );
    $encoded_from = voucher_pick_field(
        $preserved['encoded_from'],
        (string) ($snapshot['encoded_from'] ?? ''),
        $office_from
    );

    return [
        'office_from' => $office_from,
        'encoded_from' => $encoded_from,
    ];
}

/** @deprecated Use voucher_field_is_placeholder() */
function voucher_return_field_is_placeholder(string $value): bool
{
    return voucher_field_is_placeholder($value);
}

/** @deprecated Use voucher_pick_field() */
function voucher_return_pick_field(string ...$candidates): string
{
    return voucher_pick_field(...$candidates);
}

/**
 * Load current voucher values from the queue, tracking, and dv_entries before return deletes rows.
 *
 * @return array<string, string>
 */
function voucher_return_fetch_encoder_return_snapshot(object $pdo, string $processing_no, string $return_source): array
{
    $snapshot = [];
    $sourceTable = match ($return_source) {
        'forwarding' => 'voucher_receiving',
        'sent' => 'voucher_sent',
        default => 'voucher_incoming',
    };

    try {
        $stmt = $pdo->prepare("SELECT * FROM {$sourceTable} WHERE processing_no = :processing_no LIMIT 1");
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            foreach ($row as $key => $value) {
                if (is_string($key) && $value !== null && $value !== '') {
                    $snapshot[$key] = trim((string) $value);
                }
            }
        }
    } catch (PDOException $e) {
        // Source row may already be gone on retry paths.
    }

    if (!function_exists('voucher_tracking_fetch_by_processing_no')) {
        require_once __DIR__ . '/../../core/components/helpers/voucher_tracking_helper.inc.php';
    }
    $tracking = voucher_tracking_fetch_by_processing_no($pdo, $processing_no);
    if (is_array($tracking)) {
        foreach ($tracking as $key => $value) {
            if (is_string($key) && $value !== null && $value !== '') {
                $snapshot[$key] = trim((string) $value);
            }
        }
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM dv_entries WHERE processing_no = :processing_no LIMIT 1');
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            foreach ($row as $key => $value) {
                if (is_string($key) && $value !== null && $value !== '') {
                    $snapshot[$key] = trim((string) $value);
                }
            }
        }
    } catch (PDOException $e) {
        // dv_entries may be absent on older installs.
    }

    return $snapshot;
}

/**
 * When returning to encoder, keep identifiers and other fields already set downstream.
 *
 * @param array<string, string> $posted
 * @return array<string, string>
 */
function voucher_return_encoder_retention_values(object $pdo, string $processing_no, string $return_source, array $posted): array
{
    if (!function_exists('voucher_fetch_identifiers')) {
        require_once __DIR__ . '/../../core/components/helpers/voucher_tracking_helper.inc.php';
    }

    $snapshot = voucher_return_fetch_encoder_return_snapshot($pdo, $processing_no, $return_source);
    $stored = voucher_fetch_identifiers($pdo, $processing_no);
    $fields = [
        'ors_no',
        'dv_no',
        'ada_check_no',
        'payee',
        'address',
        'particulars',
        'tin_employee_no',
        'amount',
        'voucher_type',
        'voucher_date',
        'coa_options',
        'coa_category',
        'coa_subsection',
    ];

    $retained = [];
    foreach ($fields as $field) {
        if (in_array($field, ['ors_no', 'dv_no', 'ada_check_no'], true)) {
            $retained[$field] = voucher_pick_field(
                $posted[$field] ?? '',
                $snapshot[$field] ?? '',
                $stored[$field] ?? ''
            );
            continue;
        }
        $retained[$field] = voucher_pick_field(
            $posted[$field] ?? '',
            $snapshot[$field] ?? ''
        );
    }

    return $retained;
}

/** Keep dv_entries aligned when a returned voucher is back at the encoder. */
function voucher_return_sync_dv_entry_for_encoder_return(
    object $pdo,
    string $processing_no,
    string $encoded_from,
    string $ors_no,
    string $dv_no,
    string $ada_check_no
): void {
    $encoded_from = trim($encoded_from);
    if ($encoded_from === '' && voucher_field_is_placeholder($ors_no)
        && voucher_field_is_placeholder($dv_no) && voucher_field_is_placeholder($ada_check_no)) {
        return;
    }

    try {
        $existing = [];
        $stmt = $pdo->prepare('SELECT ors_no, dv_no, ada_check_no, encoded_from FROM dv_entries WHERE processing_no = :processing_no LIMIT 1');
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $existing = $row;
        }

        if ($existing === []) {
            return;
        }

        $stored = voucher_fetch_identifiers($pdo, $processing_no);
        $finalOrs = voucher_pick_field($ors_no, (string) ($existing['ors_no'] ?? ''), $stored['ors_no'] ?? '');
        $finalDv = voucher_pick_field($dv_no, (string) ($existing['dv_no'] ?? ''), $stored['dv_no'] ?? '');
        $finalAda = voucher_pick_field($ada_check_no, (string) ($existing['ada_check_no'] ?? ''), $stored['ada_check_no'] ?? '');
        $finalEncodedFrom = voucher_pick_field($encoded_from, (string) ($existing['encoded_from'] ?? ''));

        $stmt = $pdo->prepare(
            'UPDATE dv_entries
             SET encoded_from = :encoded_from,
                 ors_no = :ors_no,
                 dv_no = :dv_no,
                 ada_check_no = :ada_check_no
             WHERE processing_no = :processing_no'
        );
        $stmt->bindValue(':encoded_from', $finalEncodedFrom, PDO::PARAM_STR);
        $stmt->bindValue(':ors_no', $finalOrs, PDO::PARAM_STR);
        $stmt->bindValue(':dv_no', $finalDv, PDO::PARAM_STR);
        $stmt->bindValue(':ada_check_no', $finalAda, PDO::PARAM_STR);
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
    } catch (PDOException $e) {
        // dv_entries may be absent on older installs.
    }
}

/** @deprecated Use voucher_return_sync_dv_entry_for_encoder_return() */
function voucher_return_sync_dv_encoded_from(object $pdo, string $processing_no, string $encoded_from): void
{
    voucher_return_sync_dv_entry_for_encoder_return($pdo, $processing_no, $encoded_from, '', '', '');
}

function voucher_incoming_sent_to_pending(
    object $pdo,
    string $processing_no,
    string $ors_no,
    string $dv_no,
    string $ada_check_no,
    string $payee,
    string $address,
    string $particulars,
    string $tin_employee_no,
    string $amount,
    string $voucher_type,
    string $voucher_date,
    string $encoded_by,
    string $encoded_from,
    string $datetime_encoded,
    ?string $coa_options = null,
    ?string $coa_category = null,
    ?string $coa_subsection = null
) {
    $amount = voucher_prepare_stored_amount($pdo, $amount);
    vouchers_ensure_ors_no_column($pdo);
    vouchers_ensure_id_auto_increment($pdo);

    $deleteStmt = $pdo->prepare('DELETE FROM vouchers WHERE processing_no = :processing_no');
    $deleteStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $deleteStmt->execute();

    $query = "INSERT INTO vouchers (processing_no, ors_no, dv_no, ada_check_no, payee, address, particulars, tin_employee_no, amount, voucher_type, voucher_date, encoded_by, encoded_from, datetime_encoded, coa_options, coa_category, coa_subsection)
                        VALUES (:processing_no, :ors_no, :dv_no, :ada_check_no, :payee, :address, :particulars, :tin_employee_no, :amount, :voucher_type, :voucher_date, :encoded_by, :encoded_from, :datetime_encoded, :coa_options, :coa_category, :coa_subsection)";

    $statement = $pdo->prepare($query);

    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->bindValue(':ors_no', $ors_no, PDO::PARAM_STR);
    $statement->bindValue(':dv_no', $dv_no, PDO::PARAM_STR);
    $statement->bindValue(':ada_check_no', $ada_check_no, PDO::PARAM_STR);
    $statement->bindValue(':payee', $payee, PDO::PARAM_STR);
    $statement->bindValue(':address', $address, PDO::PARAM_STR);
    $statement->bindValue(':particulars', $particulars, PDO::PARAM_STR);
    $statement->bindValue(':tin_employee_no', $tin_employee_no, PDO::PARAM_STR);
    $statement->bindValue(':amount', $amount, PDO::PARAM_STR);
    $statement->bindValue(':voucher_type', $voucher_type, PDO::PARAM_STR);
    $statement->bindValue(':voucher_date', $voucher_date, PDO::PARAM_STR);
    $statement->bindValue(':encoded_by', $encoded_by, PDO::PARAM_STR);
    $statement->bindValue(':encoded_from', $encoded_from, PDO::PARAM_STR);
    $statement->bindValue(':datetime_encoded', $datetime_encoded, PDO::PARAM_STR);
    $statement->bindValue(':coa_options', $coa_options, $coa_options === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(':coa_category', $coa_category, $coa_category === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(':coa_subsection', $coa_subsection, $coa_subsection === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

    $statement->execute();

    return $statement->rowCount() > 0;
}


/**
 * Route a returned voucher to the recipient Incoming queue, keeping the returner as sender.
 */
function voucher_return_update_incoming_routing(
    object $pdo,
    string $processing_no,
    string $datetime_action,
    string $office_from,
    string $office_to,
    string $sender_udc,
    string $receiver_udc,
    string $forwarded_by,
    string $process_status,
    string $combined_remarks,
    string $sender_remarks
): bool {
    $query = 'UPDATE voucher_incoming SET
        datetime_forwarded = :datetime_forwarded,
        office_from = :office_from,
        office_to = :office_to,
        sender_udc = :sender_udc,
        receiver_udc = :receiver_udc,
        forwarded_by = :forwarded_by,
        process_status = :process_status,
        remarks = :remarks,
        sender_remarks = :sender_remarks
        WHERE processing_no = :processing_no';
    $statement = $pdo->prepare($query);
    $statement->bindValue(':datetime_forwarded', $datetime_action, PDO::PARAM_STR);
    $statement->bindValue(':office_from', $office_from, PDO::PARAM_STR);
    $statement->bindValue(':office_to', $office_to, PDO::PARAM_STR);
    $statement->bindValue(':sender_udc', $sender_udc, PDO::PARAM_STR);
    $statement->bindValue(':receiver_udc', $receiver_udc, PDO::PARAM_STR);
    $statement->bindValue(':forwarded_by', $forwarded_by, PDO::PARAM_STR);
    $statement->bindValue(':process_status', $process_status, PDO::PARAM_STR);
    $statement->bindValue(':remarks', $combined_remarks, PDO::PARAM_STR);
    $statement->bindValue(':sender_remarks', $sender_remarks, PDO::PARAM_STR);
    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->execute();

    return $statement->rowCount() > 0;
}

/**
 * Incoming routing for return-to-encoder: encoder office and UDC, never the returner's office.
 *
 * Incoming queues filter receiver_udc AND office_to = logged office, so a cross-office
 * return that leaves office_to as the returner is invisible to the encoder.
 *
 * @return array{receiver_udc: string, office_to: string}
 */
function voucher_return_resolve_encoder_target(
    object $pdo,
    string $encoded_by,
    string $encoded_from,
    string $returner_office
): array {
    if (!function_exists('voucher_tracking_lookup_user_by_display_name')) {
        require_once __DIR__ . '/../../core/components/helpers/voucher_tracking_helper.inc.php';
    }

    $encoded_by = trim($encoded_by);
    $encoded_from = trim($encoded_from);
    $returner_office = trim($returner_office);

    $receiver_udc = '';
    $encoder_office = '';
    if ($encoded_by !== '') {
        $user = voucher_tracking_lookup_user_by_display_name($pdo, $encoded_by);
        if ($user !== null) {
            $receiver_udc = trim((string) ($user['udc'] ?? ''));
            $encoder_office = trim((string) ($user['office'] ?? ''));
        }
    }

    $office_to = voucher_pick_field($encoder_office, $encoded_from);
    if (
        $returner_office !== ''
        && $encoded_from !== ''
        && function_exists('voucher_tracking_offices_match')
        && voucher_tracking_offices_match($office_to, $returner_office)
        && !voucher_tracking_offices_match($encoded_from, $returner_office)
    ) {
        $office_to = $encoded_from;
    }

    if ($receiver_udc === '' && $office_to !== '') {
        $receiver_udc = voucher_return_resolve_receiver_udc($pdo, $office_to, $office_to);
    }

    return [
        'receiver_udc' => $receiver_udc,
        'office_to' => $office_to,
    ];
}

/**
 * Point office_from/sender at the returner and office_to/receiver at the return target.
 *
 * @return array{sender_udc: string, office_from: string, office_to: string}
 */
function voucher_return_apply_returner_hop(
    object $pdo,
    string $receiver_udc,
    string $office_from,
    string $office_to
): array {
    $returnerUdc = trim((string) ($_SESSION['logged_user_udc'] ?? ''));
    $returnerOffice = voucher_logged_user_office();
    if ($returnerOffice !== '') {
        $office_from = $returnerOffice;
    }
    $targetOffice = voucher_tracking_lookup_office_by_udc($pdo, $receiver_udc);
    if ($targetOffice !== '') {
        $collapsesToReturner = $returnerOffice !== ''
            && function_exists('voucher_tracking_offices_match')
            && voucher_tracking_offices_match($targetOffice, $returnerOffice)
            && $office_to !== ''
            && !voucher_tracking_offices_match($office_to, $returnerOffice);
        if (!$collapsesToReturner) {
            $office_to = $targetOffice;
        }
    }

    return [
        'sender_udc' => $returnerUdc !== '' ? $returnerUdc : '',
        'office_from' => $office_from,
        'office_to' => $office_to,
    ];
}

function voucher_incoming_return_log_to_document_tracking(object $pdo, string $processing_no, string $action, string $datetime_action, string $combined_remarks, string $active_status = 'returned') {
    if (!in_array($active_status, ['no', 'yes', 'returned'], true)) {
        $active_status = 'returned';
    }
    $query = "UPDATE voucher_tracking SET voucher_status = :voucher_status, datetime_status = :datetime_status, remarks = :remarks, active_status = :active_status WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":voucher_status",$action);
    $statement->bindParam(":datetime_status",$datetime_action);
    $statement->bindParam(":processing_no",$processing_no);
    $statement->bindParam(":remarks",$combined_remarks);
    $statement->bindParam(":active_status",$active_status);

    $statement->execute();

    return $statement->rowCount() > 0;
}


function voucher_incoming_return_get_document_id (object $pdo, $processing_no){
    $query = "SELECT * FROM voucher_receiving WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function voucher_receiving_return_exists(object $pdo, string $processing_no): bool
{
    $query = 'SELECT 1 FROM voucher_receiving WHERE processing_no = :processing_no LIMIT 1';
    $statement = $pdo->prepare($query);
    $statement->bindParam(':processing_no', $processing_no);
    $statement->execute();

    return (bool) $statement->fetchColumn();
}

function voucher_incoming_return_exists(object $pdo, string $processing_no): bool
{
    $query = 'SELECT 1 FROM voucher_incoming WHERE processing_no = :processing_no LIMIT 1';
    $statement = $pdo->prepare($query);
    $statement->bindParam(':processing_no', $processing_no);
    $statement->execute();

    return (bool) $statement->fetchColumn();
}

function voucher_pending_return_exists(object $pdo, string $processing_no): bool
{
    $query = 'SELECT 1 FROM vouchers WHERE processing_no = :processing_no LIMIT 1';
    $statement = $pdo->prepare($query);
    $statement->bindParam(':processing_no', $processing_no);
    $statement->execute();

    return (bool) $statement->fetchColumn();
}

function voucher_return_fetch_process_history(object $pdo, string $processing_no, string $return_source): string
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return '';
    }

    $tables = $return_source === 'forwarding'
        ? ['voucher_tracking', 'voucher_receiving']
        : ['voucher_tracking', 'voucher_incoming'];

    foreach ($tables as $table) {
        $stmt = $pdo->prepare('SELECT process_history FROM ' . $table . ' WHERE processing_no = :processing_no LIMIT 1');
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $value = trim((string) ($stmt->fetchColumn() ?: ''));
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function voucher_return_destination_matches_office(PDO $pdo, string $destination): string
{
    $destination = trim($destination);
    if ($destination === '') {
        return '';
    }

    require_once __DIR__ . '/../../core/components/helpers/utilities_office_helper.inc.php';
    require_once __DIR__ . '/../../core/components/helpers/utilities_signatory_helper.inc.php';

    utilities_office_ensure_schema($pdo);
    foreach (utilities_office_registered_names($pdo, true) as $officeName) {
        if (utilities_signatory_offices_match($destination, $officeName)) {
            return utilities_signatory_resolve_office($pdo, $officeName);
        }
    }

    foreach (utilities_signatory_fetch_offices($pdo) as $officeName) {
        if (utilities_signatory_offices_match($destination, $officeName)) {
            return utilities_signatory_resolve_office($pdo, $officeName);
        }
    }

    return '';
}

/**
 * Resolve receiver_udc and destination office when returning to a previous process.
 *
 * @return array{receiver_udc: string, office_from: string, office_to: string}
 */
function voucher_return_resolve_previous_sender_target(
    object $pdo,
    string $destination,
    string $process_history,
    string $previous_sender_udc,
    string $returner_udc,
    string $logged_user_office
): array {
    $destination = trim($destination);
    $result = [
        'receiver_udc' => '',
        'office_from' => '',
        'office_to' => '',
    ];

    $targetOffice = voucher_return_destination_matches_office($pdo, $destination);
    if ($targetOffice !== '') {
        $result['office_from'] = $targetOffice;
        $result['office_to'] = $targetOffice;

        $lines = voucher_tracking_parse_process_history_lines($process_history);
        foreach (array_reverse($lines) as $line) {
            if (stripos((string) ($line['action'] ?? ''), 'Forwarded') === false) {
                continue;
            }

            $lineOffice = trim((string) ($line['office'] ?? ''));
            $lineSection = trim((string) ($line['section'] ?? ''));
            $officeMatches = voucher_tracking_offices_match($lineOffice, $targetOffice)
                || voucher_tracking_offices_match($lineSection, $targetOffice)
                || strcasecmp($lineSection, $destination) === 0;
            if (!$officeMatches) {
                continue;
            }

            $user = voucher_tracking_lookup_user_by_display_name($pdo, (string) ($line['name'] ?? ''));
            if ($user === null) {
                continue;
            }

            $udc = trim((string) ($user['udc'] ?? ''));
            if ($udc === '') {
                continue;
            }

            $validated = voucher_filter_udcs_by_user_group_office($pdo, $udc, $targetOffice);
            $candidate = $validated !== '' ? $validated : $udc;
            $withoutSelf = voucher_udcs_excluding($candidate, $returner_udc);
            $result['receiver_udc'] = $withoutSelf !== '' ? $withoutSelf : $candidate;
            if ($result['receiver_udc'] !== '') {
                return $result;
            }
        }

        foreach (['Liaison Officer', 'Liaison'] as $liaisonDesignation) {
            $resolved = voucher_return_resolve_receiver_udc($pdo, $liaisonDesignation, $targetOffice);
            $withoutSelf = voucher_udcs_excluding($resolved, $returner_udc);
            $picked = $withoutSelf !== '' ? $withoutSelf : $resolved;
            if ($picked !== '') {
                $result['receiver_udc'] = $picked;

                return $result;
            }
        }

        if ($previous_sender_udc !== '') {
            $filtered = voucher_filter_udcs_by_user_group_office($pdo, $previous_sender_udc, $targetOffice);
            $candidate = $filtered !== '' ? $filtered : $previous_sender_udc;
            $withoutSelf = voucher_udcs_excluding($candidate, $returner_udc);
            $result['receiver_udc'] = $withoutSelf !== '' ? $withoutSelf : $candidate;
        }

        return $result;
    }

    $resolveOffice = trim($logged_user_office);
    $historyActorUdc = voucher_return_previous_process_actor_udc($pdo, $process_history, $destination);
    $receiver_udc = $historyActorUdc;
    if ($receiver_udc === '') {
        $receiver_udc = voucher_return_resolve_receiver_udc($pdo, $destination, $resolveOffice);
    }
    if ($receiver_udc === '') {
        $receiver_udc = voucher_return_resolve_receiver_udc($pdo, $destination, '');
    }
    if ($receiver_udc === '' && $previous_sender_udc !== '') {
        $withoutSelf = voucher_udcs_excluding($previous_sender_udc, $returner_udc);
        $receiver_udc = $withoutSelf !== '' ? $withoutSelf : $previous_sender_udc;
    }

    $receiverOffice = voucher_tracking_lookup_office_by_udc($pdo, $receiver_udc);
    if ($receiverOffice === '') {
        $receiverOffice = voucher_resolve_office_for_designation_route($pdo, $destination, $logged_user_office);
    }
    if ($receiverOffice !== '') {
        $result['office_from'] = $receiverOffice;
        $result['office_to'] = $receiverOffice;
    }
    $result['receiver_udc'] = $receiver_udc;

    return $result;
}

/**
 * Most recent history actor for a previous-process unit (may be the returner).
 */
function voucher_return_previous_process_actor_udc(
    object $pdo,
    string $process_history,
    string $destination
): string {
    $destination = trim($destination);
    if ($destination === '' || !function_exists('voucher_tracking_parse_process_history_lines')) {
        return '';
    }

    $destinationKey = strtolower($destination);
    $lines = voucher_tracking_parse_process_history_lines($process_history);
    foreach (array_reverse($lines) as $line) {
        $kind = function_exists('voucher_tracking_action_kind')
            ? voucher_tracking_action_kind((string) ($line['action'] ?? ''))
            : '';
        if (!in_array($kind, ['receive', 'process', 'forward', 'encode'], true)) {
            continue;
        }
        $section = trim((string) ($line['section'] ?? ''));
        $sectionKey = strtolower($section);
        $matches = $sectionKey !== '' && (
            $sectionKey === $destinationKey
            || str_contains($sectionKey, $destinationKey)
            || str_contains($destinationKey, $sectionKey)
        );
        if (!$matches) {
            continue;
        }
        $user = voucher_tracking_lookup_user_by_display_name($pdo, (string) ($line['name'] ?? ''));
        $udc = trim((string) (($user['udc'] ?? '')));
        if ($udc !== '') {
            return $udc;
        }
    }

    return '';
}

/**
 * Resolve receiver_udc for a return target (section/designation or UDC).
 */
function voucher_return_resolve_receiver_udc(object $pdo, string $destination, string $penro_office): string
{
    if (!function_exists('voucher_resolve_receiver_udc_for_destination')) {
        require_once __DIR__ . '/../../core/components/helpers/voucher_tracking_helper.inc.php';
    }

    return voucher_resolve_receiver_udc_for_destination($pdo, $destination, $penro_office);
}

function voucher_update_return_remarks(object $pdo, string $processing_no, string $return_remarks) {
    // Append new return remarks to existing (retain history).
    // If existing is empty/NULL, store just the new remarks.
    $query = "UPDATE vouchers
              SET return_remarks = TRIM(BOTH '\n' FROM CONCAT(
                  COALESCE(NULLIF(return_remarks, ''), ''),
                  CASE
                      WHEN return_remarks IS NULL OR return_remarks = '' THEN ''
                      ELSE '\n'
                  END,
                  :return_remarks
              ))
              WHERE processing_no = :processing_no";
    $statement = $pdo->prepare($query);
    $statement->bindParam(":return_remarks", $return_remarks);
    $statement->bindParam(":processing_no", $processing_no);
    $statement->execute();
    return $statement->rowCount() > 0;
}

/**
 * Load encoded-field snapshot for retract (prefer tracking, fallback to queue row).
 *
 * @return array<string, string>|null
 */
function voucher_retract_fetch_encode_snapshot(object $pdo, string $processing_no, string $retract_source): ?array
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return null;
    }

    $snapshot = [];
    if ($retract_source === 'forwarding') {
        $sourceTable = 'voucher_receiving';
    } elseif ($retract_source === 'pending') {
        $sourceTable = 'vouchers';
    } elseif ($retract_source === 'tracking') {
        $sourceTable = '';
    } else {
        $sourceTable = 'voucher_incoming';
    }

    if ($sourceTable !== '') {
        try {
            $stmt = $pdo->prepare("SELECT * FROM {$sourceTable} WHERE processing_no = :processing_no LIMIT 1");
            $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                foreach ($row as $key => $value) {
                    if (is_string($key) && $value !== null && $value !== '') {
                        $snapshot[$key] = trim((string) $value);
                    }
                }
            }
        } catch (PDOException $e) {
            // Source row may be missing on retry paths.
        }
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM voucher_tracking WHERE processing_no = :processing_no LIMIT 1');
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $sourceAmount = (string) ($snapshot['amount'] ?? '');
            foreach ($row as $key => $value) {
                if (!is_string($key) || $value === null || $value === '') {
                    continue;
                }
                if ($key === 'amount' && $sourceAmount !== '') {
                    continue;
                }
                $snapshot[$key] = trim((string) $value);
            }
            if ($sourceAmount !== '') {
                $snapshot['amount'] = $sourceAmount;
            }
        }
    } catch (PDOException $e) {
        return $snapshot !== [] ? $snapshot : null;
    }

    return $snapshot !== [] ? $snapshot : null;
}

function voucher_retract_source_exists(object $pdo, string $processing_no, string $retract_source): bool
{
    if ($retract_source === 'forwarding') {
        return voucher_receiving_return_exists($pdo, $processing_no);
    }

    if ($retract_source === 'pending') {
        return voucher_pending_return_exists($pdo, $processing_no);
    }

    return voucher_incoming_return_exists($pdo, $processing_no);
}

function voucher_retract_clear_all_queues(object $pdo, string $processing_no): void
{
    incoming_voucher_sent_delete_from_incoming($pdo, $processing_no);
    incoming_voucher_delete_from_sent($pdo, $processing_no);

    if (!function_exists('voucher_delete_from_receiving')) {
        require_once __DIR__ . '/../voucher_receiving_module/voucher_receiving.model.inc.php';
    }
    voucher_delete_from_receiving($pdo, $processing_no);

    try {
        $stmt = $pdo->prepare('DELETE FROM voucher_temp WHERE processing_no = :processing_no');
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
    } catch (PDOException $e) {
        // voucher_temp may be absent on older installs.
    }
}

function voucher_retract_insert_pending(object $pdo, array $fields): bool
{
    return voucher_incoming_sent_to_pending(
        $pdo,
        (string) ($fields['processing_no'] ?? ''),
        'TBD',
        'TBD',
        'TBD',
        (string) ($fields['payee'] ?? ''),
        (string) ($fields['address'] ?? ''),
        (string) ($fields['particulars'] ?? ''),
        (string) ($fields['tin_employee_no'] ?? ''),
        (string) ($fields['amount'] ?? ''),
        (string) ($fields['voucher_type'] ?? ''),
        (string) ($fields['voucher_date'] ?? ''),
        (string) ($fields['encoded_by'] ?? ''),
        (string) ($fields['encoded_from'] ?? ''),
        (string) ($fields['datetime_encoded'] ?? ''),
        null,
        null,
        null
    );
}

function voucher_retract_reset_tracking(
    object $pdo,
    string $processing_no,
    array $fields,
    string $encoded_action,
    string $datetime_status
): bool {
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return false;
    }

    $office_from = voucher_pick_field(
        (string) ($fields['encoded_from'] ?? ''),
        (string) ($fields['office_from'] ?? '')
    );
    $amount = voucher_prepare_stored_amount($pdo, (string) ($fields['amount'] ?? ''));

    $encoded_by = (string) ($fields['encoded_by'] ?? '');
    $encoded_from = (string) ($fields['encoded_from'] ?? '');
    $historySection = voucher_tracking_resolve_action_from_for_history($pdo, $encoded_by, $encoded_from);
    $historyOffice = voucher_tracking_resolve_office_for_history($pdo, $encoded_by, $office_from, '');
    $encodeHistory = trim($encoded_by) . ' | Encoded By: ' . trim($encoded_by) . ' | ' . trim($historySection) . ' | ' . trim($historyOffice);
    if (trim($encodeHistory, " |") === '') {
        $encodeHistory = '';
    }

    $query = 'UPDATE voucher_tracking SET
        ors_no = :ors_no,
        ada_check_no = :ada_check_no,
        ada_check_date = :ada_check_date,
        dv_no = :dv_no,
        payee = :payee,
        address = :address,
        particulars = :particulars,
        amount = :amount,
        voucher_type = :voucher_type,
        voucher_date = :voucher_date,
        voucher_status = :voucher_status,
        status = :status,
        datetime_status = :datetime_status,
        encoded_by = :encoded_by,
        office_to = :office_to,
        office_from = :office_from,
        remarks = :remarks,
        coa_options = NULL,
        coa_category = NULL,
        coa_subsection = NULL,
        active_status = :active_status,
        process_history = :process_history,
        charged_amount = NULL,
        total_processing_time = :total_processing_time
        WHERE processing_no = :processing_no';

    $statement = $pdo->prepare($query);
    $statement->bindValue(':ors_no', 'TBD', PDO::PARAM_STR);
    $statement->bindValue(':ada_check_no', 'TBD', PDO::PARAM_STR);
    $statement->bindValue(':ada_check_date', 'TBD', PDO::PARAM_STR);
    $statement->bindValue(':dv_no', 'TBD', PDO::PARAM_STR);
    $statement->bindValue(':payee', (string) ($fields['payee'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':address', (string) ($fields['address'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':particulars', (string) ($fields['particulars'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':amount', $amount, PDO::PARAM_STR);
    $statement->bindValue(':voucher_type', (string) ($fields['voucher_type'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':voucher_date', (string) ($fields['voucher_date'] ?? ''), PDO::PARAM_STR);
    $statement->bindValue(':voucher_status', $encoded_action, PDO::PARAM_STR);
    $statement->bindValue(':status', 'TBD', PDO::PARAM_STR);
    $statement->bindValue(':datetime_status', $datetime_status, PDO::PARAM_STR);
    $statement->bindValue(':encoded_by', $encoded_by, PDO::PARAM_STR);
    $statement->bindValue(':office_to', '', PDO::PARAM_STR);
    $statement->bindValue(':office_from', $office_from, PDO::PARAM_STR);
    $statement->bindValue(':remarks', '', PDO::PARAM_STR);
    $statement->bindValue(':active_status', 'no', PDO::PARAM_STR);
    $statement->bindValue(':process_history', $encodeHistory !== '' ? $encodeHistory : null, $encodeHistory !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $statement->bindValue(':total_processing_time', 'TBD', PDO::PARAM_STR);
    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->execute();

    return $statement->rowCount() > 0;
}

function voucher_retract_reset_dv_entry(object $pdo, string $processing_no, array $fields): void
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return;
    }

    if (!function_exists('ensure_dv_entries_table')) {
        require_once __DIR__ . '/../voucher_module/voucher.model.inc.php';
    }

    try {
        ensure_dv_entries_table($pdo);
        $existsStmt = $pdo->prepare('SELECT 1 FROM dv_entries WHERE processing_no = :processing_no LIMIT 1');
        $existsStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $existsStmt->execute();
        if (!(bool) $existsStmt->fetchColumn()) {
            return;
        }

        $amount = voucher_prepare_stored_amount($pdo, (string) ($fields['amount'] ?? ''));
        $office_from = voucher_pick_field(
            (string) ($fields['encoded_from'] ?? ''),
            (string) ($fields['office_from'] ?? '')
        );

        $stmt = $pdo->prepare(
            'UPDATE dv_entries SET
                ors_no = :ors_no,
                dv_no = :dv_no,
                ada_check_no = :ada_check_no,
                payee = :payee,
                address = :address,
                tin_employee_no = :tin_employee_no,
                amount = :amount,
                voucher_type = :voucher_type,
                voucher_date = :voucher_date,
                particulars = :particulars,
                encoded_by = :encoded_by,
                office_from = :office_from,
                encoded_from = :encoded_from,
                return_remarks = NULL,
                process_history = NULL
             WHERE processing_no = :processing_no'
        );
        $stmt->bindValue(':ors_no', 'TBD', PDO::PARAM_STR);
        $stmt->bindValue(':dv_no', 'TBD', PDO::PARAM_STR);
        $stmt->bindValue(':ada_check_no', 'TBD', PDO::PARAM_STR);
        $stmt->bindValue(':payee', (string) ($fields['payee'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':address', (string) ($fields['address'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':tin_employee_no', (string) ($fields['tin_employee_no'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':amount', $amount, PDO::PARAM_STR);
        $stmt->bindValue(':voucher_type', (string) ($fields['voucher_type'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':voucher_date', (string) ($fields['voucher_date'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':particulars', (string) ($fields['particulars'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':encoded_by', (string) ($fields['encoded_by'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':office_from', $office_from, PDO::PARAM_STR);
        $stmt->bindValue(':encoded_from', (string) ($fields['encoded_from'] ?? ''), PDO::PARAM_STR);
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
    } catch (PDOException $e) {
        // dv_entries may be absent on older installs.
    }
}

function voucher_retract_clear_voucher_return_remarks(object $pdo, string $processing_no): void
{
    try {
        $stmt = $pdo->prepare('UPDATE vouchers SET return_remarks = NULL WHERE processing_no = :processing_no');
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
    } catch (PDOException $e) {
        // return_remarks column may be absent on older installs.
    }
}

/**
 * Processing-office units that block immediate retract once they have acted on a voucher.
 *
 * @return list<string>
 */
function voucher_retract_processing_office_units(): array
{
    return [
        'Planning Section',
        'Budget Unit',
        'Accounting Unit',
        'Cashiers Unit',
        'Office of the PENRO',
        'Processor',
        'ICU',
        'Accountant III',
    ];
}

function voucher_retract_is_processing_office_unit_section(string $section): bool
{
    $normalized = voucher_tracking_normalize_section_label($section);
    $candidates = array_filter([$normalized, $section], static fn(string $value): bool => trim($value) !== '');

    foreach ($candidates as $candidate) {
        foreach (voucher_retract_processing_office_units() as $unit) {
            if (strcasecmp(trim($candidate), $unit) === 0) {
                return true;
            }
        }
        $upper = strtoupper(trim($candidate));
        if (in_array($upper, [
            'PLANNING',
            'PLANNING SECTION',
            'BUDGET',
            'BUDGET UNIT',
            'ACCOUNTING',
            'ACCOUNTING UNIT',
            'CASHIER',
            'CASHIERS',
            'CASHIERS UNIT',
            'PROCESSOR',
            'ICU',
            'ACCOUNTANT III',
            'OFFICE OF THE PENRO',
        ], true)) {
            return true;
        }
    }

    return false;
}

function voucher_retract_office_is_processing_office(object $pdo, string $office): bool
{
    require_once __DIR__ . '/../../core/components/helpers/utilities_office_helper.inc.php';

    $office = trim($office);
    if ($office === '') {
        return false;
    }

    $processing = utilities_office_get_processing($pdo);
    $processingName = trim((string) ($processing['office_name'] ?? ''));
    if ($processingName !== '' && utilities_signatory_offices_match($office, $processingName)) {
        return true;
    }

    return utilities_office_is_processing_encoder_office($pdo, $office);
}

function voucher_retract_tracking_exists(object $pdo, string $processing_no): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM voucher_tracking WHERE processing_no = :processing_no LIMIT 1');
    $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $stmt->execute();

    return (bool) $stmt->fetchColumn();
}

function voucher_retract_locate_source(object $pdo, string $processing_no, string $preferred): string
{
    $preferred = trim($preferred);
    if ($preferred !== '' && voucher_retract_source_exists($pdo, $processing_no, $preferred)) {
        return $preferred;
    }

    foreach (['pending', 'incoming', 'forwarding'] as $source) {
        if (voucher_retract_source_exists($pdo, $processing_no, $source)) {
            return $source;
        }
    }

    return 'tracking';
}

function voucher_retract_has_processing_office_action(object $pdo, string $processing_no): bool
{
    $processing_no = trim($processing_no);
    if ($processing_no === '') {
        return false;
    }

    $userCache = [];
    try {
        $stmt = $pdo->prepare(
            'SELECT action, action_from, action_by, office_from, office_to
             FROM voucher_action_logs
             WHERE processing_no = :processing_no
             ORDER BY datetime_action ASC, id ASC'
        );
        $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $e) {
        $rows = [];
    }

    foreach ($rows as $row) {
        $kind = voucher_tracking_action_kind((string) ($row['action'] ?? ''));
        if ($kind === 'encode') {
            continue;
        }

        $section = voucher_tracking_dashboard_section_from_action_row($row, $pdo, $userCache);
        if ($section === '') {
            $section = trim((string) ($row['action_from'] ?? ''));
        }
        $actionFrom = trim((string) ($row['action_from'] ?? ''));
        $isProcessingUnit = voucher_retract_is_processing_office_unit_section($section)
            || voucher_retract_is_processing_office_unit_section($actionFrom);

        $officeFrom = trim((string) ($row['office_from'] ?? ''));
        $officeTo = trim((string) ($row['office_to'] ?? ''));
        $isProcessingOffice = voucher_retract_office_is_processing_office($pdo, $officeFrom)
            || voucher_retract_office_is_processing_office($pdo, $officeTo);

        if ($isProcessingUnit) {
            return true;
        }
        if ($isProcessingOffice && in_array($kind, ['receive', 'process', 'forward', 'return', 'archive'], true)) {
            return true;
        }
    }

    try {
        $recv = $pdo->prepare(
            'SELECT office_to, office_from FROM voucher_receiving WHERE processing_no = :processing_no LIMIT 1'
        );
        $recv->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
        $recv->execute();
        $receiving = $recv->fetch(PDO::FETCH_ASSOC);
        if (is_array($receiving)) {
            if (
                voucher_retract_office_is_processing_office($pdo, (string) ($receiving['office_to'] ?? ''))
                || voucher_retract_office_is_processing_office($pdo, (string) ($receiving['office_from'] ?? ''))
            ) {
                return true;
            }
        }
    } catch (PDOException $e) {
        // voucher_receiving may be absent on older installs.
    }

    foreach (['voucher_incoming', 'voucher_forwarding', 'voucher_tracking'] as $table) {
        try {
            $histStmt = $pdo->prepare(
                "SELECT process_history FROM {$table} WHERE processing_no = :processing_no LIMIT 1"
            );
            $histStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
            $histStmt->execute();
            $history = trim((string) $histStmt->fetchColumn());
            if ($history === '') {
                continue;
            }
            foreach (voucher_tracking_parse_process_history_lines($history) as $line) {
                $lineSection = trim((string) ($line['section'] ?? ''));
                $lineOffice = trim((string) ($line['office'] ?? ''));
                if (voucher_retract_is_processing_office_unit_section($lineSection)) {
                    return true;
                }
                if ($lineOffice !== '' && voucher_retract_office_is_processing_office($pdo, $lineOffice)) {
                    $lineAction = strtolower(trim((string) ($line['action'] ?? '')));
                    if ($lineAction !== '' && !str_contains($lineAction, 'encod')) {
                        return true;
                    }
                }
            }
        } catch (PDOException $e) {
            // Table may be absent on older installs.
        }
    }

    return false;
}

function voucher_retract_actor_is_processing_unit(string $section, string $designation = ''): bool
{
    if (voucher_retract_is_processing_office_unit_section($section)) {
        return true;
    }

    foreach (array_map('trim', explode(',', $designation)) as $token) {
        if ($token !== '' && voucher_retract_is_processing_office_unit_section($token)) {
            return true;
        }
    }

    return false;
}

function voucher_retract_requires_admin_approval(
    object $pdo,
    string $processing_no,
    string $retract_source = '',
    string $actor_section = '',
    string $actor_designation = '',
    string $actor_office = ''
): bool {
    if (voucher_retract_actor_is_processing_unit($actor_section, $actor_designation)) {
        return true;
    }

    $source = strtolower(trim($retract_source));
    if (in_array($source, ['incoming', 'forwarding'], true)) {
        $office = trim($actor_office) !== '' ? trim($actor_office) : voucher_logged_user_office();
        if ($office !== '' && voucher_retract_office_is_processing_office($pdo, $office)) {
            return true;
        }
    }

    return voucher_retract_has_processing_office_action($pdo, $processing_no);
}

function voucher_retract_find_pending_request(object $pdo, string $processing_no): ?array
{
    voucher_retract_ensure_requests_schema($pdo);
    $stmt = $pdo->prepare(
        "SELECT * FROM voucher_retract_requests
         WHERE processing_no = :processing_no AND status = 'pending'
         ORDER BY id DESC
         LIMIT 1"
    );
    $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function voucher_retract_insert_request(
    object $pdo,
    string $processing_no,
    string $retract_source,
    string $requested_by,
    string $requested_from,
    string $office_from,
    string $remarks,
    string $datetime_requested
): int {
    voucher_retract_ensure_requests_schema($pdo);
    $stmt = $pdo->prepare(
        'INSERT INTO voucher_retract_requests (
            processing_no, retract_source, requested_by, requested_from, office_from,
            remarks, status, datetime_requested
        ) VALUES (
            :processing_no, :retract_source, :requested_by, :requested_from, :office_from,
            :remarks, :status, :datetime_requested
        )'
    );
    $status = 'pending';
    $stmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $stmt->bindValue(':retract_source', $retract_source, PDO::PARAM_STR);
    $stmt->bindValue(':requested_by', $requested_by, PDO::PARAM_STR);
    $stmt->bindValue(':requested_from', $requested_from, PDO::PARAM_STR);
    $stmt->bindValue(':office_from', $office_from, PDO::PARAM_STR);
    $stmt->bindValue(':remarks', $remarks, PDO::PARAM_STR);
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->bindValue(':datetime_requested', $datetime_requested, PDO::PARAM_STR);
    $stmt->execute();

    return (int) $pdo->lastInsertId();
}

/**
 * Insert a retract row. Its process_history stacks onto the reset tracking
 * history, and voucher_tracking is set to that same stack. Older log rows stay
 * as they are.
 */
function voucher_retract_insert_action_log(
    object $pdo,
    string $processing_no,
    array $fields,
    string $action,
    string $action_by,
    string $action_from,
    string $datetime_action,
    string $office_from,
    string $encoded_by,
    string $remarks
): bool {
    vouchers_amount_ensure_string_column($pdo);
    $amount = ensure_amount_two_decimals((string) ($fields['amount'] ?? ''));
    $officeTo = '';
    $process_history = voucher_tracking_compose_action_process_history(
        $pdo,
        $processing_no,
        $action,
        $action_by,
        $action_from,
        $office_from,
        $officeTo,
        voucher_tracking_normalize_process_history(
            (string) (voucher_tracking_fetch_process_history($pdo, $processing_no) ?? '')
        )
    );

    $query = 'INSERT INTO voucher_action_logs (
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
                    action,
                    action_by,
                    action_from,
                    datetime_action,
                    office_from,
                    office_to,
                    encoded_by,
                    remarks,
                    process_history,
                    coa_options,
                    coa_category,
                    coa_subsection
              )
              VALUES (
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
                    :action,
                    :action_by,
                    :action_from,
                    :datetime_action,
                    :office_from,
                    :office_to,
                    :encoded_by,
                    :remarks,
                    :process_history,
                    :coa_options,
                    :coa_category,
                    :coa_subsection
              )';

    $statement = $pdo->prepare($query);
    $ors = 'TBD';
    $ada = 'TBD';
    $dv = 'TBD';
    $coaNull = null;
    $tin = (string) ($fields['tin_employee_no'] ?? '');
    $payee = (string) ($fields['payee'] ?? '');
    $address = (string) ($fields['address'] ?? '');
    $particulars = (string) ($fields['particulars'] ?? '');
    $voucherType = (string) ($fields['voucher_type'] ?? '');
    $voucherDate = (string) ($fields['voucher_date'] ?? '');

    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->bindValue(':ors_no', $ors, PDO::PARAM_STR);
    $statement->bindValue(':ada_check_no', $ada, PDO::PARAM_STR);
    $statement->bindValue(':dv_no', $dv, PDO::PARAM_STR);
    $statement->bindValue(':payee', $payee, PDO::PARAM_STR);
    $statement->bindValue(':address', $address, PDO::PARAM_STR);
    $statement->bindValue(':tin_employee_no', $tin, PDO::PARAM_STR);
    $statement->bindValue(':particulars', $particulars, PDO::PARAM_STR);
    $statement->bindValue(':amount', $amount, PDO::PARAM_STR);
    $statement->bindValue(':voucher_type', $voucherType, PDO::PARAM_STR);
    $statement->bindValue(':voucher_date', $voucherDate, PDO::PARAM_STR);
    $statement->bindValue(':action', $action, PDO::PARAM_STR);
    $statement->bindValue(':action_by', $action_by, PDO::PARAM_STR);
    $statement->bindValue(':action_from', $action_from, PDO::PARAM_STR);
    $statement->bindValue(':datetime_action', $datetime_action, PDO::PARAM_STR);
    $statement->bindValue(':office_from', $office_from, PDO::PARAM_STR);
    $statement->bindValue(':office_to', $officeTo, PDO::PARAM_STR);
    $statement->bindValue(':encoded_by', $encoded_by, PDO::PARAM_STR);
    $statement->bindValue(':remarks', $remarks, PDO::PARAM_STR);
    $statement->bindValue(':process_history', $process_history !== '' ? $process_history : null, $process_history !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $statement->bindValue(':coa_options', $coaNull, PDO::PARAM_NULL);
    $statement->bindValue(':coa_category', $coaNull, PDO::PARAM_NULL);
    $statement->bindValue(':coa_subsection', $coaNull, PDO::PARAM_NULL);
    $statement->execute();
    $inserted = $statement->rowCount() > 0;
    if ($inserted && $process_history !== '') {
        voucher_tracking_sync_stacked_process_history($pdo, $processing_no, $process_history);
    }

    return $inserted;
}

/**
 * @return array<string, string>
 */
function voucher_retract_build_reset_fields(array $snapshot, string $processing_no): array
{
    return [
        'processing_no' => $processing_no,
        'payee' => (string) ($snapshot['payee'] ?? ''),
        'address' => (string) ($snapshot['address'] ?? ''),
        'particulars' => (string) ($snapshot['particulars'] ?? ''),
        'tin_employee_no' => (string) ($snapshot['tin_employee_no'] ?? ''),
        'amount' => (string) ($snapshot['amount'] ?? ''),
        'voucher_type' => (string) ($snapshot['voucher_type'] ?? ''),
        'voucher_date' => (string) ($snapshot['voucher_date'] ?? ''),
        'encoded_by' => (string) ($snapshot['encoded_by'] ?? ''),
        'encoded_from' => (string) ($snapshot['encoded_from'] ?? ''),
        'datetime_encoded' => (string) ($snapshot['datetime_encoded'] ?? ''),
        'office_from' => (string) ($snapshot['office_from'] ?? ''),
    ];
}

function voucher_retract_apply(
    object $pdo,
    string $processing_no,
    string $retract_source,
    string $action_by,
    string $action_from,
    string $logged_user_office,
    string $remarks,
    string $datetime_action
): void {
    $locatedSource = voucher_retract_locate_source($pdo, $processing_no, $retract_source);
    $snapshot = voucher_retract_fetch_encode_snapshot($pdo, $processing_no, $locatedSource);
    if ($snapshot === null) {
        throw new RuntimeException('Unable to load voucher data for retract.');
    }

    $required = [
        'payee' => (string) ($snapshot['payee'] ?? ''),
        'particulars' => (string) ($snapshot['particulars'] ?? ''),
        'amount' => (string) ($snapshot['amount'] ?? ''),
        'voucher_type' => (string) ($snapshot['voucher_type'] ?? ''),
        'voucher_date' => (string) ($snapshot['voucher_date'] ?? ''),
        'encoded_by' => (string) ($snapshot['encoded_by'] ?? ''),
        'encoded_from' => (string) ($snapshot['encoded_from'] ?? ''),
        'datetime_encoded' => (string) ($snapshot['datetime_encoded'] ?? ''),
    ];
    $requiredCheck = voucher_incoming_return_required_data_empty($required);
    if ($requiredCheck['is_empty']) {
        throw new RuntimeException('Some encoded data required for retract is missing.');
    }

    $encoded_by = (string) ($snapshot['encoded_by'] ?? '');
    $encoded_action = 'Encoded By: ' . $encoded_by;
    $retract_log_action = 'Retracted by: ' . $action_by;
    $resetFields = voucher_retract_build_reset_fields($snapshot, $processing_no);

    voucher_retract_clear_all_queues($pdo, $processing_no);
    voucher_retract_insert_pending($pdo, $resetFields);
    voucher_retract_clear_voucher_return_remarks($pdo, $processing_no);
    voucher_retract_reset_tracking(
        $pdo,
        $processing_no,
        $resetFields,
        $encoded_action,
        (string) ($snapshot['datetime_encoded'] ?? $datetime_action)
    );
    voucher_retract_reset_dv_entry($pdo, $processing_no, $resetFields);

    $log_remarks = trim($remarks);
    if ($log_remarks !== '' && strcasecmp($log_remarks, 'NULL') !== 0) {
        $log_remarks = $action_by . ': ' . $log_remarks;
    } else {
        $log_remarks = '';
    }

    voucher_retract_insert_action_log(
        $pdo,
        $processing_no,
        $resetFields,
        $retract_log_action,
        $action_by,
        $action_from,
        $datetime_action,
        $logged_user_office,
        $encoded_by,
        $log_remarks
    );
}

/**
 * @return list<array<string, mixed>>
 */
function voucher_retract_fetch_requests(object $pdo, string $status = 'pending'): array
{
    voucher_retract_ensure_requests_schema($pdo);
    $sql = 'SELECT * FROM voucher_retract_requests';
    $params = [];
    if ($status !== '' && strcasecmp($status, 'all') !== 0) {
        $sql .= ' WHERE status = :status';
        $params[':status'] = $status;
    }
    $sql .= ' ORDER BY datetime_requested DESC, id DESC';
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function voucher_retract_count_pending_requests(object $pdo): int
{
    try {
        voucher_retract_ensure_requests_schema($pdo);
        $stmt = $pdo->query("SELECT COUNT(*) FROM voucher_retract_requests WHERE status = 'pending'");

        return (int) ($stmt ? $stmt->fetchColumn() : 0);
    } catch (Throwable $e) {
        return 0;
    }
}

function voucher_retract_get_request(object $pdo, int $requestId): ?array
{
    voucher_retract_ensure_requests_schema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM voucher_retract_requests WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $requestId, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function voucher_retract_mark_request_reviewed(
    object $pdo,
    int $requestId,
    string $status,
    string $reviewed_by,
    string $datetime_reviewed,
    string $review_remarks
): void {
    $stmt = $pdo->prepare(
        'UPDATE voucher_retract_requests
         SET status = :status,
             reviewed_by = :reviewed_by,
             datetime_reviewed = :datetime_reviewed,
             review_remarks = :review_remarks
         WHERE id = :id AND status = :pending'
    );
    $pending = 'pending';
    $stmt->bindValue(':status', $status, PDO::PARAM_STR);
    $stmt->bindValue(':reviewed_by', $reviewed_by, PDO::PARAM_STR);
    $stmt->bindValue(':datetime_reviewed', $datetime_reviewed, PDO::PARAM_STR);
    $stmt->bindValue(':review_remarks', $review_remarks, PDO::PARAM_STR);
    $stmt->bindValue(':id', $requestId, PDO::PARAM_INT);
    $stmt->bindValue(':pending', $pending, PDO::PARAM_STR);
    $stmt->execute();
    if ($stmt->rowCount() < 1) {
        throw new RuntimeException('Retract request is no longer pending.');
    }
}
