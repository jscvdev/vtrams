<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/components/helpers/amount_helper.inc.php';
require_once __DIR__ . '/../../core/components/helpers/voucher_tracking_helper.inc.php';
require_once __DIR__ . '/../../core/components/helpers/voucher_coa_helper.inc.php';
require_once __DIR__ . '/../voucher_module/voucher.model.inc.php';

function voucher_document_user_action(
    object $pdo,
    string $processing_no,
    string $ors_no,
    string $ada_check_no,
    string $dv_no,
    string $payee,
    string $address,
    string $particulars,
    string $tin_employee_no,
    string $amount,
    string $voucher_type,
    string $voucher_date,
    string $action,
    string $action_by,
    string $action_from,
    string $datetime_action,
    string $office_from,
    string $office_to,
    string $encoded_by,
    string $remarks,
    string $coa_options = null,
    string $coa_category = null,
    string $coa_subsection = null
) {
    vouchers_amount_ensure_string_column($pdo);
    $amount = ensure_amount_two_decimals($amount);

    $coaFields = voucher_coa_resolve($pdo, $processing_no, $coa_options, $coa_category, $coa_subsection);
    $coa_options = $coaFields['coa_options'];
    $coa_category = $coaFields['coa_category'];
    $coa_subsection = $coaFields['coa_subsection'];

    $query = "INSERT INTO voucher_action_logs (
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
                    :coa_options,
                    :coa_category,
                    :coa_subsection
              )";

    $statement = $pdo->prepare($query);

    $statement->bindParam(":processing_no", $processing_no);
    $statement->bindParam(":ors_no", $ors_no);
    $statement->bindParam(":ada_check_no", $ada_check_no);
    $statement->bindParam(":dv_no", $dv_no);
    $statement->bindParam(":payee", $payee);
    $statement->bindParam(":address", $address);
    $statement->bindParam(":tin_employee_no", $tin_employee_no);
    $statement->bindParam(":particulars", $particulars);
    $statement->bindValue(":amount", $amount, PDO::PARAM_STR);
    $statement->bindParam(":voucher_type", $voucher_type);
    $statement->bindParam(":voucher_date", $voucher_date);
    $statement->bindParam(":action", $action);
    $statement->bindParam(":action_by", $action_by);
    $statement->bindParam(":action_from", $action_from);
    $statement->bindParam(":datetime_action", $datetime_action);
    $statement->bindParam(":office_from", $office_from);
    $statement->bindParam(":office_to", $office_to);
    $statement->bindParam(":encoded_by", $encoded_by);
    $statement->bindParam(":remarks", $remarks);
    $statement->bindValue(':coa_options', $coa_options, $coa_options === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(':coa_category', $coa_category, $coa_category === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $statement->bindValue(':coa_subsection', $coa_subsection, $coa_subsection === null ? PDO::PARAM_NULL : PDO::PARAM_STR);

    $statement->execute();

    $inserted = $statement->rowCount() > 0;
    voucher_coa_sync_tracking($pdo, $processing_no, $coa_options, $coa_category, $coa_subsection);

    // When an action is logged, append
    // "FULL EMPLOYEE NAME | action | section/unit/division | office"
    // to process_history in all relevant voucher tables.
    if ($inserted) {
        $historySection = voucher_tracking_resolve_action_from_for_history($pdo, $action_by, $action_from);
        $historyOffice = voucher_tracking_resolve_office_for_history($pdo, $action_by, $office_from, $office_to);
        $history_line = trim($action_by) . ' | ' . trim($action) . ' | ' . trim($historySection) . ' | ' . trim($historyOffice);

        // Protect against empty lines; still useful to record that something happened
        if ($history_line !== ' |  |  | ') {
            // Canonical row first, then queue tables. Skip tables with no matching row so
            // InnoDB does not take next-key/gap locks on empty ranges (a common deadlock).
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

                    $sql = "
                    UPDATE `{$table}`
                    SET process_history = TRIM(BOTH '\n' FROM CONCAT(
                        COALESCE(process_history, ''),
                        CASE
                            WHEN process_history IS NULL OR process_history = '' THEN ''
                            ELSE '\n'
                        END,
                        :history_line
                    ))
                    WHERE processing_no = :processing_no
                ";

                    $updateStmt = $pdo->prepare($sql);
                    $updateStmt->bindValue(':history_line', $history_line, PDO::PARAM_STR);
                    $updateStmt->bindValue(':processing_no', $processing_no, PDO::PARAM_STR);
                    $updateStmt->execute();
                } catch (PDOException) {
                    // Table or process_history column may be absent on partial installs.
                }
            }
        }
    }

    return $inserted;
}