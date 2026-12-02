<?php
include('../includes/header.php');
require_once __DIR__ . '/../../protected/core/components/helpers/audit_helper.inc.php';
AuditHelper::logPageView('Sent');
include('../../protected/handler/voucher_sent_module/voucher_sent_errhandler.inc.php');
require '../../protected/core/components/notifications/err_handler_custom_alert.php';
check_voucher_sent_errors();

require_once __DIR__ . '/checklist_config.php';
require_once __DIR__ . '/../../protected/core/components/security/filter_input.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/cursor_pagination_helper.php';
require_once __DIR__ . '/../../protected/core/components/helpers/voucher_portal_query_helper.php';
require_once __DIR__ . '/../../protected/core/components/helpers/voucher_table_filter_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/voucher_tracking_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/amount_helper.inc.php';
$dashboard_voucher_types = checklist_types_with_labels();
$voucher_type_filter = isset($_GET['voucher_type']) && $_GET['voucher_type'] !== 'all' ? trim((string) $_GET['voucher_type']) : 'all';

$rowsPerPage = clamp_int($_GET['rowsPerPage'] ?? null, 1, 50, 50);
$maxBrowse = 100;
$rawQ = (string) ($_GET['q'] ?? '');
$q = filterInput($rawQ);
$invalidSearch = (trim($rawQ) !== '' && $q === '');
$tableFilterSrc = $_GET;
if (!isset($tableFilterSrc['sort']) || trim((string) $tableFilterSrc['sort']) === '') {
    $tableFilterSrc['sort'] = 'desc';
}
$tableFilter = voucher_table_filter_parse($tableFilterSrc);
$sentDateExpr = 'COALESCE(NULLIF(TRIM(datetime_forwarded), \'\'), datetime_encoded)';
[$tableDateSql, $tableDateParams] = voucher_table_filter_date_sql($sentDateExpr, $tableFilter, 'vsent');
$tableOrderSql = voucher_table_filter_order_sql($sentDateExpr, 'processing_no', $tableFilter);

$sentSearchCols = [
    'processing_no', 'ors_no', 'dv_no', 'ada_check_no', 'payee', 'office_from', 'office_to', 'address', 'particulars',
    'tin_employee_no', 'voucher_type', 'remarks', 'sender_remarks', 'datetime_forwarded',
    'datetime_encoded', 'sender_udc', 'receiver_udc', 'encoded_by', 'encoded_from',
    'forwarded_by', 'process_status', 'process_history', 'supporting_documents',
];

$searchParams = [];
$searchSql = '';
if (!$invalidSearch && $q !== '') {
    $searchSql = voucher_portal_like_search_fragment($pdo, 'voucher_sent', $q, $sentSearchCols, $searchParams);
}

$udc_param = '%' . $_SESSION['logged_user_udc'] . '%';

if ($invalidSearch) {
    $dbCount = 0;
} else {
    $countSql = 'SELECT COUNT(*) AS total FROM voucher_sent WHERE sender_udc LIKE :udc';
    if ($voucher_type_filter !== 'all') {
        $countSql .= ' AND voucher_type = :voucher_type';
    }
    $countSql .= $searchSql . $tableDateSql;
    $stmtCount = $pdo->prepare($countSql);
    $stmtCount->bindValue(':udc', $udc_param, PDO::PARAM_STR);
    if ($voucher_type_filter !== 'all') {
        $stmtCount->bindValue(':voucher_type', $voucher_type_filter, PDO::PARAM_STR);
    }
    foreach ($searchParams as $key => $pair) {
        $stmtCount->bindValue($key, $pair[0], $pair[1]);
    }
    foreach ($tableDateParams as $key => $value) {
        $stmtCount->bindValue($key, $value, PDO::PARAM_INT);
    }
    $stmtCount->execute();
    $dbCount = (int) $stmtCount->fetch(PDO::FETCH_ASSOC)['total'];
}

$displayTotal = min($dbCount, $maxBrowse);
$totalPages = $displayTotal > 0 ? (int) ceil($displayTotal / $rowsPerPage) : 1;
$currentPage = isset($_GET['page']) ? (int) $_GET['page'] : 1;
$currentPage = max(1, min($currentPage, $totalPages));
$offset = ($currentPage - 1) * $rowsPerPage;
$fetchLimit = $displayTotal > 0 ? min($rowsPerPage, max(0, $maxBrowse - $offset)) : 0;

$dataSql = 'SELECT * FROM voucher_sent WHERE sender_udc LIKE :udc';
if ($voucher_type_filter !== 'all') {
    $dataSql .= ' AND voucher_type = :voucher_type';
}
$dataSql .= $searchSql . $tableDateSql . ' ORDER BY ' . $tableOrderSql . ' LIMIT :lim OFFSET :off';
$fetch_voucher_sent_data = $pdo->prepare($dataSql);
$fetch_voucher_sent_data->bindValue(':udc', $udc_param, PDO::PARAM_STR);
if ($voucher_type_filter !== 'all') {
    $fetch_voucher_sent_data->bindValue(':voucher_type', $voucher_type_filter, PDO::PARAM_STR);
}
foreach ($searchParams as $key => $pair) {
    $fetch_voucher_sent_data->bindValue($key, $pair[0], $pair[1]);
}
foreach ($tableDateParams as $key => $value) {
    $fetch_voucher_sent_data->bindValue($key, $value, PDO::PARAM_INT);
}
$fetch_voucher_sent_data->bindValue(':lim', $fetchLimit, PDO::PARAM_INT);
$fetch_voucher_sent_data->bindValue(':off', $offset, PDO::PARAM_INT);
$fetch_voucher_sent_data->execute();
$sentRows = $fetch_voucher_sent_data->fetchAll(PDO::FETCH_ASSOC);
$sentHistoryMap = voucher_tracking_fetch_display_history_map(
    $pdo,
    array_column($sentRows, 'processing_no')
);

$totalRows = $displayTotal;
$sentPageUrl = static function (int $page) use ($rowsPerPage, $voucher_type_filter, $rawQ, $tableFilter): string {
    return build_voucher_portal_page_url($page, $rowsPerPage, $voucher_type_filter, $rawQ)
        . voucher_table_filter_query_suffix($tableFilter);
};

