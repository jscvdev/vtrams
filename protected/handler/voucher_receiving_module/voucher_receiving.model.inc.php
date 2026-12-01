<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/components/helpers/amount_helper.inc.php';
require_once __DIR__ . '/../voucher_module/voucher.model.inc.php';

function voucher_delete_from_receiving(object $pdo, string $processing_no)
{
    $query = "DELETE FROM voucher_receiving WHERE processing_no = :processing_no";
    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no", $processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}
function voucher_pending_to_incoming(
    object $pdo,
    string $processing_no,
    string $dv_no,
    string $ors_no,
    string $ada_check_no,
    string $payee,
    string $address,
    string $particulars,
    string $tin_employee_no,
    string $amount,
    string $voucher_type,
    string $voucher_date,
    string $datetime_action,
    string $office_from,
    string $office_to,
    string $sender_udc,
    string $receiver_udc,
    string $encoded_by,
    string $encoded_from,
    string $datetime_encoded,
    string $forwarded_by,
    string $process_status,
    string $combined_remarks,
    string $remarks,
    ?string $coa_options_override = null,
    ?string $coa_category_override = null,
    ?string $coa_subsection_override = null
) {
    // Preserve stored gross/charged from receiving; POST amount may be the effective net value.
    $grossAmount = $amount;
    $charged_amount = null;
    $supporting_documents = null;
    $coa_options = null;
    $coa_category = null;
    $coa_subsection = null;
    $selectQuery = "SELECT amount, charged_amount, supporting_documents, coa_options, coa_category, coa_subsection FROM voucher_receiving WHERE processing_no = :processing_no";
    $selectStmt = $pdo->prepare($selectQuery);
    $selectStmt->bindParam(":processing_no", $processing_no);
    $selectStmt->execute();
    if ($row = $selectStmt->fetch(PDO::FETCH_ASSOC)) {
        $resolvedAmounts = voucher_resolve_stored_amounts($row, $grossAmount);
        $grossAmount = $resolvedAmounts['gross'];
        $charged_amount = $resolvedAmounts['charged'];
        $supporting_documents = $row['supporting_documents'] ?? null;
        $coa_options = $row['coa_options'] ?? null;
        $coa_category = $row['coa_category'] ?? null;
        $coa_subsection = $row['coa_subsection'] ?? null;
    }

    $amount = voucher_prepare_stored_amount($pdo, $grossAmount);

    if ($coa_options_override !== null && trim($coa_options_override) !== '') {
        $coa_options = $coa_options_override;
    }
    if ($coa_category_override !== null && trim($coa_category_override) !== '') {
        $coa_category = $coa_category_override;
    }
    if ($coa_subsection_override !== null && trim($coa_subsection_override) !== '') {
        $coa_subsection = $coa_subsection_override;
    }

    // Carry over existing process_history (if any) so new actions are concatenated,
    // not started from scratch when the voucher enters Incoming.
    $process_history = null;
    try {
        $histStmt = $pdo->prepare("SELECT process_history FROM voucher_tracking WHERE processing_no = :processing_no LIMIT 1");
        $histStmt->bindParam(":processing_no", $processing_no);
        $histStmt->execute();
        if ($histRow = $histStmt->fetch(PDO::FETCH_ASSOC)) {
            $histValue = trim((string)($histRow['process_history'] ?? ''));
            if ($histValue !== '') {
                $process_history = $histValue;
            }
        }
    } catch (PDOException $e) {
        // If the column/table is missing or any error occurs, just leave process_history as null.
    }

    $query = "INSERT INTO voucher_incoming (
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
                ) 
                VALUES (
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
                    :combined_remarks,
                    :sender_remarks,
                    :supporting_documents,
                    :coa_options,
                    :coa_category,
                    :coa_subsection,
                    :process_history
                )";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);
    $statement->bindParam(":dv_no",$dv_no);
    $statement->bindParam(":ors_no",$ors_no);
    $statement->bindParam(":ada_check_no",$ada_check_no);
    $statement->bindParam(":payee",$payee);
    $statement->bindParam(":address",$address);
    $statement->bindParam(":particulars",$particulars);
    $statement->bindValue(":amount", $amount, PDO::PARAM_STR);
    $statement->bindParam(":charged_amount",$charged_amount);
    $statement->bindParam(":voucher_type",$voucher_type);
    $statement->bindParam(":voucher_date",$voucher_date);
    $statement->bindParam(":tin_employee_no",$tin_employee_no);
    $statement->bindParam(":datetime_forwarded",$datetime_action);
    $statement->bindParam(":sender_udc",$sender_udc);
    $statement->bindParam(":receiver_udc",$receiver_udc);
    $statement->bindParam(":office_from",$office_from);
    $statement->bindParam(":office_to",$office_to);
    $statement->bindParam(":encoded_by",$encoded_by);
    $statement->bindParam(":encoded_from",$encoded_from);
    $statement->bindParam(":datetime_encoded",$datetime_encoded);
    $statement->bindParam(":forwarded_by",$forwarded_by);
    $statement->bindParam(":process_status",$process_status);
    $statement->bindParam(":sender_remarks",$remarks);
    $statement->bindParam(":combined_remarks",$combined_remarks);
    $statement->bindParam(":supporting_documents",$supporting_documents);
    $statement->bindParam(":coa_options",$coa_options);
    $statement->bindParam(":coa_category",$coa_category);
    $statement->bindParam(":coa_subsection",$coa_subsection);
    $statement->bindParam(":process_history",$process_history);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function voucher_pending_to_sent(
    object $pdo,
    string $processing_no,
    string $dv_no,
    string $ors_no,
    string $ada_check_no,
    string $payee,
    string $address,
    string $particulars,
    string $tin_employee_no,
    string $amount,
    string $voucher_type,
    string $voucher_date,
    string $datetime_action,
    string $office_from,
    string $office_to,
    string $sender_udc,
    string $receiver_udc,
    string $encoded_by,
    string $encoded_from,
    string $datetime_encoded,
    string $forwarded_by,
    string $process_status,
    string $combined_remarks,
    string $remarks,
    ?string $coa_options_override = null,
    ?string $coa_category_override = null,
    ?string $coa_subsection_override = null
) {
    // Preserve stored gross/charged from receiving; POST amount may be the effective net value.
    $grossAmount = $amount;
    $charged_amount = null;
    $supporting_documents = null;
    $coa_options = null;
    $coa_category = null;
    $coa_subsection = null;
    $selectQuery = "SELECT amount, charged_amount, supporting_documents, coa_options, coa_category, coa_subsection FROM voucher_receiving WHERE processing_no = :processing_no";
    $selectStmt = $pdo->prepare($selectQuery);
    $selectStmt->bindParam(":processing_no", $processing_no);
    $selectStmt->execute();
    if ($row = $selectStmt->fetch(PDO::FETCH_ASSOC)) {
        $resolvedAmounts = voucher_resolve_stored_amounts($row, $grossAmount);
        $grossAmount = $resolvedAmounts['gross'];
        $charged_amount = $resolvedAmounts['charged'];
        $supporting_documents = $row['supporting_documents'] ?? null;
        $coa_options = $row['coa_options'] ?? null;
        $coa_category = $row['coa_category'] ?? null;
        $coa_subsection = $row['coa_subsection'] ?? null;
    }

    $amount = voucher_prepare_stored_amount($pdo, $grossAmount);

    if ($coa_options_override !== null && trim($coa_options_override) !== '') {
        $coa_options = $coa_options_override;
    }
    if ($coa_category_override !== null && trim($coa_category_override) !== '') {
        $coa_category = $coa_category_override;
    }
    if ($coa_subsection_override !== null && trim($coa_subsection_override) !== '') {
        $coa_subsection = $coa_subsection_override;
    }

    $query = "INSERT INTO voucher_sent (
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
                    coa_subsection
                ) 
                VALUES (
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
                    :combined_remarks,
                    :sender_remarks,
                    :supporting_documents,
                    :coa_options,
                    :coa_category,
                    :coa_subsection
                )";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);
    $statement->bindParam(":dv_no",$dv_no);
    $statement->bindParam(":ors_no",$ors_no);
    $statement->bindParam(":ada_check_no",$ada_check_no);
    $statement->bindParam(":payee",$payee);
    $statement->bindParam(":address",$address);
    $statement->bindParam(":particulars",$particulars);
    $statement->bindValue(":amount", $amount, PDO::PARAM_STR);
    $statement->bindParam(":charged_amount",$charged_amount);
    $statement->bindParam(":voucher_type",$voucher_type);
    $statement->bindParam(":voucher_date",$voucher_date);
    $statement->bindParam(":tin_employee_no",$tin_employee_no);
    $statement->bindParam(":datetime_forwarded",$datetime_action);
    $statement->bindParam(":sender_udc",$sender_udc);
    $statement->bindParam(":receiver_udc",$receiver_udc);
    $statement->bindParam(":office_from",$office_from);
    $statement->bindParam(":office_to",$office_to);
    $statement->bindParam(":encoded_by",$encoded_by);
    $statement->bindParam(":encoded_from",$encoded_from);
    $statement->bindParam(":datetime_encoded",$datetime_encoded);
    $statement->bindParam(":forwarded_by",$forwarded_by);
    $statement->bindParam(":process_status",$process_status);
    $statement->bindParam(":sender_remarks",$remarks);
    $statement->bindParam(":combined_remarks",$combined_remarks);
    $statement->bindParam(":supporting_documents",$supporting_documents);
    $statement->bindParam(":coa_options",$coa_options);
    $statement->bindParam(":coa_category",$coa_category);
    $statement->bindParam(":coa_subsection",$coa_subsection);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function update_received_voucher(object $pdo, string $processing_no, string $dv_no, string $ors_no, string $ada_check_no, string $action, string $datetime_action, string $combined_remarks) {

    $query = "UPDATE voucher_tracking SET dv_no = :dv_no, ors_no = :ors_no, ada_check_no = :ada_check_no, voucher_status = :voucher_status, datetime_status = :datetime_status, remarks = :remarks, active_status = 'yes' WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":ors_no",$ors_no);
    $statement->bindParam(":dv_no",$dv_no);
    $statement->bindParam(":ada_check_no",$ada_check_no);
    $statement->bindParam(":voucher_status",$action);
    $statement->bindParam(":datetime_status",$datetime_action);
    $statement->bindParam(":processing_no",$processing_no);
    $statement->bindParam(":remarks",$combined_remarks);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function voucher_receiving_get_processing_no (object $pdo, $processing_no){
    $query = "SELECT * FROM voucher_incoming INNER JOIN voucher_sent ON voucher_incoming.processing_no = voucher_sent.processing_no WHERE voucher_incoming.processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no",$processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function set_voucher_transmit_status(object $pdo, string $processing_no, string $transmit_status)
{
    $query = "UPDATE voucher_receiving SET transmit = :transmit_status WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":transmit_status", $transmit_status);
    $statement->bindParam(":processing_no", $processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function set_voucher_status(object $pdo, string $processing_no, string $process_status)
{
    $query = "UPDATE voucher_receiving SET process_status = :process_status WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":process_status", $process_status);
    $statement->bindParam(":processing_no", $processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function update_document(object $pdo, string $ors_no, string $processing_no)
{
    $query = "UPDATE voucher_receiving SET ors_no = :ors_no WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":ors_no", $ors_no);
    $statement->bindParam(":processing_no", $processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function update_dv(object $pdo, string $dv_no, string $processing_no)
{
    $query = "UPDATE voucher_receiving SET dv_no = :dv_no WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":dv_no", $dv_no);
    $statement->bindParam(":processing_no", $processing_no);

    $statement->execute();

    return $statement->rowCount() > 0;
}

function update_ada_check_no(object $pdo, string $ada_check_no, string $processing_no)
{
    $query = "UPDATE voucher_receiving SET ada_check_no = :ada_check_no WHERE processing_no = :processing_no";

    $statement = $pdo->prepare($query);
    $statement->bindParam(':ada_check_no', $ada_check_no);
    $statement->bindParam(':processing_no', $processing_no);
    $statement->execute();

    return $statement->rowCount() > 0;
}

/**
 * @return array{updated: bool, effective_amount: string, charged_amount: ?string}
 */
function update_amount(object $pdo, string $processing_no, string $netAmount, string $grossAmount = ''): array
{
    vouchers_amount_ensure_string_column($pdo);

    $netNorm = ensure_amount_two_decimals($netAmount);

    $select = $pdo->prepare('SELECT amount, charged_amount FROM voucher_receiving WHERE processing_no = :processing_no LIMIT 1');
    $select->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $select->execute();
    $row = $select->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'updated' => false,
            'effective_amount' => $netNorm,
            'charged_amount' => null,
        ];
    }

    $originalAmount = ensure_amount_two_decimals(normalize_amount_string($row['amount'] ?? ''));
    $existingCharged = amount_is_non_zero($row['charged_amount'] ?? null)
        ? ensure_amount_two_decimals(amount_pdo_value_to_string($row['charged_amount']))
        : '';

    if ($grossAmount !== '') {
        $grossNorm = ensure_amount_two_decimals($grossAmount);
    } else {
        $grossNorm = $originalAmount;
    }

    $charged = null;
    if ($netNorm !== '' && !amounts_equal_string($netNorm, $grossNorm)) {
        $charged = $netNorm;
    } elseif ($grossAmount === '' && $netNorm !== '' && !amounts_equal_string($netNorm, $originalAmount)) {
        $charged = $netNorm;
    }

    $effectiveCurrent = $existingCharged !== '' ? $existingCharged : $originalAmount;
    $grossChanged = !amounts_equal_string($grossNorm, $originalAmount);
    $chargedChanged = !amounts_equal_string($charged ?? '', $existingCharged);

    if (!$grossChanged && !$chargedChanged) {
        return [
            'updated' => false,
            'effective_amount' => $effectiveCurrent,
            'charged_amount' => $existingCharged !== '' ? $existingCharged : null,
        ];
    }

    $query = 'UPDATE voucher_receiving SET amount = :amount, charged_amount = :charged_amount WHERE processing_no = :processing_no';

    $statement = $pdo->prepare($query);
    $statement->bindValue(':amount', $grossNorm, PDO::PARAM_STR);
    $statement->bindValue(':charged_amount', $charged, $charged === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->execute();

    sync_voucher_tracking_gross_amount($pdo, $processing_no, $grossNorm);
    sync_voucher_tracking_charged_amount($pdo, $processing_no, $charged);

    $effective = $charged ?? $grossNorm;

    return [
        'updated' => $statement->rowCount() > 0,
        'effective_amount' => $effective,
        'charged_amount' => $charged,
    ];
}

/**
 * @return array{updated: bool}
 */
function update_voucher_details(
    object $pdo,
    string $processing_no,
    string $address,
    string $particulars,
    string $voucher_date
): array {
    $query = 'UPDATE voucher_receiving SET
        address = :address,
        particulars = :particulars,
        voucher_date = :voucher_date
        WHERE processing_no = :processing_no';

    $statement = $pdo->prepare($query);
    $statement->bindValue(':address', $address, PDO::PARAM_STR);
    $statement->bindValue(':particulars', $particulars, PDO::PARAM_STR);
    $statement->bindValue(':voucher_date', $voucher_date, PDO::PARAM_STR);
    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->execute();

    $vouchersQuery = 'UPDATE vouchers SET
        address = :address,
        particulars = :particulars,
        voucher_date = :voucher_date
        WHERE processing_no = :processing_no';
    $vouchersStatement = $pdo->prepare($vouchersQuery);
    $vouchersStatement->bindValue(':address', $address, PDO::PARAM_STR);
    $vouchersStatement->bindValue(':particulars', $particulars, PDO::PARAM_STR);
    $vouchersStatement->bindValue(':voucher_date', $voucher_date, PDO::PARAM_STR);
    $vouchersStatement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $vouchersStatement->execute();

    return [
        'updated' => $statement->rowCount() > 0,
    ];
}

/**
 * @return array{updated: bool}
 */
function update_voucher_payee(object $pdo, string $processing_no, string $payee): array
{
    $payee = trim($payee);
    $query = 'UPDATE voucher_receiving SET payee = :payee WHERE processing_no = :processing_no';
    $statement = $pdo->prepare($query);
    $statement->bindValue(':payee', $payee, PDO::PARAM_STR);
    $statement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $statement->execute();

    $vouchersQuery = 'UPDATE vouchers SET payee = :payee WHERE processing_no = :processing_no';
    $vouchersStatement = $pdo->prepare($vouchersQuery);
    $vouchersStatement->bindValue(':payee', $payee, PDO::PARAM_STR);
    $vouchersStatement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $vouchersStatement->execute();

    $trackingQuery = 'UPDATE voucher_tracking SET payee = :payee WHERE processing_no = :processing_no';
    $trackingStatement = $pdo->prepare($trackingQuery);
    $trackingStatement->bindValue(':payee', $payee, PDO::PARAM_STR);
    $trackingStatement->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
    $trackingStatement->execute();

    return [
        'updated' => $statement->rowCount() > 0,
    ];
}

function get_employee_name_by_designation(object $pdo, string $designation, string $office = ''): ?string
{
    $query = "SELECT TRIM(CONCAT_WS(' ',
                NULLIF(TRIM(ug.emp_fn), ''),
                NULLIF(TRIM(ug.emp_mi), ''),
                NULLIF(TRIM(ug.emp_ln), '')
            )) AS full_name
            FROM designation_limit dl
            INNER JOIN user_group ug ON FIND_IN_SET(ug.udc, dl.designated_udc)
            WHERE dl.designation = :designation";

    if ($office !== '') {
        $query .= " AND ug.office = :office";
    }

    $query .= " ORDER BY ug.emp_ln ASC, ug.emp_fn ASC, ug.emp_mi ASC LIMIT 1";

    $statement = $pdo->prepare($query);
    $statement->bindParam(":designation", $designation);

    if ($office !== '') {
        $statement->bindParam(":office", $office);
    }

    $statement->execute();
    $result = $statement->fetch(PDO::FETCH_ASSOC);
    $fullName = trim((string)($result['full_name'] ?? ''));

    return $fullName !== '' ? $fullName : null;
}