?>
<!--=============== MAIN ===============!-->
<div class="main main--voucher-dashboard" id="main">
    <header class="voucher-dashboard-header">
        <h1 class="voucher-dashboard-title">Sent</h1>
    </header>
    <style>
        /* Keep sent filter toolbar in one row */
        #sentFilterForm {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            width: 100%;
            gap: 10px;
        }

        #sentFilterForm .filter-ymd-select--sort {
            min-width: 11.5rem;
        }

        #sentFilterForm .filter-chips {
            flex: 0 0 auto;
            flex-wrap: nowrap !important;
        }

        #sentFilterForm .filter-search {
            flex: 1 1 auto;
            min-width: 0 !important;
        }

        /* Modernized voucher type dropdown */
        #sentFilterForm .filter-type-select.filter-type-select--modern {
            position: relative;
            display: inline-flex;
            align-items: center;
            min-width: 280px;
            height: 42px;
            padding: 0;
            border: 1px solid #d4dbe6;
            border-radius: 12px;
            background: #fff;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);
            overflow: visible;
            z-index: 20;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern::after {
            content: "";
            position: absolute;
            right: 14px;
            top: 50%;
            width: 8px;
            height: 8px;
            border-right: 2px solid #6b7280;
            border-bottom: 2px solid #6b7280;
            transform: translateY(-60%) rotate(45deg);
            pointer-events: none;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom::after {
            transition: transform 120ms ease;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom.is-open::after {
            transform: translateY(-35%) rotate(-135deg);
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom .filter-type-trigger {
            width: 100%;
            height: 100%;
            border: none;
            background: transparent;
            text-align: left;
            padding: 0 34px 0 14px;
            color: #1f2937;
            font-size: 14px;
            font-weight: 500;
            line-height: 1.25;
            cursor: pointer;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom .filter-type-menu {
            position: absolute;
            top: calc(100% + 8px);
            left: 0;
            right: 0;
            z-index: 30;
            max-height: 280px;
            overflow-y: auto;
            padding: 6px;
            border-radius: 12px;
            border: 1px solid #d7dee8;
            background: #ffffff;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);
            display: none;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom.is-open .filter-type-menu {
            display: block;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom .filter-type-option {
            width: 100%;
            border: none;
            background: transparent;
            border-radius: 8px;
            padding: 9px 10px;
            text-align: left;
            font-size: 14px;
            line-height: 1.2;
            color: #1f2937;
            cursor: pointer;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom .filter-type-option:hover {
            background: #f3f6fb;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern.filter-type-select--custom .filter-type-option.is-active {
            background: #e8f0ff;
            color: #1d4ed8;
            font-weight: 600;
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern:hover {
            border-color: #c2ccda;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
        }

        #sentFilterForm .filter-type-select.filter-type-select--modern:focus-within {
            border-color: #8fb2ff;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.2);
        }

        /* Row burger menu (View / Status Report History) */
        .voucher-row-menu-cell {
            width: 44px;
            padding-left: 4px !important;
            padding-right: 4px !important;
            text-align: center;
            vertical-align: middle;
        }

        .voucher-row-menu {
            position: relative;
            display: inline-flex;
            justify-content: center;
            align-items: center;
        }

        .voucher-row-menu-trigger {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            background: linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
            color: #4b5563;
            cursor: pointer;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);
            transition: background 120ms ease, border-color 120ms ease, box-shadow 120ms ease, color 120ms ease, transform 120ms ease;
        }

        .voucher-row-menu-trigger:hover,
        .voucher-row-menu.is-open .voucher-row-menu-trigger {
            background: linear-gradient(180deg, #f8fbff 0%, #eef4ff 100%);
            border-color: #c7d7fe;
            color: #1d4ed8;
            box-shadow: 0 4px 12px rgba(59, 130, 246, 0.16);
            transform: translateY(-1px);
        }

        .voucher-row-menu-trigger i {
            font-size: 18px;
            line-height: 1;
        }

        .voucher-row-menu-dropdown {
            position: fixed;
            z-index: 501;
            width: 128px;
            min-width: 128px;
            max-width: 128px;
            padding: 4px;
            border: 1px solid #e5e7eb;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);
            display: none;
            box-sizing: border-box;
        }

        .voucher-row-menu-dropdown.is-open {
            display: block;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-item.btn {
            width: 100% !important;
            min-width: 0 !important;
            min-height: 32px;
            margin: 0;
            padding: 6px 8px !important;
            border: none;
            border-radius: 6px;
            background: transparent;
            color: #374151;
            font-size: 12px;
            font-weight: 600;
            letter-spacing: 0.01em;
            display: inline-flex !important;
            align-items: center;
            justify-content: flex-start;
            gap: 8px;
            box-shadow: none;
            box-sizing: border-box;
            transition: background 120ms ease, color 120ms ease;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-item.btn i {
            width: 16px;
            flex: 0 0 16px;
            font-size: 15px;
            color: #6b7280;
            line-height: 1;
            text-align: center;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-item.btn span {
            flex: 1 1 auto;
            line-height: 1.2;
            text-align: left;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-item.btn:hover {
            background: #f3f6fb;
            color: #1d4ed8;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-item.btn:hover i {
            color: #2563eb;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-link {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 8px;
            width: 100%;
            min-height: 32px;
            border: none;
            border-radius: 6px;
            padding: 6px 8px;
            box-sizing: border-box;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.2;
            letter-spacing: 0.01em;
            color: #374151;
            text-decoration: none;
            background: transparent;
            cursor: pointer;
            transition: background 120ms ease, color 120ms ease;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-link i {
            width: 16px;
            flex: 0 0 16px;
            font-size: 15px;
            color: #6b7280;
            line-height: 1;
            text-align: center;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-link span {
            flex: 1 1 auto;
            text-align: left;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-link:hover {
            background: #f3f6fb;
            color: #1d4ed8;
        }

        .voucher-row-menu-dropdown .voucher-row-menu-link:hover i {
            color: #2563eb;
        }
    </style>
    <div class="voucher-card voucher-card--filter">
        <div class="filter-toolbar">
            <div class="filter-left">
                <form method="GET" action="" id="sentFilterForm" class="filter-toolbar-form">
                    <div class="filter-chips" aria-label="Voucher filter tools">
                        <a class="filter-icon-btn" href="voucher_sent.php" aria-label="Home">
                        </a>
                        <button type="button" class="filter-icon-btn" aria-label="Copy">
                        </button>
                        <label class="filter-type-select filter-type-select--modern filter-type-select--custom" id="filterTypeDropdown" aria-label="Filter by voucher type">
                            <?php
                            $active_type_label = 'All Types';
                            foreach ($dashboard_voucher_types as $type_value => $type_label) {
                                if ($voucher_type_filter === (string) $type_value) {
                                    $active_type_label = (string) $type_label;
                                    break;
                                }
                            }
                            ?>
                            <input type="hidden" name="voucher_type" id="filterInputType" value="<?= htmlspecialchars((string) $voucher_type_filter, ENT_QUOTES, 'UTF-8') ?>">
                            <button type="button" class="filter-type-trigger" id="filterTypeTrigger" aria-haspopup="listbox" aria-expanded="false">
                                <?= htmlspecialchars((string) $active_type_label, ENT_QUOTES, 'UTF-8') ?>
                            </button>
                            <div class="filter-type-menu" id="filterTypeMenu" role="listbox" aria-label="Voucher type options">
                                <button type="button" class="filter-type-option <?= $voucher_type_filter === 'all' ? 'is-active' : '' ?>" data-value="all">All Types</button>
                                <?php foreach ($dashboard_voucher_types as $type_value => $type_label): ?>
                                    <button
                                        type="button"
                                        class="filter-type-option <?= $voucher_type_filter === (string) $type_value ? 'is-active' : '' ?>"
                                        data-value="<?= htmlspecialchars((string) $type_value, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars((string) $type_label, ENT_QUOTES, 'UTF-8') ?>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </label>
                    </div>
                    <?php voucher_table_filter_render_controls($tableFilter, [
                        'include_recent_sort' => true,
                    ]); ?>
                    <div class="filter-search">
                        <input type="text" id="filterInput" name="q" value="<?php echo htmlspecialchars($rawQ, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Payee, office, or processing no." autocomplete="off">
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="popup-form voucher-premium-modal popup-form--compact" id="popupForm">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p id="form_title">Return Voucher</p>
                <i class="ri-close-fill close-icon" id="close_popup4"></i>
            </div>
            <form action="../../protected/handler/voucher_sent_module/voucher_sent_handler.php" class="f-container" method="post" id="myIncomingForm">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Processing No.</label>
                                <input type="text" name="processing_no" class="processing_no form-custom-input" id="processing_no" value="" placeholder="Processing No." required readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">ORS No.</label>
                                <input type="text" name="ors_no" class="ors_no form-custom-input" id="ors_no" value="" placeholder="ORS No." readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">ADA/Check No.</label>
                                <input type="text" name="ada_check_no" class="ada_check_no form-custom-input" id="ada_check_no" value="" placeholder="ADA/Check No." readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">DV No.</label>
                                <input type="text" name="dv_no" class="dv_no form-custom-input" id="dv_no" value="" placeholder="DV No." readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Payee</label>
                                <input type="text" name="payee" class="payee form-custom-input" id="payee" value="" placeholder="Payee" required readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Address</label>
                                <input type="text" name="address" class="address form-custom-input" id="address" value="" placeholder="Address" required readonly>
                            </div>
                        </div>
                    </div>
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Particulars</label>
                                <textarea name="particulars" id="particulars" cols="30" rows="10" class="multi-line-input particulars form-custom-multi-input" placeholder="Particulars ...." required readonly></textarea>
                            </div>
                            <div class="label-input__container">
                                <label for="">TIN/Employee No.</label>
                                <input type="text" name="tin_employee_no" class="tin_employee_no form-custom-input" id="tin_employee_no" value="" placeholder="TIN/Employee No." readonly>
                            </div>
                            <div class="label-input__container number-input amount_primary_block">
                                <label for="">Amount</label>
                                <input type="text" name="string_amount" class="string_amount form-custom-input" placeholder="Amount" required readonly>
                            </div>
                            <div class="label-input__container number-input hidden_input">
                                <label for="">Amount</label>
                                <input type="number" min="1" data-abs-min="1" name="amount" class="amount form-custom-input" value="1" placeholder="Amount" required readonly>
                            </div>
                            <!-- Only shown when an original/charged pair exists -->
                            <div class="label-input__container number-input hidden_input original_charged_container">
                                <label for="">Original Amount</label>
                                <input type="text" name="original_string_amount" class="original_string_amount form-custom-input" id="original_string_amount" placeholder="Original Amount" readonly>
                            </div>
                            <div class="label-input__container number-input charged_amount_container" style="display: none;">
                                <label for="">Charged Amount (Edited)</label>
                                <input type="text" name="charged_string_amount" class="charged_string_amount form-custom-input" id="charged_string_amount" placeholder="Charged Amount (Edited)" style="color: red;" readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Voucher Date</label>
                                <input type="date" name="voucher_date" class="voucher_date form-custom-input" id="voucher_date" value="" required readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Remarks</label>
                                <input type="text" name="sender_remarks" class="sender_remarks form-custom-input" id="sender_remarks" value="" placeholder="Sender Remarks" readonly>
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Combined Remarks</label>
                                <input type="text" name="combined_remarks" class="combined_remarks form-custom-input" id="combined_remarks" value="" placeholder="Combined Remarks" readonly>
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Office From</label>
                                <input type="text" name="office_from" class="office_from" id="office_from" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Office To</label>
                                <input type="text" name="office_to" class="office_to" id="office_to" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">SUDC</label>
                                <input type="text" name="sender_udc" class="sender_udc" id="sender_udc" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">RUDC</label>
                                <input type="text" name="receiver_udc" class="receiver_udc" id="receiver_udc" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Encoded By</label>
                                <input type="text" name="encoded_by" class="encoded_by" id="encoded_by" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Encoded From</label>
                                <input type="text" name="encoded_from" class="encoded_from" id="encoded_from" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Datetime Encoded</label>
                                <input type="text" name="datetime_encoded" class="datetime_encoded" id="datetime_encoded" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Process Status</label>
                                <input type="text" name="process_status" class="process_status" id="process_status" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Voucher Type</label>
                                <input type="text" name="voucher_type" class="voucher_type" id="voucher_type" value="">
                            </div>
                            <input type="hidden" name="token" value="<?php echo $_SESSION['token']; ?>">
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <?php if ($_SESSION['acl'] != 888) : ?>
                            <button class="btn warning transparent" name="return_voucher" type="submit">RETURN</button>
                        <?php endif; ?>
                        <button class="btn secondary transparent" id="close_popup3" type="button">CANCEL</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <div class="overlay voucher-premium-overlay" id="overlay"></div>
    <div class="voucher-card voucher-card--table">
        <h2 class="voucher-card-title">Sent Summary</h2>
        <style>
            .voucher-card--table {
                position: relative;
                display: flex;
                flex-direction: column;
                flex: 1;
                min-height: 0;
            }

            .main.main--voucher-dashboard {
                height: calc(100dvh - 4rem);
                max-height: calc(100dvh - 4rem);
                overflow: hidden;
                box-sizing: border-box;
                display: flex;
                flex-direction: column;
                gap: 1.25rem;
            }

            .main--voucher-dashboard .voucher-card--table {
                flex: 1;
                min-height: 0;
            }

            .voucher-card--table .content-wrapper {
                flex: 1;
                min-height: 0;
                overflow: auto;
                max-height: none;
            }

            #my-Table .voucher-table-actions-cell {
                width: 1%;
                white-space: nowrap;
                vertical-align: middle;
                padding: 4px 6px !important;
                text-align: right;
            }

            .voucher-table-actions-group {
                display: inline-flex;
                flex-direction: row;
                flex-wrap: nowrap;
                align-items: center;
                justify-content: flex-end;
                gap: 4px;
            }

            #my-Table .voucher-table-actions-group .voucher-table-action-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 36px;
                min-width: 36px;
                height: 36px;
                min-height: 36px;
                padding: 0;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
                background: #ffffff;
                color: #64748b;
                box-shadow: none;
                font-size: 0;
                line-height: 1;
                cursor: pointer;
                transition: background 120ms ease, border-color 120ms ease, color 120ms ease;
            }

            #my-Table .voucher-table-actions-group .voucher-table-action-btn i {
                font-size: 18px;
                line-height: 1;
            }

            #my-Table .voucher-table-actions-group .voucher-table-action-btn span {
                display: none;
            }

            #my-Table .voucher-table-actions-group .voucher-table-action-btn:hover {
                background: #f1f5f9;
                border-color: #cbd5e1;
                color: #475569;
            }

            #my-Table .voucher-table-actions-group .voucher-table-action-btn:active {
                background: #e2e8f0;
            }

            .voucher-table-empty-hint {
                width: 100%;
                min-height: 220px;
                justify-content: center;
                align-items: center;
                font-weight: 500;
                color: rgb(107 114 128);
                text-transform: uppercase;
                font-size: 12px;
                letter-spacing: 0.04em;
            }

            .voucher-table-empty-hint p {
                margin: 0;
            }

            .voucher-pagination-footer {
                position: static;
                background: #fff;
                border-top: 1px solid rgba(229, 231, 235, 1);
                padding: 10px 0 0;
                margin-top: auto;
            }
        </style>
        <div class="content-wrapper">
            <table class="table content_table content_table--dashboard" id="my-Table">
                <thead>
                    <tr>
                        <th class="voucher-row-menu-cell" aria-label="Menu"></th>
                        <th>Processing No.</th>
                        <th>Payee Name</th>
                        <th>Amount</th>
                        <th>Remarks</th>
                        <th class="voucher-table-actions-cell">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    foreach ($sentRows as $row) {
                        $rowProcessingNo = isset($row['processing_no']) ? trim((string) $row['processing_no']) : '';
                        $rawProcessHistory = isset($row['process_history']) ? (string) $row['process_history'] : '';
                        $historyForModal = voucher_tracking_process_history_for_display(
                            $pdo,
                            $rowProcessingNo,
                            $rawProcessHistory,
                            $sentHistoryMap
                        );
                    ?>
                <tr>
                                <td class="voucher-row-menu-cell" data-label="">
                                    <div class="voucher-row-menu">
                                        <button type="button" class="voucher-row-menu-trigger" aria-label="Row actions" aria-haspopup="true" aria-expanded="false">
                                            <i class="ri-more-2-fill" aria-hidden="true"></i>
                                        </button>
                                        <div class="voucher-row-menu-dropdown" role="menu">
                                            <button class="btn tertiary voucher-row-menu-item" name="btn-view" type="button" role="menuitem">
                                                <i class="ri-eye-line" aria-hidden="true"></i>
                                                <span>View</span>
                                            </button>
                                            <a class="voucher-row-menu-link" href="voucher_status_report.php?q=<?php echo htmlspecialchars((string) $row['processing_no'], ENT_QUOTES, 'UTF-8'); ?>" role="menuitem">
                                                <i class="ri-history-line" aria-hidden="true"></i>
                                                <span>History</span>
                                            </a>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="processing_no"><?php echo $row['processing_no']; ?></td>
                                <td data-label="ors_no" class="hidden"><?php echo $row['ors_no']; ?></td>
                                <td data-label="dv_no" class="hidden"><?php echo $row['dv_no']; ?></td>
                                <td data-label="ada_check_no" class="hidden"><?php echo $row['ada_check_no']; ?></td>
                                <td data-label="payee"><?php echo $row['payee']; ?></td>
                                <td data-label="address" class="hidden status"><?php echo $row['address']; ?></td>
                                <td data-label="particulars" class="hidden"><?php echo $row['particulars']; ?></td>
                                <?php echo voucher_amount_stack_cell_html($row['amount'] ?? '', $row['charged_amount'] ?? ''); ?>
                                <td data-label="amount_original" class="hidden"><?php echo htmlspecialchars((string)$row['amount']); ?></td>
                                <td data-label="voucher_date" class="hidden"><?php echo $row['voucher_date']; ?></td>
                                <td data-label="voucher_type_display" class="hidden voucher-type-cell"><?php echo voucher_type_badge_html((string)($row['voucher_type'] ?? '')); ?></td>
                                <?php if (isset($row['charged_amount'])) : ?>
                                    <td data-label="charged_amount" class="hidden"><?php echo $row['charged_amount']; ?></td>
                                <?php else : ?>
                                    <td data-label="charged_amount" class="hidden"></td>
                                <?php endif; ?>
                                <td data-label="datetime_forwarded" class="hidden"><?php echo $row['datetime_forwarded']; ?></td>
                                <td data-label="office_from" class="hidden"><?php echo $row['office_from']; ?></td>
                                <td data-label="office_to" class="hidden"><?php echo $row['office_to']; ?></td>
                                <td data-label="sender_udc" class="hidden"><?php echo $row['sender_udc']; ?></td>
                                <td data-label="receiver_udc" class="hidden"><?php echo $row['receiver_udc']; ?></td>
                                <td data-label="encoded_by" class="hidden"><?php echo $row['encoded_by']; ?></td>
                                <td data-label="encoded_from" class="hidden"><?php echo $row['encoded_from']; ?></td>
                                <td data-label="datetime_encoded" class="hidden"><?php echo $row['datetime_encoded']; ?></td>
                                <td data-label="process_status" class="hidden"><?php echo $row['process_status']; ?></td>
                                <td data-label="remarks" class="hidden"><?php echo $row['remarks']; ?></td>
                                <td data-label="sender_remarks_raw" class="hidden"><?php echo htmlspecialchars((string) ($row['sender_remarks'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td data-label="sender_remarks" class="return-remarks-cell"><?php
                                    $sender_remarks_raw = isset($row['sender_remarks']) ? trim((string)$row['sender_remarks']) : '';
                                    $sender_latest = '';
                                    if ($sender_remarks_raw !== '' && strcasecmp($sender_remarks_raw, 'N/A') !== 0) {
                                        $pattern = '/(?:^|,\s*)([^,]+?):\s*(.*?)(?=(?:,\s*[^,]+?:\s)|$)/s';
                                        if (preg_match_all($pattern, $sender_remarks_raw, $m) && !empty($m[0])) {
                                            $idx = count($m[0]) - 1;
                                            $name = trim((string)$m[1][$idx]);
                                            $text = trim((string)$m[2][$idx]);
                                            $sender_latest = trim($name . ': ' . $text);
                                        } else {
                                            $sender_latest = $sender_remarks_raw;
                                        }
                                    }
                                    echo $sender_latest !== ''
                                        ? '<span class="remarks-badge" title="' . htmlspecialchars($sender_latest, ENT_QUOTES, 'UTF-8') . '"><span class="remarks-badge-text">' . htmlspecialchars($sender_latest, ENT_QUOTES, 'UTF-8') . '</span></span>'
                                        : '';
                                ?></td>
                                <td class="voucher-table-actions-cell" data-label="actions">
                                    <div class="voucher-table-actions-group">
                                        <button class="btn voucher-table-action-btn voucher-table-action-btn--return" name="btn-return" type="button" aria-label="Return" title="Return"><i class="ri-arrow-go-back-line" aria-hidden="true"></i><span>Return</span></button>
                                    </div>
                                </td>
                                <td data-label="tin_employee_no" class="hidden"><?php echo $row['tin_employee_no']; ?></td>
                                <td data-label="voucher_type" class="hidden"><?php echo $row['voucher_type']; ?></td>
                                <td data-label="process_history" class="hidden"><?php echo htmlspecialchars($rawProcessHistory, ENT_QUOTES, 'UTF-8'); ?></td>
                                <td data-label="process_history_display" class="hidden"><?php echo htmlspecialchars($historyForModal, ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php
                    }

            ?>
                </tbody>
            </table>
            <div class="no-display voucher-table-empty-hint" style="<?php echo $displayTotal < 1 ? 'display:flex;' : 'display:none;'; ?>">
                <p>NO DATA TO DISPLAY</p>
            </div>
        </div>
        <?php
        $startEntry = $displayTotal > 0 ? (($currentPage - 1) * $rowsPerPage) + 1 : 0;
        $endEntry = $displayTotal > 0 ? min($currentPage * $rowsPerPage, $displayTotal) : 0;
        ?>
        <div class="voucher-pagination-footer">
            <div class="pagination">
                <div class="pagination_container pagination_container--modern">
                    <div class="pagination_navigation pagination_navigation--modern">
                        <?php if ($displayTotal < 1) : ?>
                            <button class="pagination_btn_modern" type="button" disabled>Previous</button>
                            <div class="pagination_pages pagination_pages--modern"></div>
                            <button class="pagination_btn_modern" type="button" disabled>Next</button>
                        <?php elseif ($currentPage > 1): ?>
                            <a class="pagination_btn_modern" href="<?php echo htmlspecialchars($sentPageUrl($currentPage - 1), ENT_QUOTES, 'UTF-8'); ?>">Previous</a>
                        <?php else: ?>
                            <button class="pagination_btn_modern" type="button" disabled>Previous</button>
                        <?php endif; ?>

                        <?php if ($displayTotal >= 1) : ?>
                            <div class="pagination_pages pagination_pages--modern">
                                <?php
                                $pageRange = 5;
                                $startPage = max(1, $currentPage - (int)floor($pageRange / 2));
                                $endPage = min($totalPages, $startPage + $pageRange - 1);
                                if ($endPage - $startPage + 1 < $pageRange) {
                                    $startPage = max(1, $endPage - $pageRange + 1);
                                }

                                if ($totalPages <= 7) {
                                    for ($i = 1; $i <= $totalPages; $i++) {
                                        $active = ($i == $currentPage) ? ' active' : '';
                                        echo '<a class="pagination_page_num' . $active . '" href="' . htmlspecialchars($sentPageUrl($i), ENT_QUOTES, 'UTF-8') . '">' . $i . '</a>';
                                    }
                                } else {
                                    echo '<a class="pagination_page_num' . (1 == $currentPage ? ' active' : '') . '" href="' . htmlspecialchars($sentPageUrl(1), ENT_QUOTES, 'UTF-8') . '">1</a>';
                                    if ($startPage > 2) {
                                        echo '<span class="pagination_ellipsis">...</span>';
                                    }
                                    for ($i = max(2, $startPage); $i <= min($totalPages - 1, $endPage); $i++) {
                                        $active = ($i == $currentPage) ? ' active' : '';
                                        echo '<a class="pagination_page_num' . $active . '" href="' . htmlspecialchars($sentPageUrl($i), ENT_QUOTES, 'UTF-8') . '">' . $i . '</a>';
                                    }
                                    if ($endPage < $totalPages - 1) {
                                        echo '<span class="pagination_ellipsis">...</span>';
                                    }
                                    echo '<a class="pagination_page_num' . ($totalPages == $currentPage ? ' active' : '') . '" href="' . htmlspecialchars($sentPageUrl($totalPages), ENT_QUOTES, 'UTF-8') . '">' . $totalPages . '</a>';
                                }
                                ?>
                            </div>

                            <?php if ($currentPage < $totalPages): ?>
                                <a class="pagination_btn_modern" href="<?php echo htmlspecialchars($sentPageUrl($currentPage + 1), ENT_QUOTES, 'UTF-8'); ?>">Next</a>
                            <?php else: ?>
                                <button class="pagination_btn_modern" type="button" disabled>Next</button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <div class="pagination_info">
                        <?php echo $displayTotal < 1 ? 'NO DATA TO DISPLAY' : ($totalRows ? ('Showing ' . $endEntry . ' of ' . $totalRows . ' results') : 'NO DATA TO DISPLAY'); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/qr_scanner_search.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="<?= htmlspecialchars(voucher_table_filter_script_url(), ENT_QUOTES, 'UTF-8') ?>"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        var typeFilter = document.getElementById('filterInputType');
        var form = document.getElementById('sentFilterForm');
        var dropdown = document.getElementById('filterTypeDropdown');
        var trigger = document.getElementById('filterTypeTrigger');
        var menu = document.getElementById('filterTypeMenu');
        if (typeFilter && form && dropdown && trigger && menu) {
            function closeDropdown() {
                dropdown.classList.remove('is-open');
                trigger.setAttribute('aria-expanded', 'false');
            }

            trigger.addEventListener('click', function(e) {
                e.stopPropagation();
                var willOpen = !dropdown.classList.contains('is-open');
                if (willOpen) {
                    dropdown.classList.add('is-open');
                    trigger.setAttribute('aria-expanded', 'true');
                } else {
                    closeDropdown();
                }
            });

            menu.querySelectorAll('.filter-type-option').forEach(function(optionBtn) {
                optionBtn.addEventListener('click', function() {
                    var selectedValue = this.getAttribute('data-value') || 'all';
                    typeFilter.value = selectedValue;
                    trigger.textContent = this.textContent.trim();
                    menu.querySelectorAll('.filter-type-option').forEach(function(btn) {
                        btn.classList.remove('is-active');
                    });
                    this.classList.add('is-active');
                    closeDropdown();
                    form.querySelectorAll('select[disabled]').forEach(function(el) {
                        el.disabled = false;
                    });
                    form.submit();
                });
            });

            document.addEventListener('click', function(e) {
                if (!dropdown.contains(e.target)) {
                    closeDropdown();
                }
            });

            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    closeDropdown();
                }
            });
        }

        if (typeof bindVoucherTableSequentialFilters === 'function') {
            bindVoucherTableSequentialFilters({
                onChange: function() {
                    if (form) {
                        form.querySelectorAll('select[disabled]').forEach(function(el) {
                            el.disabled = false;
                        });
                        form.submit();
                    }
                }
            });
        }

        var inp = document.getElementById('filterInput');
        if (!inp) return;
        var initial = String(inp.value || '');
        function applyFilterSearch() {
            var v = String(inp.value || '');
            if (v === initial) return;
            var u = new URL(window.location.href);
            u.searchParams.set('page', '1');
            u.searchParams.set('rowsPerPage', '50');
            if (v === '') {
                u.searchParams.delete('q');
            } else {
                u.searchParams.set('q', v);
            }
            window.location.href = u.toString();
        }
        inp.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                applyFilterSearch();
            }
        });
        if (typeof bindQrScannerSearch === 'function') {
            bindQrScannerSearch({
                inputId: 'filterInput',
                onSubmit: function(value) {
                    inp.value = value;
                    initial = '';
                    applyFilterSearch();
                }
            });
        }
    })();
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        var table = document.getElementById('my-Table');
        if (!table) return;

        var contentWrapper = table.closest('.content-wrapper');

        function getMenuDropdown(menu) {
            return menu._portedDropdown || menu.querySelector('.voucher-row-menu-dropdown');
        }

        function resetRowMenuDropdown(menu) {
            var dropdown = getMenuDropdown(menu);
            if (!dropdown) return;

            dropdown.classList.remove('is-open');
            dropdown.style.top = '';
            dropdown.style.left = '';
            dropdown.style.width = '';
            dropdown.style.minWidth = '';
            dropdown.style.maxWidth = '';

            if (menu._portedDropdown) {
                menu.appendChild(dropdown);
                menu._portedDropdown = null;
            }

            dropdown._ownerRow = null;
        }

        function positionRowMenuDropdown(menu) {
            var dropdown = getMenuDropdown(menu);
            var trigger = menu.querySelector('.voucher-row-menu-trigger');
            if (!dropdown || !trigger) return;

            if (!menu._portedDropdown) {
                menu._portedDropdown = dropdown;
                dropdown._ownerRow = menu.closest('tr');
                document.body.appendChild(dropdown);
            }

            dropdown.classList.add('is-open');

            var rect = trigger.getBoundingClientRect();
            var dropdownWidth = dropdown.offsetWidth || 128;
            var centeredLeft = rect.left + (rect.width / 2) - (dropdownWidth / 2);
            dropdown.style.left = Math.max(8, Math.min(centeredLeft, window.innerWidth - dropdownWidth - 8)) + 'px';
            dropdown.style.top = (rect.bottom + 4) + 'px';

            var dropdownRect = dropdown.getBoundingClientRect();
            if (dropdownRect.bottom > window.innerHeight - 8) {
                dropdown.style.top = Math.max(8, rect.top - dropdownRect.height - 4) + 'px';
            }
            dropdownWidth = dropdownRect.width || dropdownWidth;
            centeredLeft = rect.left + (rect.width / 2) - (dropdownWidth / 2);
            dropdown.style.left = Math.max(8, Math.min(centeredLeft, window.innerWidth - dropdownWidth - 8)) + 'px';
        }

        function syncOpenRowMenu() {
            var openMenu = table.querySelector('.voucher-row-menu.is-open');
            if (openMenu) {
                positionRowMenuDropdown(openMenu);
            }
        }

        function closeAllRowMenus(exceptMenu) {
            table.querySelectorAll('.voucher-row-menu.is-open').forEach(function(menu) {
                if (exceptMenu && menu === exceptMenu) {
                    return;
                }
                menu.classList.remove('is-open');
                resetRowMenuDropdown(menu);
                var trigger = menu.querySelector('.voucher-row-menu-trigger');
                if (trigger) {
                    trigger.setAttribute('aria-expanded', 'false');
                }
            });
        }

        table.addEventListener('click', function(e) {
            var trigger = e.target.closest('.voucher-row-menu-trigger');
            if (trigger) {
                e.preventDefault();
                e.stopPropagation();
                var menu = trigger.closest('.voucher-row-menu');
                if (!menu) return;
                var willOpen = !menu.classList.contains('is-open');
                closeAllRowMenus(willOpen ? menu : null);
                menu.classList.toggle('is-open', willOpen);
                trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                if (willOpen) {
                    positionRowMenuDropdown(menu);
                } else {
                    resetRowMenuDropdown(menu);
                }
                return;
            }

            if (e.target.closest('[name="btn-view"]') || e.target.closest('.voucher-row-menu-link')) {
                closeAllRowMenus();
            }
        });

        document.addEventListener('click', function(e) {
            if (!e.target.closest('.voucher-row-menu') && !e.target.closest('.voucher-row-menu-dropdown')) {
                closeAllRowMenus();
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeAllRowMenus();
            }
        });

        if (contentWrapper) {
            contentWrapper.addEventListener('scroll', syncOpenRowMenu, { passive: true });
        }

        window.addEventListener('resize', syncOpenRowMenu);
    })();
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        var main = document.getElementById('main');
        var tableCard = document.querySelector('.voucher-card--table');
        var tableWrapper = tableCard ? tableCard.querySelector('.content-wrapper') : null;
        if (!main || !tableCard || !tableWrapper) return;

        var layoutTimer = null;

        function fitTableViewport() {
            var wrapperTop = tableWrapper.getBoundingClientRect().top;
            var pagination = tableCard.querySelector('.voucher-pagination-footer');
            var paginationHeight = pagination ? pagination.offsetHeight : 0;
            var available = window.innerHeight - wrapperTop - paginationHeight - 20;
            tableWrapper.style.maxHeight = Math.max(160, available) + 'px';
        }

        function scheduleLayoutSync() {
            if (layoutTimer) {
                clearTimeout(layoutTimer);
            }
            layoutTimer = setTimeout(fitTableViewport, 80);
        }

        window.addEventListener('resize', scheduleLayoutSync);
        window.addEventListener('load', scheduleLayoutSync);

        if (window.ResizeObserver) {
            var layoutObserver = new ResizeObserver(scheduleLayoutSync);
            layoutObserver.observe(main);
            layoutObserver.observe(tableCard);
        }

        scheduleLayoutSync();
    })();
</script>
<?php if ($invalidSearch): ?>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    document.addEventListener('DOMContentLoaded', function() {
        if (typeof showNotify === 'function') {
            showNotify('Invalid search: remove special characters or shorten your query.', 'warning', 2600);
        }
    });
</script>
<?php elseif (trim($rawQ) !== '' && $q !== '' && $displayTotal < 1): ?>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    document.addEventListener('DOMContentLoaded', function() {
        if (typeof showNotify === 'function') {
            showNotify('No matching sent vouchers for your search.', 'warning', 2200);
        }
    });
</script>
<?php endif; ?>

<!-- History / Remarks Modal -->
<div class="popup-form voucher-premium-modal voucher-history-modal" id="historyModal" style="display:none;">
    <div class="popupForm-box__container">
        <div class="popupForm-header__container">
            <p>History &amp; Remarks</p>
            <i class="ri-close-fill close-icon" id="close_history_modal"></i>
        </div>
        <div class="f-container">
            <div class="box-body__container">
                <div class="hist-topbar">
                    <div class="hist-pill">
                        <label>Processing No.</label>
                        <input type="text" id="hist_processing_no" class="form-custom-input" readonly>
                    </div>
                </div>

                <div class="hist-grid">
                    <div class="hist-card">
                        <p class="hist-card-title">Sender remarks (latest)</p>
                        <div id="hist_sender_remarks" class="hist-content"></div>
                    </div>
                    <div class="hist-card">
                        <p class="hist-card-title">All remarks (combined)</p>
                        <div id="hist_combined_remarks" class="hist-content"></div>
                    </div>
                    <div class="hist-card hist-card--full">
                        <p class="hist-card-title">Process history</p>
                        <div id="hist_process_history" class="hist-content hist-content--tall"></div>
                    </div>
                </div>
            </div>

            <div class="popupForm-footer__container">
                <div class="footer-button__container">
                    <button class="btn secondary transparent" id="close_history_modal_btn" type="button">Close</button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="overlay voucher-premium-overlay" id="historyOverlay" style="display:none;"></div>
<!--=============== MAIN.JS ===============!-->
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/main.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/amount_helper.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/voucher.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/voucher_process_history_display.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/popscript.js"></script>
<?php
$voucherActionConfirmJsPath = __DIR__ . '/../../protected/js/voucher_action_confirm.js';
$voucherActionConfirmJsVer = is_file($voucherActionConfirmJsPath) ? (int) filemtime($voucherActionConfirmJsPath) : time();
?>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/voucher_action_confirm.js?v=<?= $voucherActionConfirmJsVer ?>"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    function escapeHtml(s) {
        if (s == null) return '';
        var div = document.createElement('div');
        div.textContent = s;
        return div.innerHTML;
    }

    function renderProcessHistory(raw) {
        if (!raw || !String(raw).trim()) return '';
        // The DB may store newlines as literal "\n" (backslash + n), so normalize first.
        var normalized = String(raw)
            .replace(/\u00A0/g, ' ')
            .replace(/\r\n/g, '\n')
            .replace(/\r/g, '\n')
            .replace(/\\n/g, '\n')
            .trim();

        var lines = normalized
            .split(/\n+/)
            .map(function(l) {
                return String(l).trim();
            })
            .filter(function(l) {
                return l !== '';
            });
        if (lines.length === 0) return '';
        function simplifyActionLabel(actionText) {
            var txt = String(actionText || '').trim();
            var byMatch = txt.match(/^(.+?)\s+by\b\s*:?\s*.*$/i);
            if (byMatch && byMatch[1]) {
                return byMatch[1].trim();
            }
            return txt;
        }

        var parts, user, action, section, office, html = '<ul class="hist-process-list">';
        for (var i = 0; i < lines.length; i++) {
            if (lines[i].indexOf('|') !== -1) {
                parts = lines[i].split(/\s*\|\s*/);
                user = (parts[0] || '').trim();
                action = simplifyActionLabel((parts[1] || '').trim());
                section = (parts[2] || '').trim();
                office = (parts.slice(3).join(' | ')).trim();
            } else {
                parts = lines[i].split(/\s*:\s*/);
                user = (parts[0] || '').trim();
                if (parts.length >= 3) {
                    action = simplifyActionLabel((parts[1] || '').trim());
                    section = (parts.slice(2).join(' : ')).trim();
                } else {
                    action = '';
                    section = (parts[1] || '').trim();
                }
                office = '';
            }
            html += '<li class="hist-process-item">';
            html += '<span class="hist-process-item__part hist-process-item__part--user"><i class="ri-user-line"></i><span>' + escapeHtml(user) + '</span></span>';
            if (action) {
                html += '<span class="hist-process-sep">·</span>';
                html += '<span class="hist-process-item__part hist-process-item__part--action"><i class="ri-check-double-line"></i><span>' + escapeHtml(action) + '</span></span>';
            }
            html += '<span class="hist-process-sep">·</span>';
            html += '<span class="hist-process-item__part hist-process-item__part--section"><i class="ri-building-4-line"></i><span>' + escapeHtml(section) + '</span></span>';
            if (office) {
                html += '<span class="hist-process-sep">·</span>';
                html += '<span class="hist-process-item__part hist-process-item__part--section"><i class="ri-community-line"></i><span>' + escapeHtml(office) + '</span></span>';
            }
            html += '</li>';
        }
        html += '</ul>';
        return html;
    }

    function populateSentRowForm(row) {
        var processing_no = row.querySelector('[data-label="processing_no"]').textContent;
        var ors_no = row.querySelector('[data-label="ors_no"]').textContent;
        var dv_no = row.querySelector('[data-label="dv_no"]').textContent;
        var ada_check_no = row.querySelector('[data-label="ada_check_no"]').textContent;
        var payee = row.querySelector('[data-label="payee"]').textContent;
        var address = row.querySelector('[data-label="address"]').textContent;
        var particulars = row.querySelector('[data-label="particulars"]').textContent;
        var amountOriginalCell = row.querySelector('[data-label="amount_original"]');
        var amountTd = row.querySelector('[data-label="amount"]');
        var amountOriginal = normalizeAmountInput(amountOriginalCell ? amountOriginalCell.textContent : (amountTd ? (amountTd.getAttribute('data-amount') || amountTd.textContent) : ''));
        var voucher_date = row.querySelector('[data-label="voucher_date"]').textContent;
        var office_to = row.querySelector('[data-label="office_to"]').textContent;
        var office_from = row.querySelector('[data-label="office_from"]').textContent;
        var sender_udc = row.querySelector('[data-label="sender_udc"]').textContent;
        var receiver_udc = row.querySelector('[data-label="receiver_udc"]').textContent;
        var encoded_by = row.querySelector('[data-label="encoded_by"]').textContent;
        var encoded_from = row.querySelector('[data-label="encoded_from"]').textContent;
        var datetime_encoded = row.querySelector('[data-label="datetime_encoded"]').textContent;
        var process_status = row.querySelector('[data-label="process_status"]').textContent;
        var remarks = row.querySelector('[data-label="remarks"]').textContent;
        var senderRemarksCell = row.querySelector('[data-label="sender_remarks_raw"]') || row.querySelector('[data-label="sender_remarks"]');
        var sender_remarks = senderRemarksCell ? senderRemarksCell.textContent : '';
        var tin_employee_no = row.querySelector('[data-label="tin_employee_no"]').textContent;
        var voucher_type = row.querySelector('[data-label="voucher_type"]').textContent;
        var charged_amount_cell = row.querySelector('[data-label="charged_amount"]');
        var charged_amount = normalizeAmountInput(charged_amount_cell ? charged_amount_cell.textContent : '');

        var amount = hasDistinctNetAmount(amountOriginal, charged_amount) ? charged_amount : amountOriginal;
        var convertedBack = normalizeAmountInput(String(amount));

        document.querySelector('.processing_no').value = processing_no;
        document.querySelector('.ors_no').value = ors_no;
        document.querySelector('.dv_no').value = dv_no;
        document.querySelector('.ada_check_no').value = ada_check_no;
        document.querySelector('.payee').value = payee;
        document.querySelector('.address').value = address;
        document.querySelector('.particulars').value = particulars;
        document.querySelector('.amount').value = convertedBack;
        setAmountDisplayValue(document.querySelector('.string_amount'), amount);
        document.querySelector('.voucher_date').value = voucher_date;
        document.querySelector('.office_from').value = office_from;
        document.querySelector('.office_to').value = office_to;
        document.querySelector('.sender_udc').value = sender_udc;
        document.querySelector('.receiver_udc').value = receiver_udc;
        document.querySelector('.encoded_by').value = encoded_by;
        document.querySelector('.encoded_from').value = encoded_from;
        document.querySelector('.datetime_encoded').value = datetime_encoded;
        document.querySelector('.process_status').value = process_status;
        document.querySelector('.sender_remarks').value = sender_remarks;
        document.querySelector('.combined_remarks').value = remarks;
        document.querySelector('.tin_employee_no').value = tin_employee_no;
        document.querySelector('.voucher_type').value = voucher_type;

        var amountPrimaryBlock = document.querySelector('.amount_primary_block');
        var originalContainer = document.querySelector('.original_charged_container');
        var chargedContainer = document.querySelector('.charged_amount_container');
        var stringAmountInput = document.querySelector('.string_amount');
        var originalStringInput = document.getElementById('original_string_amount');
        var chargedStringInput = document.getElementById('charged_string_amount');
        var hasCharged = hasDistinctNetAmount(amountOriginal, charged_amount);

        if (originalContainer) originalContainer.style.display = 'none';
        if (chargedContainer) chargedContainer.style.display = 'none';

        if (hasCharged) {
            if (amountPrimaryBlock) amountPrimaryBlock.style.display = 'none';
            if (stringAmountInput) stringAmountInput.removeAttribute('required');
            if (chargedContainer) chargedContainer.style.display = 'flex';
            if (chargedStringInput) setAmountDisplayValue(chargedStringInput, charged_amount);
            if (originalStringInput) originalStringInput.value = '';
        } else {
            if (amountPrimaryBlock) amountPrimaryBlock.style.display = '';
            if (stringAmountInput) stringAmountInput.setAttribute('required', 'required');
            if (chargedContainer) chargedContainer.style.display = 'none';
            if (originalStringInput) originalStringInput.value = '';
            if (chargedStringInput) chargedStringInput.value = '';
        }
    }

    function openSentPopup() {
        if (typeof openPopup === 'function') {
            openPopup();
            return;
        }
        document.getElementById('popupForm').style.display = 'block';
        document.getElementById('overlay').style.display = 'block';
    }

    // Get all buttons with class 'btn-forward'
    var buttons = document.querySelectorAll('.btn');

    // Loop through each button and attach click event listener
    buttons.forEach(function(button) {
        button.addEventListener('click', function() {
            // Get the row associated with the clicked button
            var row = this.closest('tr');
            if (!row) {
                var portaledDropdown = this.closest('.voucher-row-menu-dropdown');
                if (portaledDropdown && portaledDropdown._ownerRow) {
                    row = portaledDropdown._ownerRow;
                }
            }
            if (!row) return;

            var name = this.getAttribute('name') || '';
            if (name !== 'btn-view' && name !== 'btn-return') {
                return;
            }

            populateSentRowForm(row);

            if (name === 'btn-view') {
                setVoucherPortalViewMode(true, { manageReturnSubmit: true });
                document.getElementById('form_title').textContent = 'View Voucher';
                openSentPopup();
                return;
            }

            setVoucherPortalViewMode(false, { manageReturnSubmit: true });
            document.getElementById('form_title').textContent = 'Return Voucher';
            openSentPopup();

        });
    });

    (function() {
        var form = document.getElementById('myIncomingForm');
        if (!form) return;
        var loggedUser = <?php echo json_encode((string) ($_SESSION['logged_user_emp_name'] ?? ''), JSON_UNESCAPED_UNICODE); ?>;
        var loggedSection = <?php echo json_encode((string) ($_SESSION['logged_user_section'] ?? ''), JSON_UNESCAPED_UNICODE); ?>;
        var sentReturnConfirmed = false;
        form.addEventListener('submit', function(e) {
            var submitter = e.submitter || document.activeElement;
            var actionName = submitter && submitter.getAttribute ? (submitter.getAttribute('name') || '') : '';
            if (actionName !== 'return_voucher') return;
            if (sentReturnConfirmed) return;
            e.preventDefault();
            var processingNo = String((document.getElementById('processing_no') || {}).value || '').trim();
            if (typeof showVoucherActionConfirm !== 'function') {
                if (typeof showNotify === 'function') {
                    showNotify('Unable to confirm this action. Please refresh the page.', 'error', 3000);
                }
                return;
            }
            showVoucherActionConfirm({
                title: 'Confirm Return',
                lead: 'Return this voucher from Sent.',
                processingNo: processingNo,
                user: loggedUser,
                unit: loggedSection,
                confirmLabel: 'Return',
                onConfirm: function() {
                    sentReturnConfirmed = true;
                    var returnBtn = form.querySelector('button[name="return_voucher"]');
                    if (returnBtn) {
                        returnBtn.click();
                    } else {
                        form.submit();
                    }
                }
            });
        });
    })();
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        const modal = document.getElementById('historyModal');
        const overlay = document.getElementById('historyOverlay');
        const closeX = document.getElementById('close_history_modal');
        const closeBtn = document.getElementById('close_history_modal_btn');

        function close() {
            if (modal) modal.style.display = 'none';
            if (overlay) overlay.style.display = 'none';
        }

        if (closeX) closeX.addEventListener('click', close);
        if (closeBtn) closeBtn.addEventListener('click', close);
        if (overlay) overlay.addEventListener('click', close);
    })();
</script>
</body>

</html>