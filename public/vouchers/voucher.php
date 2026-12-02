<?php
include('../includes/header.php');
require_once __DIR__ . '/../../protected/core/components/helpers/audit_helper.inc.php';
AuditHelper::logPageView('Vouchers');
include('../../protected/handler/voucher_forward_module/voucher_forward_errhandler.inc.php');
include('../../protected/handler/voucher_module/voucher_errhandler.inc.php');
include('../../protected/handler/voucher_return_module/voucher_return_errhandler.inc.php');
include('../../protected/core/components/notifications/err_handler_custom_alert.php');
require_once __DIR__ . '/../../protected/core/components/notifications/custom_alert.php';
require_once __DIR__ . '/../../protected/core/components/notifications/notification.inc.php';
require_once __DIR__ . '/checklist_config.php';
require_once __DIR__ . '/../../protected/core/components/helpers/utilities_voucher_type_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/voucher_tracking_helper.inc.php';

include 'db_voucher.php';
check_voucher_errors();
check_voucher_forward_errors();
check_voucher_return_errors();

// Centralized voucher types for checklists and dropdowns (from checklist_config + scanned templates)
$voucher_types_for_select = checklist_types_with_labels();
utilities_voucher_type_ensure_schema($pdo);
$voucher_type_client = utilities_voucher_type_client_payload($pdo);

// Ensure logged user name is available
if (empty($_SESSION['logged_user_emp_name']) && !empty($_SESSION['logged_user_emp_id'])) {
    require_once __DIR__ . '/../../protected/dbconnection.inc.php';
    $user_query = "SELECT emp_fn, emp_mi, emp_ln FROM user_group WHERE emp_id = :emp_id LIMIT 1";
    $user_stmt = $pdo->prepare($user_query);
    $user_stmt->bindParam(":emp_id", $_SESSION['logged_user_emp_id']);
    $user_stmt->execute();
    $user_result = $user_stmt->fetch(PDO::FETCH_ASSOC);
    if ($user_result) {
        $formattedName = trim($user_result['emp_fn'] . ' ' . ($user_result['emp_mi'] ?? '') . ' ' . $user_result['emp_ln']);
        $_SESSION['logged_user_emp_name'] = preg_replace('/\s+/', ' ', $formattedName);
    }
}

// Store logged user name for JavaScript
$logged_user_name = htmlspecialchars($_SESSION['logged_user_emp_name'] ?? '', ENT_QUOTES, 'UTF-8');
$logged_user_designations = $dv_logged_user_designations ?? voucher_logged_user_designations();
$logged_user_can_unlock_payee = (bool) ($dv_can_unlock_payee ?? voucher_user_can_unlock_payee($logged_user_designations));

require_once __DIR__ . '/../../protected/core/components/helpers/utilities_office_helper.inc.php';
utilities_office_ensure_schema($pdo);
$logged_user_office_for_encode = trim((string) ($_SESSION['logged_user_office'] ?? ''));
$encoder_forwards_to_icu = $logged_user_office_for_encode !== ''
    && voucher_forward_encoder_default_target($pdo, $logged_user_office_for_encode) === 'ICU';

function session_contains_phrase($phrase)
{
    foreach ($_SESSION as $key => $value) {
        // Use stripos for case-insensitive search
        if (stripos($value, $phrase) !== false) {
            return true;
        }
    }
    return false;
}
?>
<!--=============== MAIN ===============!-->
<div class="main main--voucher-dashboard" id="main">
    <header class="voucher-dashboard-header">
        <h1 class="voucher-dashboard-title">Vouchers</h1>
        <div class="btn warning btn-flex btn-nowrap popupForm-add btn-pad voucher-dashboard-btn-primary" id="voucher-dashboard-new-btn">
            <img src="../assets/icons/add-icon.png" alt="">
            <a id="openPopup">New Voucher</a>
        </div>
    </header>
    <style>
        #voucherFilterForm {
            display: flex;
            align-items: center;
            flex-wrap: nowrap !important;
            width: 100%;
            gap: 10px;
        }

        #voucherFilterForm .filter-chips {
            flex: 0 0 auto;
            flex-wrap: nowrap !important;
        }

        #voucherFilterForm .filter-search {
            flex: 1 1 auto;
            min-width: 0 !important;
        }

        /* Row burger menu */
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
                <form method="GET" action="" id="voucherFilterForm" class="filter-toolbar-form" data-prevent-submit>
                    <div class="filter-chips" aria-label="Voucher filter tools">
                        <a class="filter-icon-btn" href="voucher.php" aria-label="Home">
                        </a>
                        <button type="button" class="filter-icon-btn" aria-label="Copy">
                        </button>
                    </div>
                    <div class="filter-search">
                        <input type="text" id="filterInput" placeholder="search" autocomplete="off">
                    </div>
                </form>
            </div>
        </div>
    </div>
    <div class="popup-form voucher-premium-modal popup-form--compact" id="popupForm2">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p>New Voucher</p>
                <i class="ri-close-fill close-icon" id="close_popup"></i>
            </div>
            <form action="../../protected/handler/voucher_module/voucher_handler.php" class="f-container" method="post">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Payee</label>
                                <input class="form-custom-input" type="text" name="payee" id="payee_name" value="" data-default="<?php echo $logged_user_name; ?>" placeholder="Payee" required>
                            </div>
                            <div class="label-input__container">
                                <label for="">TIN/Employee No.</label>
                                <input class="form-custom-input" type="text" name="tin_employee_no" id="tin_employee_no" value="" placeholder="TIN/Employee No. (No Dash)">
                            </div>
                            <div class="label-input__container">
                                <label for="address">Address</label>
                                <input class="form-custom-input" type="text" name="address" id="address" value="" placeholder="Address">
                                <span id="address-error" style="color: red; display: none;">Please enter a valid address.</span>
                            </div>

                            <script <?php echo vtrams_csp_nonce_attr(); ?>>
                                document.getElementById('address').addEventListener('input', function() {
                                    const addressInput = document.getElementById('address');
                                    const addressError = document.getElementById('address-error');

                                    // Regex for a basic address format (street number, street name, and optional city)
                                    const addressRegex = /^[0-9]+\s[a-zA-Z0-9\s,.'-]+$|^[a-zA-Z\s,.]+(?:\s[a-zA-Z\s,.]+)*$/;

                                    // Check if the input matches the regex
                                    if (addressRegex.test(addressInput.value)) {
                                        addressError.style.display = 'none'; // Hide error message
                                    } else {
                                        addressError.style.display = 'inline'; // Show error message
                                    }
                                });
                            </script>

                            <div class="label-input__container">
                                <label for="">Voucher Date</label>
                                <input class="form-custom-input" type="date" name="voucher_date" id="voucher_date" value="" required>
                                <script <?php echo vtrams_csp_nonce_attr(); ?>>
                                    const today = new Date().toISOString().split('T')[0]
                                    document.getElementById('voucher_date').value = today;
                                </script>
                            </div>
                        </div>
                    </div>
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Type</label>
                                <select name="voucher_type" id="type-select" class="form-custom-input" required>
                                    <option value="" disabled selected>Please Select:</option>
                                    <?php foreach ($voucher_types_for_select as $type_value => $type_label): ?>
                                        <option value="<?= htmlspecialchars($type_value, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($type_label, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <!-- Month Year input for Travel Expenses -->
                            <div class="label-input__container" id="month-year-container" style="display: none;">
                                <label for="">Month Year</label>
                                <input class="form-custom-input" type="month" name="month_year" id="month-year" value="" placeholder="Month Year">
                            </div>
                            <!-- eNGP inputs -->
                            <div class="label-input__container" id="engp-quarter-container" style="display: none;">
                                <label for="">Quarter</label>
                                <select class="form-custom-input" name="engp_quarter" id="engp-quarter">
                                    <option value="" disabled selected>Please Select:</option>
                                    <option value="1st">1st</option>
                                    <option value="2nd">2nd</option>
                                    <option value="3rd">3rd</option>
                                    <option value="4th">4th</option>
                                </select>
                            </div>
                            <div class="label-input__container" id="engp-year-container" style="display: none;">
                                <label for="">Year</label>
                                <input class="form-custom-input" type="number" name="engp_year" id="engp-year" value="" placeholder="Year" min="2000" max="2100">
                            </div>
                            <div class="label-input__container" id="engp-area-container" style="display: none;">
                                <label for="">Area (hectares)</label>
                                <input class="form-custom-input" type="text" name="engp_area" id="engp-area" value="" placeholder="Area in hectares">
                            </div>
                            <div class="label-input__container" id="engp-commodity-container" style="display: none;">
                                <label for="">Commodity</label>
                                <input class="form-custom-input" type="text" name="engp_commodity" id="engp-commodity" value="" placeholder="Commodity">
                            </div>
                            <div class="label-input__container" id="engp-location-container" style="display: none;">
                                <label for="">Location</label>
                                <input class="form-custom-input" type="text" name="engp_location" id="engp-location" value="" placeholder="Location">
                            </div>
                            <div class="label-input__container">
                                <label for="">Particulars</label>
                                <textarea name="particulars" id="particulars" cols="30" rows="10" class="multi-line-input form-custom-multi-input" placeholder="Particulars ...." required></textarea>
                                <span id="particulars-error" style="color: red; display: none;">Please edit the particulars before submitting.</span>
                            </div>
                            <script <?php echo vtrams_csp_nonce_attr(); ?>>
                                const voucherTypeClient = <?= json_encode($voucher_type_client, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) ?>;
                                window.voucherTypeClient = voucherTypeClient;
                                const particularsMap = voucherTypeClient.particularsMap || {};
                                const voucherTypeSettingsMap = voucherTypeClient.settingsMap || {};
                                const voucherTypeValues = <?= json_encode(array_keys($voucher_types_for_select)) ?>;
                                const defaultParticularsGeneric = voucherTypeClient.defaultParticulars || "For payment as per supporting documents hereto attached in the total amount of ......";
                                const selectEl = document.getElementById("type-select");
                                const particularsEl = document.getElementById("particulars");
                                const errorEl = document.getElementById("particulars-error");
                                const monthYearContainer = document.getElementById("month-year-container");
                                const monthYearInput = document.getElementById("month-year");

                                // eNGP input elements
                                const engpQuarterContainer = document.getElementById("engp-quarter-container");
                                const engpQuarterInput = document.getElementById("engp-quarter");
                                const engpYearContainer = document.getElementById("engp-year-container");
                                const engpYearInput = document.getElementById("engp-year");
                                const engpAreaContainer = document.getElementById("engp-area-container");
                                const engpAreaInput = document.getElementById("engp-area");
                                const engpCommodityContainer = document.getElementById("engp-commodity-container");
                                const engpCommodityInput = document.getElementById("engp-commodity");
                                const engpLocationContainer = document.getElementById("engp-location-container");
                                const engpLocationInput = document.getElementById("engp-location");

                                let defaultParticulars = "";
                                let selectedValue = "";

                                // Function to format month-year value (e.g., "2026-01" to "January 2026")
                                function formatMonthYear(monthYearValue) {
                                    if (!monthYearValue) return "";
                                    const [year, month] = monthYearValue.split("-");
                                    const monthNames = ["January", "February", "March", "April", "May", "June",
                                        "July", "August", "September", "October", "November", "December"
                                    ];
                                    const monthIndex = parseInt(month) - 1;
                                    return monthNames[monthIndex] + " " + year;
                                }

                                // Function to update particulars with month-year value for TEV
                                function updateParticularsWithMonthYear() {
                                    if (selectedValue === "TEV" && monthYearInput.value) {
                                        const formattedMonthYear = formatMonthYear(monthYearInput.value);
                                        const updatedParticulars = defaultParticulars.replace("<MONTH YEAR>", formattedMonthYear);
                                        particularsEl.value = updatedParticulars;
                                    } else if (selectedValue === "TEV") {
                                        // If month-year is cleared, restore default with placeholder
                                        particularsEl.value = defaultParticulars;
                                    }
                                }

                                // Function to update particulars with eNGP values
                                function updateParticularsWithENGP() {
                                    if (selectedValue === "eNGP") {
                                        let updatedParticulars = defaultParticulars;

                                        // Replace all placeholders with actual values or keep placeholders if empty
                                        if (engpQuarterInput.value) {
                                            updatedParticulars = updatedParticulars.replace("<QUARTER>", engpQuarterInput.value);
                                        }

                                        if (engpYearInput.value) {
                                            updatedParticulars = updatedParticulars.replace(/<YEAR>/g, engpYearInput.value);
                                        }

                                        if (engpAreaInput.value) {
                                            updatedParticulars = updatedParticulars.replace("<AREA>", engpAreaInput.value);
                                        }

                                        if (engpCommodityInput.value) {
                                            updatedParticulars = updatedParticulars.replace("<COMMODITY>", engpCommodityInput.value);
                                        }

                                        if (engpLocationInput.value) {
                                            updatedParticulars = updatedParticulars.replace("<LOCATION>", engpLocationInput.value);
                                        }

                                        particularsEl.value = updatedParticulars;
                                    }
                                }

                                selectEl.addEventListener("change", function() {
                                    selectedValue = this.value;
                                    defaultParticulars = particularsMap[selectedValue] || defaultParticularsGeneric;

                                    // Hide all dynamic input containers first
                                    monthYearContainer.style.display = "none";
                                    engpQuarterContainer.style.display = "none";
                                    engpYearContainer.style.display = "none";
                                    engpAreaContainer.style.display = "none";
                                    engpCommodityContainer.style.display = "none";
                                    engpLocationContainer.style.display = "none";

                                    // Clear all dynamic inputs
                                    monthYearInput.value = "";
                                    engpQuarterInput.value = "";
                                    engpYearInput.value = "";
                                    engpAreaInput.value = "";
                                    engpCommodityInput.value = "";
                                    engpLocationInput.value = "";

                                    // Show/hide inputs based on selection
                                    if (selectedValue === "TEV") {
                                        monthYearContainer.style.display = "block";
                                        // Auto-populate with current month-year
                                        const today = new Date();
                                        const year = today.getFullYear();
                                        const month = String(today.getMonth() + 1).padStart(2, '0');
                                        monthYearInput.value = `${year}-${month}`;
                                        // Update particulars with month-year value
                                        updateParticularsWithMonthYear();
                                    } else if (selectedValue === "eNGP") {
                                        // Show all eNGP inputs
                                        engpQuarterContainer.style.display = "block";
                                        engpYearContainer.style.display = "block";
                                        engpAreaContainer.style.display = "block";
                                        engpCommodityContainer.style.display = "block";
                                        engpLocationContainer.style.display = "block";

                                        // Auto-populate Year with current year
                                        engpYearInput.value = new Date().getFullYear();

                                        // Update particulars with eNGP values
                                        updateParticularsWithENGP();
                                    } else {
                                        // For other types (Procurement of Supplies), just show default particulars
                                        particularsEl.value = defaultParticulars;
                                    }
                                    errorEl.style.display = "none"; // hide error when new value is selected
                                });

                                // Update particulars when month-year input changes
                                monthYearInput.addEventListener("change", function() {
                                    updateParticularsWithMonthYear();
                                });

                                // Update particulars when eNGP inputs change
                                engpQuarterInput.addEventListener("change", function() {
                                    updateParticularsWithENGP();
                                });

                                engpYearInput.addEventListener("input", function() {
                                    updateParticularsWithENGP();
                                });

                                engpAreaInput.addEventListener("input", function() {
                                    updateParticularsWithENGP();
                                });

                                engpCommodityInput.addEventListener("input", function() {
                                    updateParticularsWithENGP();
                                });

                                engpLocationInput.addEventListener("input", function() {
                                    updateParticularsWithENGP();
                                });

                                const typesNoParticularsEditRequired = voucherTypeValues.filter(function(typeKey) {
                                    const cfg = voucherTypeSettingsMap[typeKey];
                                    return cfg && cfg.requireParticularsEdit === false;
                                });
                                document.getElementById("popupForm2").addEventListener("submit", function(e) {
                                    if (particularsEl.value === defaultParticulars && !typesNoParticularsEditRequired.includes(selectedValue)) {
                                        e.preventDefault(); // prevent form submission
                                        errorEl.style.display = "inline"; // show error
                                        particularsEl.focus();
                                    } else {
                                        errorEl.style.display = "none"; // hide error if edited
                                        var amountInput = document.getElementById('amount');
                                        if (amountInput) {
                                            var normalizedAmount = ensureAmountTwoDecimals(amountInput.value);
                                            if (normalizedAmount !== '') {
                                                amountInput.value = normalizedAmount;
                                            }
                                        }
                                    }
                                });

                                window.clearNewVoucherForm = function() {
                                    const payeeEl = document.getElementById('payee_name');
                                    const payeeDefault = payeeEl && payeeEl.getAttribute('data-default') ? payeeEl.getAttribute('data-default') : "";

                                    if (selectEl) {
                                        selectEl.value = "";
                                        selectEl.dispatchEvent(new Event('change', { bubbles: true }));
                                    }

                                    const voucherFields = {
                                        payee_name: payeeDefault,
                                        tin_employee_no: "",
                                        address: "",
                                        particulars: "",
                                        amount: "1.00"
                                    };
                                    for (const id in voucherFields) {
                                        const el = document.getElementById(id);
                                        if (el) el.value = voucherFields[id];
                                    }

                                    const voucherDateEl = document.getElementById('voucher_date');
                                    if (voucherDateEl) {
                                        voucherDateEl.value = new Date().toISOString().split('T')[0];
                                    }

                                    if (errorEl) errorEl.style.display = "none";
                                    const addressError = document.getElementById('address-error');
                                    if (addressError) addressError.style.display = "none";

                                    if (payeeEl) {
                                        payeeEl.readOnly = false;
                                        payeeEl.removeAttribute('data-autofilled');
                                        payeeEl.style.backgroundColor = "";
                                        payeeEl.style.color = "";
                                        payeeEl.style.cursor = "";
                                    }
                                };
                            </script>
                            <div class="label-input__container number-input">
                                <label for="">Amount</label>
                                <input class="form-custom-input"
                                    type="text"
                                    min="1.00"
                                    data-input="sanitizeAmountInputField"
                                    name="amount"
                                    value="1.00"
                                    placeholder="Amount"
                                    id="amount"
                                    required>
                            </div>
                            <input type="hidden" name="token" value="<?php echo $_SESSION['token']; ?>">
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn primary" name="save_document" type="submit">Save voucher</button>
                        <button class="btn warning transparent" id="voucher-btn-clear" name="" type="button" data-alert-message="Are you sure to clear?" data-alert-code="voucher-clear" data-alert-cb="clearNewVoucherForm">CLEAR</button>
                        <button class="btn secondary transparent" id="close_popup2" type="button">CANCEL</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="popup-form voucher-premium-modal popup-form--compact" id="popupForm">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p id="form_title">Forward Document</p>
                <i class="ri-close-fill close-icon" id="close_popup3"></i>
            </div>
            <form action="#" class="f-container" method="post" id="encoded_voucher_form" data-submit-fn="syncVoucherType">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Processing No.</label>
                                <input type="text" name="processing_no" class="processing_no form-custom-input" id="processing_no" value="" placeholder="Processing No." required readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Payee</label>
                                <input type="text" name="encoded_payee" class="encoded_payee form-custom-input" id="encoded_payee" value="" placeholder="Payee" required readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Address</label>
                                <input type="text" name="encoded_address" class="encoded_address form-custom-input" id="encoded_address" value="" placeholder="Address" readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">Voucher Date</label>
                                <input type="date" name="encoded_voucher_date" class="encoded_voucher_date form-custom-input" id="encoded_voucher_date" value="" required readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">TIN/Employee No.</label>
                                <input type="text" name="encoded_tin_employee_no" class="encoded_tin_employee_no form-custom-input" id="encoded_tin_employee_no" value="" placeholder="TIN/Employee No." readonly>
                            </div>
                        </div>
                    </div>
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Particulars</label>
                                <textarea name="encoded_particulars" id="encoded_particulars" cols="30" rows="10" class="multi-line-input encoded_particulars form-custom-multi-input" placeholder="Particulars ...." required readonly></textarea>
                            </div>
                            <div class="label-input__container">
                                <label for="">Amount</label>
                                <input name="string_amount" id="string_amount" class="string_amount form-custom-input" readonly>
                            </div>
                            <div class="label-input__container number-input hidden_input">
                                <label for="">Amount</label>
                                <input class="form-custom-input encoded_amount" id="encoded_amount"
                                    type="text"
                                    min="1"
                                    data-input="sanitizeAmountInputField"
                                    name="encoded_amount"
                                    placeholder="Amount"
                                    required>
                            </div>
                            <div class='label-input__container'>
                                <label for=''>Voucher Type</label>
                                <select class='encoded_type form-custom-input' name='encoded_type' id='encoded_type' data-field-name='encoded_type' required>
                                    <option value="" disabled selected>Please Select:</option>
                                    <?php foreach ($voucher_types_for_select as $type_value => $type_label): ?>
                                        <option value="<?= htmlspecialchars($type_value, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($type_label, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class='label-input__container'>
                                <label for=''>Remarks</label>
                                <input type='text' class='remarks form-custom-input' name='remarks' id='remarks' value='' placeholder='Remarks'>
                            </div>
                            <div class='label-input__container forward-only-field' id='forward_target_container' style="display: none;">
                                <label for='forward_target_display' id='forward_target_label'>Forward To</label>
                                <input type='text' class='form-custom-input' id='forward_target_display' value='' readonly>
                                <select class='form-custom-input' id='forward_target_select' style="display: none;" aria-label="Forward To"></select>
                                <input type='hidden' name='forward_return_designation' id='forward_return_designation' value=''>
                            </div>
                            <div class='label-input__container forward-only-field'>
                                <label for='nature_of_claim'>Nature of Claim</label>
                                <input type='text' class='form-custom-input' name='nature_of_claim' id='nature_of_claim' value='' placeholder='Set via Print Slip' readonly>
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Encoded_by</label>
                                <input name="encoded_by" id="encoded_by" class="encoded_by">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Voucher Type</label>
                                <input name="voucher_type" id="voucher_type" class="voucher_type">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Encoded Type (for submission)</label>
                                <input name="encoded_type" id="encoded_type_hidden" class="encoded_type_hidden">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Selected COA Options</label>
                                <input type="text" name="selected_coa_options_forward" id="selected_coa_options_forward" class="selected_coa_options_forward" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">COA Category (hidden)</label>
                                <input type="text" name="coa_category_forward" id="coa_category_forward_hidden" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">COA Subsection (hidden)</label>
                                <input type="text" name="coa_subsection_forward" id="coa_subsection_forward_hidden" value="">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Date/Time Encoded</label>
                                <input name="datetime_encoded" id="datetime_encoded" class="datetime_encoded">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Encoded From</label>
                                <input name="encoded_from" id="encoded_from" class="encoded_from">
                            </div>
                            <div class="label-input__container hidden_input">
                                <label for="">Slip Printed Flag</label>
                                <input type="hidden" name="slip_printed_flag" id="slip_printed_flag" value="0">
                            </div>
                            <input type="hidden" name="retract_source" id="retract_source" value="pending">
                            <input type="hidden" name="token" value="<?php echo $_SESSION['token']; ?>">
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn primary transparent forward-only-control" id="confirm_forward_requirements" type="button">CONFIRM</button>
                        <button class="btn warning transparent forward-only-control" id="print_forward_slip" type="button">PRINT SLIP</button>
                        <button class="btn transparent btn-dynamic" name="forward_voucher" type="submit"></button>
                        <button type="submit" name="retract_voucher" id="hidden_retract_submit" style="display:none;"></button>
                        <button class="btn secondary transparent" id="close_popup4" type="button">CANCEL</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <!-- Retract Options Popup (same flow as voucher_forwarding.php) -->
    <div class="popup-form voucher-premium-modal popup-form--compact" id="returnOptionsPopup" style="display: none;">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p>Retract Voucher</p>
                <i class="ri-close-fill close-icon" id="close_return_options"></i>
            </div>
            <div class="f-container">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Retract voucher</label>
                                <div class="return-destination-options" style="display: flex; flex-direction: column; gap: 8px; margin-top: 6px;">
                                    <label class="return-option-label" style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                                        <input type="radio" name="return_destination_popup" value="retract" style="margin-top: 3px;" checked>
                                        <span>Retract voucher <span style="display:block; font-size: 12px; color: rgb(75 85 99 / 0.75); font-weight: normal;">Return to encoder and reset data for re-use.</span></span>
                                    </label>
                                </div>
                            </div>
                            <div class="label-input__container">
                                <label for="return_remarks_popup">Remarks (required)</label>
                                <textarea id="return_remarks_popup" class="form-custom-multi-input" rows="3" placeholder="Enter remarks for retracting this voucher"></textarea>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn warning" id="confirm_return_options" type="button">Retract</button>
                        <button class="btn secondary transparent" id="cancel_return_options" type="button">CANCEL</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="overlay voucher-premium-overlay" id="returnOptionsOverlay" style="display: none;"></div>
    <style>
        #coaOptionsModalForward {
            z-index: 10001;
        }
        #signatoryModal {
            z-index: 10001;
        }
        #natureOfClaimModal {
            z-index: 10005 !important;
        }
        #coa_modal_overlay_forward {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            z-index: 10000;
        }
        #signatory_modal_overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            z-index: 10000;
        }
        #nature_of_claim_modal_overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            z-index: 10004 !important;
        }
        #coa_options_list_forward label {
            display: flex;
            align-items: center;
            padding: 10px 12px;
            cursor: pointer;
            border-bottom: 1px solid #eee;
            transition: background-color 0.2s;
        }
        #coa_options_list_forward label:hover {
            background-color: #f0f0f0;
        }
        #coa_options_list_forward label:last-child {
            border-bottom: none;
        }
        #coa_options_list_forward input[type="checkbox"] {
            margin-right: 10px;
            cursor: pointer;
        }

        /* Disabled Forward button (before slip is printed) */
        .btn-disabled-forward[disabled] {
            opacity: 0.5;
            cursor: not-allowed;
            pointer-events: none;
        }

        /* Add top spacing in the slip form */
        #encoded_voucher_form {
            margin-top: 0.3in;
        }
    </style>
    <!-- COA Options Modal for Forward Voucher -->
    <div class="popup-form voucher-premium-modal popup-form--compact" id="coaOptionsModalForward" style="display: none;">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p id="coa_modal_title_forward">COA Requirements</p>
                <i class="ri-close-fill close-icon" id="close_coa_modal_forward"></i>
            </div>
            <div class="f-container">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container" style="width: 100%;">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="coa_options_checklist_forward">Select COA Requirements <span style="color: red;">*</span></label>
                                <div id="coa_options_list_forward" style="background-color: white; border: 1px solid #ccc; border-radius: 4px; padding: 10px; max-height: 400px; overflow-y: auto;">
                                    <!-- Options will be populated dynamically -->
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container" style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                        <p style="margin: 0; font-size: 12px; color: #555; flex: 1; min-width: 200px;">Use <strong>Save</strong> to store your default checklist for this voucher type. <strong>Confirm</strong> applies your selection to this voucher only.</p>
                        <button class="btn tertiary" id="coa_modal_select_all_forward" type="button">Select all</button>
                        <button class="btn secondary" id="coa_modal_persist_forward" type="button">Save</button>
                        <button class="btn primary" id="coa_modal_save_forward" type="button">Confirm</button>
                        <button class="btn secondary transparent" id="coa_modal_cancel_forward" type="button">CANCEL</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="overlay voucher-premium-overlay" id="coa_modal_overlay_forward" style="display: none;"></div>
    <!-- DV Signatory Selection Modal (before print) -->
    <div class="popup-form voucher-premium-modal popup-form--compact" id="signatoryModal" style="display: none;">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p id="signatory_modal_title">Select Signatories</p>
                <i class="ri-close-fill close-icon" id="close_signatory_modal"></i>
            </div>
            <div class="f-container">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container" style="width: 100%;">
                        <div class="form-container">
                            <p style="margin: 0 0 12px; font-size: 13px; color: #555;">Choose signatories for the printed Disbursement Voucher before proceeding.</p>
                            <div class="label-input__container" id="dv_sig_office_container" style="display: none;">
                                <label for="dv_sig_office_select">Office <span style="color: #64748b; font-weight: normal;">(optional)</span></label>
                                <select class="form-custom-input" id="dv_sig_office_select"></select>
                            </div>
                            <div class="label-input__container">
                                <label for="dv_sig_cert_select">A. Certified <span style="color: red;">*</span></label>
                                <select class="form-custom-input" id="dv_sig_cert_select" required></select>
                            </div>
                            <div class="label-input__container">
                                <label for="dv_sig_accounting_select">C. Certified (Accounting) <span style="color: red;">*</span></label>
                                <select class="form-custom-input" id="dv_sig_accounting_select" required></select>
                            </div>
                            <div class="label-input__container">
                                <label for="dv_sig_approved_select">D. Approved for Payment <span style="color: red;">*</span></label>
                                <select class="form-custom-input" id="dv_sig_approved_select" required></select>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn primary" id="signatory_modal_print" type="button">Print Voucher</button>
                        <button class="btn secondary transparent" id="signatory_modal_cancel" type="button">CANCEL</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="overlay voucher-premium-overlay" id="signatory_modal_overlay" style="display: none;"></div>
    <div class="overlay voucher-premium-overlay" id="overlay"></div>
    <div class="voucher-card voucher-card--table">
        <h2 class="voucher-card-title">Voucher Summary</h2>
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

            #my-Table .voucher-table-actions-group .btn,
            #my-Table .voucher-table-actions-group .voucher-table-action-btn {
                display: inline-flex !important;
                align-items: center;
                justify-content: center;
                width: 36px !important;
                min-width: 36px !important;
                height: 36px !important;
                min-height: 36px !important;
                padding: 0 !important;
                border: 1px solid #e2e8f0 !important;
                border-radius: 8px !important;
                background: #ffffff !important;
                color: #64748b !important;
                box-shadow: none !important;
                font-size: 0 !important;
                line-height: 1;
                cursor: pointer;
                transition: background 120ms ease, border-color 120ms ease, color 120ms ease;
            }

            #my-Table .voucher-table-actions-group .btn i,
            #my-Table .voucher-table-actions-group .voucher-table-action-btn i {
                font-size: 18px;
                line-height: 1;
            }

            #my-Table .voucher-table-actions-group .btn span,
            #my-Table .voucher-table-actions-group .voucher-table-action-btn span {
                display: none;
            }

            #my-Table .voucher-table-actions-group .btn:hover,
            #my-Table .voucher-table-actions-group .voucher-table-action-btn:hover {
                background: #f1f5f9 !important;
                border-color: #cbd5e1 !important;
                color: #475569 !important;
                transform: none;
            }

            #my-Table .voucher-table-actions-group .btn:active,
            #my-Table .voucher-table-actions-group .voucher-table-action-btn:active {
                background: #e2e8f0 !important;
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
                <tbody id="tableBody"></tbody>
            </table>
            <div class="no-display voucher-table-empty-hint" id="voucherNoData" style="display:none;">
                <p>NO DATA TO DISPLAY</p>
            </div>
        </div>
        <div class="voucher-pagination-footer">
            <div class="pagination">
                <div class="pagination_container pagination_container--modern" id="voucherPagination">
                    <div class="pagination_navigation pagination_navigation--modern">
                        <button class="pagination_btn_modern" type="button" id="voucherPrevPage">Previous</button>
                        <div class="pagination_pages pagination_pages--modern" id="voucherPageNumbers"></div>
                        <button class="pagination_btn_modern" type="button" id="voucherNextPage">Next</button>
                    </div>
                    <div class="pagination_info" id="voucherPaginationInfo"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Nature of Claim (outside .main — avoids overflow:hidden clipping on live) -->
<div class="popup-form voucher-premium-modal popup-form--compact" id="natureOfClaimModal" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="nature_of_claim_modal_title">
    <div class="popupForm-box__container">
        <div class="popupForm-header__container">
            <p id="nature_of_claim_modal_title">Nature of Claim</p>
            <i class="ri-close-fill close-icon" id="close_nature_of_claim_modal"></i>
        </div>
        <div class="f-container">
            <div class="box-body__container flex-row">
                <div class="popupForm-body__container" style="width: 100%;">
                    <div class="form-container">
                        <p style="margin: 0 0 12px; font-size: 13px; color: #555;">Enter the nature of claim to appear on the printed forward slip.</p>
                        <div class="label-input__container">
                            <label for="nature_of_claim_modal_input">Nature of Claim <span style="color: red;">*</span></label>
                            <input type="text" class="form-custom-input" id="nature_of_claim_modal_input" autocomplete="off" placeholder="e.g. Traveling Expenses, Procurement of Supplies">
                        </div>
                    </div>
                </div>
            </div>
            <div class="popupForm-footer__container">
                <div class="footer-button__container">
                    <button class="btn primary" id="nature_of_claim_modal_confirm" type="button">Confirm &amp; Print Slip</button>
                    <button class="btn secondary transparent" id="nature_of_claim_modal_cancel" type="button">CANCEL</button>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="overlay voucher-premium-overlay" id="nature_of_claim_modal_overlay" style="display: none;" aria-hidden="true"></div>

<script <?php echo vtrams_csp_nonce_attr(); ?>>
    // Load table rows async so the page shell renders fast (1000+ rows won't block initial render).
    (function() {
        const tableBody = document.getElementById('tableBody');
        const noData = document.getElementById('voucherNoData');
        const tableWrapper = document.querySelector('.voucher-card--table .content-wrapper');
        const pagWrap = document.getElementById('voucherPagination');
        const pagInfo = document.getElementById('voucherPaginationInfo');
        const pageNumbers = document.getElementById('voucherPageNumbers');
        const prevBtn = document.getElementById('voucherPrevPage');
        const nextBtn = document.getElementById('voucherNextPage');
        if (!tableBody) return;
        const perPage = 50;
        let searchQ = '';
        let currentPage = 1;
        let totalPages = 1;
        let totalRows = 0;
        let activeController = null;
        if (tableWrapper) tableWrapper.setAttribute('data-table-loading', 'true');
        const filterEl = document.getElementById('filterInput');

        function applySearch() {
            if (!filterEl) return;
            searchQ = String(filterEl.value || '');
            currentPage = 1;
            loadPage(1);
        }
        if (filterEl) {
            filterEl.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    applySearch();
                }
            });
        }

        const typeLabels = <?php echo json_encode($voucher_types_for_select ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;

        function escapeHtml(s) {
            return String(s ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/\"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function typeBadge(stored) {
            const raw = String(stored ?? '').trim();
            const label = raw ? (typeLabels[raw] || raw) : '';
            if (!label) return '<span class="voucher-type-badge voucher-type-badge--empty">&mdash;</span>';
            return '<span class="voucher-type-badge">' + escapeHtml(label) + '</span>';
        }

        function remarksBadge(text) {
            const t = String(text ?? '').trim();
            if (!t) return '';
            return '<span class="remarks-badge">' + escapeHtml(t) + '</span>';
        }

        function buildPassItemPayload(row) {
            const pn = String(row.processing_no ?? '');
            const list = {};
            const arr = [];
            Object.keys(row || {}).forEach(function(k) {
                arr.push({ key: k, value: String(row[k] ?? '') });
            });
            list[pn] = arr;
            return list;
        }

        function attachPrintHandler(btn, row) {
            btn.addEventListener('click', function() {
                try {
                    const payload = buildPassItemPayload(row);
                    const pn = String(row.processing_no ?? '');
                    if (typeof passItem === 'function') {
                        passItem(payload, pn);
                    }
                } catch (e) {}
                if (typeof openSignatoryModal === 'function') {
                    openSignatoryModal();
                } else {
                    if (typeof window.prepareDvPrint === 'function') {
                        window.prepareDvPrint();
                    }
                    window.print();
                }
            });
        }

        function setForwardOnlyUiVisible(show) {
            var display = show ? '' : 'none';
            document.querySelectorAll('.forward-only-control, .forward-only-field').forEach(function(el) {
                if (el.id === 'forward_target_container') {
                    return;
                }
                el.style.display = display;
            });
        }

        function voucherRowNeedsReturnForwardTarget(row) {
            if (!row) return false;
            if (row.needs_return_forward_target === false) return false;
            if (row.needs_return_forward_target === true) return true;
            var returnedBy = String(row.returned_by_name || '').trim();
            var loggedName = String(window.__loggedUserEmpName || '').trim();
            if (returnedBy && loggedName && returnedBy.localeCompare(loggedName, undefined, { sensitivity: 'accent' }) === 0) {
                return false;
            }
            if (String(row.active_status || '') === 'returned') return true;
            if (/^Returned\s+by:/i.test(String(row.tracking_voucher_status || ''))) return true;
            return false;
        }

        function normalizeSpecialAccessTargets(row) {
            if (!row) return [];
            var raw = row.special_access_forward_targets;
            if (Array.isArray(raw)) {
                return raw.map(function(item) { return String(item || '').trim(); }).filter(Boolean);
            }
            var single = String(row.special_access_forward_target || '').trim();
            return single ? [single] : [];
        }

        function syncForwardTargetHiddenFromSelect() {
            var select = document.getElementById('forward_target_select');
            var hidden = document.getElementById('forward_return_designation');
            if (select && hidden && select.style.display !== 'none') {
                hidden.value = String(select.value || '').trim();
            }
        }

        function setForwardReturnTarget(row) {
            var container = document.getElementById('forward_target_container');
            var label = document.getElementById('forward_target_label');
            var display = document.getElementById('forward_target_display');
            var select = document.getElementById('forward_target_select');
            var hidden = document.getElementById('forward_return_designation');
            var needsTarget = voucherRowNeedsReturnForwardTarget(row);
            var designation = needsTarget ? String(row.forward_return_designation || '').trim() : '';
            var labelText = needsTarget ? String(row.forward_return_label || row.returned_by_name || '').trim() : '';

            if (needsTarget && !designation && !labelText) {
                var encodedFrom = String(row.encoded_from || '').trim();
                if (encodedFrom) {
                    designation = encodedFrom;
                    labelText = encodedFrom;
                }
            }

            if (!needsTarget && window.__encoderForwardsToIcu) {
                designation = '';
                labelText = 'ICU';
            }

            var specialAccessTargets = [];
            if (!needsTarget && row && row.has_special_access_routing) {
                specialAccessTargets = normalizeSpecialAccessTargets(row);
                if (specialAccessTargets.length === 1) {
                    designation = specialAccessTargets[0];
                    labelText = specialAccessTargets[0];
                } else if (specialAccessTargets.length > 1) {
                    designation = specialAccessTargets[0];
                    labelText = '';
                }
            }

            if (select) {
                select.innerHTML = '';
                select.style.display = 'none';
                if (!needsTarget && specialAccessTargets.length > 1) {
                    specialAccessTargets.forEach(function(target) {
                        var option = document.createElement('option');
                        option.value = target;
                        option.textContent = target;
                        select.appendChild(option);
                    });
                    select.value = designation;
                    select.style.display = '';
                }
            }

            if (display) {
                display.style.display = (!needsTarget && specialAccessTargets.length > 1) ? 'none' : '';
                display.value = labelText;
            }

            if (label) {
                label.htmlFor = (!needsTarget && specialAccessTargets.length > 1)
                    ? 'forward_target_select'
                    : 'forward_target_display';
            }

            if (hidden) {
                hidden.value = (!needsTarget && specialAccessTargets.length > 1)
                    ? String((select && select.value) || designation || '').trim()
                    : designation;
            }

            if (container) {
                var showForwardTarget = (needsTarget && (designation || labelText))
                    || (!needsTarget && (labelText || specialAccessTargets.length > 1));
                container.style.display = showForwardTarget ? '' : 'none';
            }
        }

        function clearForwardReturnTarget() {
            var select = document.getElementById('forward_target_select');
            if (select) {
                select.innerHTML = '';
                select.style.display = 'none';
            }
            var display = document.getElementById('forward_target_display');
            if (display) {
                display.style.display = '';
                display.value = '';
            }
            setForwardReturnTarget(null);
        }

        (function bindForwardTargetSelect() {
            var select = document.getElementById('forward_target_select');
            if (select) {
                select.addEventListener('change', syncForwardTargetHiddenFromSelect);
            }
        })();

        function populateEncodedFormFromRow(row) {
            var processing_no = String(row.processing_no || '');
            var payee = String(row.payee || '');
            var address = String(row.address || '');
            var particulars = String(row.particulars || '');
            var amount = String(row.amount || '');
            var voucher_date = String(row.voucher_date || '');
            var encoded_by = String(row.encoded_by || '');
            var datetime_encoded = String(row.datetime_encoded || '');
            var encoded_from = String(row.encoded_from || '');
            var tin_employee_no = String(row.tin_employee_no || '');
            var voucher_type = String(row.voucher_type || '');
            var encodedTypeSelect = document.getElementById('encoded_type');
            var hiddenVoucherType = document.getElementById('voucher_type');
            var encodedTypeHidden = document.getElementById('encoded_type_hidden');
            var normalizedAmount = normalizeAmountInput(amount);

            if (document.querySelector('.processing_no')) document.querySelector('.processing_no').value = processing_no;
            if (document.querySelector('.encoded_payee')) document.querySelector('.encoded_payee').value = payee;
            if (document.querySelector('.encoded_address')) document.querySelector('.encoded_address').value = address;
            if (document.querySelector('.encoded_particulars')) document.querySelector('.encoded_particulars').value = particulars;
            if (document.querySelector('.string_amount')) document.querySelector('.string_amount').value = amount;
            if (document.querySelector('.encoded_amount') && normalizedAmount !== '') document.querySelector('.encoded_amount').value = normalizedAmount;
            if (document.querySelector('.encoded_voucher_date')) document.querySelector('.encoded_voucher_date').value = voucher_date;
            if (document.querySelector('.encoded_by')) document.querySelector('.encoded_by').value = encoded_by;
            if (document.querySelector('.datetime_encoded')) document.querySelector('.datetime_encoded').value = datetime_encoded;
            if (document.querySelector('.encoded_from')) document.querySelector('.encoded_from').value = encoded_from;
            if (document.querySelector('.encoded_tin_employee_no')) document.querySelector('.encoded_tin_employee_no').value = tin_employee_no;
            if (encodedTypeSelect) encodedTypeSelect.value = voucher_type;
            if (hiddenVoucherType) hiddenVoucherType.value = voucher_type;
            if (encodedTypeHidden) encodedTypeHidden.value = voucher_type;

            var remarksInput = document.getElementById('remarks');
            if (remarksInput) remarksInput.value = '';

            var retractSourceInput = document.getElementById('retract_source');
            if (retractSourceInput) retractSourceInput.value = 'pending';
        }

        function handleRowAction(row, name) {
            var processing_no = String(row.processing_no || '');
            var voucher_type = String(row.voucher_type || '');
            var encodedTypeSelect = document.getElementById('encoded_type');
            var hiddenVoucherType = document.getElementById('voucher_type');
            var slipPrintedInput = document.getElementById('slip_printed_flag');
            var dynamicBtn = document.querySelector('.btn-dynamic');
            var encodedTypeHidden = document.getElementById('encoded_type_hidden');

            populateEncodedFormFromRow(row);

            if (name === 'btn-retract') {
                var retractForm = document.getElementById('encoded_voucher_form');
                if (retractForm) {
                    retractForm.setAttribute('action', '../../protected/handler/voucher_return_module/voucher_retract_handler.php');
                }
                if (typeof openReturnOptionsPopup === 'function') {
                    openReturnOptionsPopup();
                }
                return;
            }

            if (typeof openPopup === 'function') openPopup();
            else {
                var popup = document.getElementById('popupForm');
                var overlay = document.getElementById('overlay');
                if (popup) popup.style.display = 'block';
                if (overlay) overlay.style.display = 'block';
            }

            if (slipPrintedInput) slipPrintedInput.value = '0';
            var natureOfClaimInput = document.getElementById('nature_of_claim');
            if (natureOfClaimInput) natureOfClaimInput.value = '';

            if (name === 'btn-forward') {
                setForwardOnlyUiVisible(true);
                setForwardReturnTarget(row);
                var formF = document.getElementById('encoded_voucher_form');
                if (formF) formF.setAttribute('action', '../../protected/handler/voucher_forward_module/voucher_forward_handler.php');
                if (document.querySelector('.btn-dynamic')) document.querySelector('.btn-dynamic').textContent = 'Forward';
                if (document.getElementById('form_title')) document.getElementById('form_title').textContent = 'Forward Voucher';
                if (document.getElementById('string_amount')) document.getElementById('string_amount').readOnly = true;
                document.querySelectorAll('.processing_no, .encoded_payee, .encoded_address, .encoded_tin_employee_no, .encoded_particulars, .encoded_amount, .encoded_voucher_date').forEach(function(input) { input.setAttribute('readonly', true); });
                if (encodedTypeSelect) {
                    if (!encodedTypeSelect.getAttribute('data-field-name')) {
                        encodedTypeSelect.setAttribute('data-field-name', encodedTypeSelect.getAttribute('name') || 'encoded_type');
                    }
                    encodedTypeSelect.removeAttribute('name');
                    encodedTypeSelect.setAttribute('disabled', true);
                }
                if (encodedTypeHidden) encodedTypeHidden.value = voucher_type;
                if (hiddenVoucherType) hiddenVoucherType.value = voucher_type;
                if (document.querySelector('.btn-dynamic')) {
                    document.querySelector('.btn-dynamic').setAttribute('name', 'forward_voucher');
                    document.querySelector('.btn-dynamic').classList.add('primary');
                    document.querySelector('.btn-dynamic').classList.remove('success');
                }
                if (dynamicBtn) {
                    dynamicBtn.disabled = true;
                    dynamicBtn.classList.add('btn-disabled-forward');
                }
                var coaHiddenForward = document.getElementById('selected_coa_options_forward');
                if (coaHiddenForward) coaHiddenForward.value = '';
                if (typeof window.vtramsApplySavedCoaForwardPrefs === 'function') {
                    window.vtramsApplySavedCoaForwardPrefs(voucher_type);
                }
            } else if (name === 'btn-edit') {
                setForwardOnlyUiVisible(false);
                clearForwardReturnTarget();
                var coaHidden = document.getElementById('selected_coa_options_forward');
                if (coaHidden) coaHidden.value = '';
                var formE = document.getElementById('encoded_voucher_form');
                if (formE) formE.setAttribute('action', '../../protected/handler/edit_module/edit_voucher_handler.php');
                if (document.querySelector('.btn-dynamic')) document.querySelector('.btn-dynamic').textContent = 'Save';
                if (document.getElementById('form_title')) document.getElementById('form_title').textContent = 'Edit Voucher';
                if (document.getElementById('string_amount')) document.getElementById('string_amount').readOnly = false;
                if (document.querySelector('.btn-dynamic')) {
                    document.querySelector('.btn-dynamic').setAttribute('name', 'edit_voucher');
                    document.querySelector('.btn-dynamic').classList.add('success');
                    document.querySelector('.btn-dynamic').classList.remove('primary');
                }
                if (dynamicBtn) {
                    dynamicBtn.disabled = false;
                    dynamicBtn.classList.remove('btn-disabled-forward');
                }
                document.querySelectorAll('.encoded_dv_no, .encoded_payee, .encoded_address, .encoded_tin_employee_no, .encoded_particulars, .encoded_amount, .encoded_voucher_date').forEach(function(input) { input.removeAttribute('readonly'); });
                var processingNoInput = document.querySelector('.processing_no');
                if (processingNoInput) processingNoInput.setAttribute('readonly', true);
                if (encodedTypeSelect) {
                    encodedTypeSelect.removeAttribute('disabled');
                    var encodedTypeFieldName = encodedTypeSelect.getAttribute('data-field-name') || 'encoded_type';
                    encodedTypeSelect.setAttribute('name', encodedTypeFieldName);
                }
                if (typeof window.vtramsApplyEncodedPayeeLocking === 'function') {
                    window.vtramsApplyEncodedPayeeLocking(true);
                }
                if (encodedTypeSelect && encodedTypeHidden) {
                    encodedTypeSelect.onchange = function() {
                        encodedTypeHidden.value = this.value;
                        if (typeof window.vtramsApplyEncodedPayeeLocking === 'function') {
                            window.vtramsApplyEncodedPayeeLocking(false);
                        }
                    };
                }
            }
        }

        function setPagination() {
            if (!pagWrap || !prevBtn || !nextBtn || !pagInfo) return;
            const hasRows = totalRows > 0;
            // Keep footer visible even when empty; just disable controls.
            pagWrap.style.display = 'flex';
            prevBtn.disabled = !hasRows || currentPage <= 1;
            nextBtn.disabled = !hasRows || currentPage >= totalPages;
            const start = hasRows ? ((currentPage - 1) * perPage) + 1 : 0;
            const end = hasRows ? Math.min(currentPage * perPage, totalRows) : 0;
            pagInfo.textContent = hasRows ? ('Showing ' + end + ' of ' + totalRows + ' results') : 'NO DATA TO DISPLAY';
            renderPageNumbers();
        }

        function appendPageButton(n) {
            if (!pageNumbers) return;
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'pagination_page_num' + (n === currentPage ? ' active' : '');
            b.textContent = String(n);
            b.addEventListener('click', function() { if (n !== currentPage) loadPage(n); });
            pageNumbers.appendChild(b);
        }

        function appendEllipsis() {
            if (!pageNumbers) return;
            const e = document.createElement('span');
            e.className = 'pagination_ellipsis';
            e.textContent = '...';
            pageNumbers.appendChild(e);
        }

        function renderPageNumbers() {
            if (!pageNumbers) return;
            pageNumbers.innerHTML = '';
            if (totalRows <= 0) return;
            if (totalPages <= 7) {
                for (let i = 1; i <= totalPages; i++) appendPageButton(i);
                return;
            }
            appendPageButton(1);
            const start = Math.max(2, currentPage - 1);
            const end = Math.min(totalPages - 1, currentPage + 1);
            if (start > 2) appendEllipsis();
            for (let i = start; i <= end; i++) appendPageButton(i);
            if (end < totalPages - 1) appendEllipsis();
            appendPageButton(totalPages);
        }

        function rowMenuHtml(processingNo) {
            var pn = String(processingNo ?? '');
            return '<td class="voucher-row-menu-cell" data-label="">' +
                '<div class="voucher-row-menu">' +
                '<button type="button" class="voucher-row-menu-trigger" aria-label="Row actions" aria-haspopup="true" aria-expanded="false">' +
                '<i class="ri-more-2-fill" aria-hidden="true"></i></button>' +
                '<div class="voucher-row-menu-dropdown" role="menu">' +
                '<a class="voucher-row-menu-link" href="voucher_status_report.php?q=' + encodeURIComponent(pn) + '" role="menuitem">' +
                '<i class="ri-history-line" aria-hidden="true"></i><span>History</span></a>' +
                '</div></div></td>';
        }

        function renderRows(data) {
            tableBody.innerHTML = '';
            const frag = document.createDocumentFragment();
            data.forEach(function(row) {
                const tr = document.createElement('tr');
                tr.className = 'voucher-data-row';
                var amountNorm = normalizeAmountInput(row.amount || '');
                var amountShown = amountNorm !== '' ? formatAmountDisplay(amountNorm) : escapeHtml(row.amount || '');
                tr.innerHTML =
                    rowMenuHtml(row.processing_no) +
                    '<td data-label="processing_no">' + escapeHtml(row.processing_no) + '</td>' +
                    '<td data-label="payee">' + escapeHtml(row.payee) + '</td>' +
                    '<td data-label="address" class="hidden">' + escapeHtml(row.address) + '</td>' +
                    '<td data-label="particulars" class="hidden">' + escapeHtml(row.particulars) + '</td>' +
                    '<td data-label="amount" class="amount" data-amount="' + escapeHtml(amountNorm) + '">' + escapeHtml(amountShown) + '</td>' +
                    '<td data-label="voucher_date" class="hidden">' + escapeHtml(row.voucher_date) + '</td>' +
                    '<td data-label="voucher_type_display" class="hidden voucher-type-cell">' + typeBadge(row.voucher_type) + '</td>' +
                    '<td data-label="return_remarks" class="return-remarks-cell">' + remarksBadge(row.return_remarks) + '</td>' +
                    '<td class="voucher-table-actions-cell" data-label="actions"><div class="voucher-table-actions-group">' +
                    '<button class="btn pPop voucher-table-action-btn voucher-table-action-btn--forward" name="btn-forward" type="button" aria-label="Forward" title="Forward"><i class="ri-send-plane-line" aria-hidden="true"></i><span>Forward</span></button>' +
                    '<button class="btn pPop voucher-table-action-btn voucher-table-action-btn--edit" name="btn-edit" type="button" aria-label="Edit" title="Edit"><i class="ri-edit-line" aria-hidden="true"></i><span>Edit</span></button>' +
                    '<button class="btn pPop voucher-table-action-btn voucher-table-action-btn--retract" name="btn-retract" type="button" aria-label="Retract" title="Retract"><i class="ri-arrow-go-back-line" aria-hidden="true"></i><span>Retract</span></button>' +
                    '<button class="btn voucher-table-action-btn voucher-table-action-btn--print" name="btn-gen-slip" type="button" aria-label="Print" title="Print"><i class="ri-printer-line" aria-hidden="true"></i><span>Print</span></button>' +
                    '</div></td>' +
                    '<td data-label="encoded_by" class="hidden">' + escapeHtml(row.encoded_by) + '</td>' +
                    '<td data-label="datetime_encoded" class="hidden">' + escapeHtml(row.datetime_encoded) + '</td>' +
                    '<td data-label="encoded_from" class="hidden">' + escapeHtml(row.encoded_from) + '</td>' +
                    '<td data-label="tin_employee_no" class="hidden">' + escapeHtml(row.tin_employee_no) + '</td>' +
                    '<td data-label="voucher_type" class="hidden">' + escapeHtml(row.voucher_type) + '</td>';
                const printBtn = tr.querySelector('button[name="btn-gen-slip"]');
                if (printBtn) attachPrintHandler(printBtn, row);
                const fwdBtn = tr.querySelector('button[name="btn-forward"]');
                if (fwdBtn) fwdBtn.addEventListener('click', function(e) { e.preventDefault(); e.stopPropagation(); handleRowAction(row, 'btn-forward'); });
                const editBtn = tr.querySelector('button[name="btn-edit"]');
                if (editBtn) editBtn.addEventListener('click', function(e) { e.preventDefault(); e.stopPropagation(); handleRowAction(row, 'btn-edit'); });
                const retractBtn = tr.querySelector('button[name="btn-retract"]');
                if (retractBtn) retractBtn.addEventListener('click', function(e) { e.preventDefault(); e.stopPropagation(); handleRowAction(row, 'btn-retract'); });
                frag.appendChild(tr);
            });
            tableBody.appendChild(frag);
            formatAmountTableCells('.amount[data-amount]:not([data-amount-skip])');
        }

        function listUrl(page) {
            var u = (typeof window.vtramsUrl === 'function' ? window.vtramsUrl('protected/handler/fetch_handlers/fetch_my_vouchers.php') : ((window.VTRAMS_APP_BASE || '') + '/protected/handler/fetch_handlers/fetch_my_vouchers.php')) + '?page=' + encodeURIComponent(String(page))
                + '&per_page=' + encodeURIComponent(String(perPage));
            if (String(searchQ || '').trim() !== '') {
                u += '&q=' + encodeURIComponent(searchQ);
            }
            return u;
        }

        function loadPage(page) {
            currentPage = page;
            if (activeController) activeController.abort();
            activeController = new AbortController();
            if (tableWrapper) tableWrapper.setAttribute('data-table-loading', 'true');
            fetch(listUrl(page), {
                credentials: 'same-origin',
                signal: activeController.signal
            })
                .then(function(r) {
                    return r.json().then(function(payload) {
                        return { ok: r.ok, status: r.status, payload: payload };
                    });
                })
                .then(function(res) {
                    if (!res.ok) {
                        var msg = (res.payload && res.payload.error) ? res.payload.error : ('Request failed (' + res.status + ')');
                        tableBody.innerHTML = '';
                        if (noData) {
                            noData.innerHTML = '<p>' + escapeHtml(msg) + '</p>';
                            noData.style.display = 'flex';
                        }
                        totalRows = 0;
                        totalPages = 1;
                        setPagination();
                        if (typeof showNotify === 'function') {
                            showNotify(msg, 'warning', 2600);
                        }
                        if (tableWrapper) tableWrapper.setAttribute('data-table-loading', 'false');
                        return;
                    }
                    var payload = res.payload;
                    var data = Array.isArray(payload && payload.data) ? payload.data : [];
                    totalRows = Number(payload && payload.total ? payload.total : data.length);
                    totalPages = Math.max(1, Number(payload && payload.total_pages ? payload.total_pages : 1));
                    if (data.length === 0) {
                        tableBody.innerHTML = '';
                        if (noData) {
                            noData.innerHTML = '<p>NO DATA TO DISPLAY</p>';
                            noData.style.display = 'flex';
                        }
                        if (String(searchQ || '').trim() !== '' && typeof showNotify === 'function') {
                            showNotify('No matching vouchers found for your search.', 'warning', 2200);
                        }
                    } else {
                        if (noData) {
                            noData.innerHTML = '<p>NO DATA TO DISPLAY</p>';
                            noData.style.display = 'none';
                        }
                        renderRows(data);
                    }
                    setPagination();
                    if (tableWrapper) tableWrapper.setAttribute('data-table-loading', 'false');
                })
                .catch(function(err) {
                    if (err && err.name === 'AbortError') return;
                    if (noData) {
                        tableBody.innerHTML = '';
                        noData.innerHTML = '<p>FAILED TO LOAD DATA</p>';
                        noData.style.display = 'flex';
                    }
                    totalRows = 0;
                    totalPages = 1;
                    setPagination();
                    if (tableWrapper) tableWrapper.setAttribute('data-table-loading', 'false');
                });
        }

        if (prevBtn) prevBtn.addEventListener('click', function() { if (currentPage > 1) loadPage(currentPage - 1); });
        if (nextBtn) nextBtn.addEventListener('click', function() { if (currentPage < totalPages) loadPage(currentPage + 1); });
        loadPage(1);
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

            if (e.target.closest('.voucher-row-menu-link')) {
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

<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        var inputElement = document.getElementById('string_amount');
        var outputElement = document.getElementById('encoded_amount');
        if (!inputElement || !outputElement) return;
        var lastValue = inputElement.value;

        function checkForChange() {
            var currentValue = inputElement.value;
            if (currentValue !== lastValue) {
                lastValue = currentValue;
                var normalized = normalizeAmountInput(currentValue);
                if (normalized !== '') outputElement.value = normalized;
            }
        }
        setInterval(checkForChange, 100);
    })();
</script>


<script <?php echo vtrams_csp_nonce_attr(); ?>>
    $(document).ready(function() {
        $(".prioritized").each(function() {
            if ($(this).text() == "Urgent") {
                $(this).parent().css("background-color", "lightyellow");
                $(this).parent().children('td').css("color", "orangered");
            }
        })
    });
</script>

<!--=============== MAIN.JS ===============!-->
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/main.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/amount_helper.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/voucher.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/popscript.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        const loggedUserName = <?php echo json_encode($logged_user_name); ?>;
        const loggedUserCanUnlockPayee = <?php echo $logged_user_can_unlock_payee ? 'true' : 'false'; ?>;

        const voucherTypeSettingsMapRef = (typeof voucherTypeSettingsMap !== 'undefined')
            ? voucherTypeSettingsMap
            : (window.voucherTypeClient && window.voucherTypeClient.settingsMap) || {};

        function typeLockedFields(typeKey) {
            const cfg = voucherTypeSettingsMapRef[String(typeKey || '').trim()];
            return cfg && Array.isArray(cfg.lockedFields) ? cfg.lockedFields : [];
        }

        function isPayeeLockedType(typeKey) {
            return typeLockedFields(typeKey).includes('payee');
        }

        function setPayeeFieldLocked(payeeInput, locked) {
            if (locked) {
                payeeInput.readOnly = true;
                payeeInput.style.backgroundColor = "#e9ecef";
                payeeInput.style.color = "#6c757d";
                payeeInput.style.cursor = "not-allowed";
            } else {
                payeeInput.removeAttribute("data-autofilled");
                payeeInput.readOnly = false;
                payeeInput.style.backgroundColor = "";
                payeeInput.style.color = "";
                payeeInput.style.cursor = "";
            }
        }

        function applyPayeeLockingToFields(payeeInput, typeSelect, options) {
            if (!payeeInput || !typeSelect) return;

            const preserveExistingPayee = options && options.preserveExistingPayee;
            const selectedType = String(typeSelect.value || '').trim();
            const shouldLock = isPayeeLockedType(selectedType) && !loggedUserCanUnlockPayee;

            if (shouldLock && loggedUserName) {
                if (!preserveExistingPayee || !String(payeeInput.value || '').trim()) {
                    payeeInput.value = loggedUserName;
                    payeeInput.setAttribute("data-default", loggedUserName);
                    payeeInput.setAttribute("data-autofilled", "1");
                }
                setPayeeFieldLocked(payeeInput, true);
            } else {
                const wasAutofilled = payeeInput.getAttribute("data-autofilled") === "1";
                if (wasAutofilled && payeeInput.value === (payeeInput.getAttribute("data-default") || "")) {
                    payeeInput.value = "";
                }
                setPayeeFieldLocked(payeeInput, false);
            }
        }

        function applyPayeeLocking() {
            applyPayeeLockingToFields(
                document.getElementById("payee_name"),
                document.getElementById("type-select"),
                { preserveExistingPayee: false }
            );
        }

        function applyEncodedPayeeLocking(preserveExistingPayee) {
            applyPayeeLockingToFields(
                document.getElementById("encoded_payee"),
                document.getElementById("encoded_type"),
                { preserveExistingPayee: !!preserveExistingPayee }
            );
        }

        window.vtramsApplyEncodedPayeeLocking = applyEncodedPayeeLocking;

        const VOUCHER_FIELD_LOCK_MAP = {
            tin_employee_no: ['tin_employee_no'],
            address: ['address'],
            voucher_date: ['voucher_date'],
            particulars: ['particulars'],
            amount: ['amount'],
            month_year: ['month-year'],
            engp_quarter: ['engp-quarter'],
            engp_year: ['engp-year'],
            engp_area: ['engp-area'],
            engp_commodity: ['engp-commodity'],
            engp_location: ['engp-location'],
        };

        function applyConfiguredFieldLocks(typeSelect) {
            if (!typeSelect) return;
            const selectedType = String(typeSelect.value || '').trim();
            const locked = new Set(typeLockedFields(selectedType));

            Object.entries(VOUCHER_FIELD_LOCK_MAP).forEach(function(entry) {
                const fieldKey = entry[0];
                const ids = entry[1];
                const isLocked = locked.has(fieldKey);
                ids.forEach(function(id) {
                    const el = document.getElementById(id);
                    if (!el) return;
                    el.readOnly = isLocked;
                });
            });
        }

        function applyTypeFormLocks() {
            const typeSelect = document.getElementById("type-select");
            applyPayeeLocking();
            applyConfiguredFieldLocks(typeSelect);
        }

        function initPayeeLocking() {
            const typeSelect = document.getElementById("type-select");
            if (typeSelect) {
                typeSelect.addEventListener("change", applyTypeFormLocks);
            }
            applyTypeFormLocks();
        }

        // Init on page load
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initPayeeLocking);
        } else {
            initPayeeLocking();
        }

        // Re-apply when popup opens / becomes visible
        const openPopupBtn = document.getElementById('openPopup');
        const voucherDashboardBtn = document.getElementById('voucher-dashboard-new-btn');
        const popupForm2 = document.getElementById('popupForm2');

        if (openPopupBtn || voucherDashboardBtn) {
            const triggerElement = openPopupBtn || voucherDashboardBtn;
            triggerElement.addEventListener('click', function() {
                setTimeout(applyTypeFormLocks, 100);
            });
        }

        if (popupForm2) {
            const observer = new MutationObserver(function(mutations) {
                mutations.forEach(function(mutation) {
                    if (mutation.type === 'attributes' && mutation.attributeName === 'style') {
                        if (popupForm2.style.display === 'block') {
                            setTimeout(applyTypeFormLocks, 100);
                        }
                    }
                });
            });
            observer.observe(popupForm2, { attributes: true, attributeFilter: ['style'] });
        }
    })();
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        window.filterVoucherTable = function() {};
    })();
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    // Function to sync voucher_type value before form submission
    function syncVoucherType() {
        var encodedTypeSelect = document.getElementById('encoded_type');
        var encodedTypeHidden = document.getElementById('encoded_type_hidden');
        var voucherTypeHidden = document.getElementById('voucher_type');
        var typeValue = '';

        if (encodedTypeHidden && String(encodedTypeHidden.value || '').trim() !== '') {
            typeValue = String(encodedTypeHidden.value).trim();
        } else if (encodedTypeSelect && String(encodedTypeSelect.value || '').trim() !== '') {
            typeValue = String(encodedTypeSelect.value).trim();
        } else if (voucherTypeHidden && String(voucherTypeHidden.value || '').trim() !== '') {
            typeValue = String(voucherTypeHidden.value).trim();
        }

        if (encodedTypeHidden) {
            encodedTypeHidden.value = typeValue;
        }
        if (voucherTypeHidden) {
            voucherTypeHidden.value = typeValue;
        }

        var stringAmount = document.getElementById('string_amount');
        var encodedAmount = document.getElementById('encoded_amount');
        if (stringAmount && encodedAmount) {
            var normalized = ensureAmountTwoDecimals(stringAmount.value);
            if (normalized !== '') {
                encodedAmount.value = normalized;
            } else if (encodedAmount.value !== '') {
                encodedAmount.value = ensureAmountTwoDecimals(encodedAmount.value);
            }
        }

        return true; // Allow form submission
    }
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    // Forward Voucher: "Confirm" opens the requirements checklist modal (by voucher type).
    (function() {
        const templates = <?php echo json_encode(checklist_get_active_templates(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
        const COA_PREFS_API = (typeof window.vtramsUrl === 'function' ? window.vtramsUrl('protected/handler/coa_prefs_module/coa_forward_prefs_handler.php') : '../../protected/handler/coa_prefs_module/coa_forward_prefs_handler.php');
        const COA_PREFS_TOKEN = <?php echo json_encode((string)($_SESSION['token'] ?? ''), JSON_UNESCAPED_UNICODE); ?>;
        const coaPrefsCache = Object.create(null);

        const openBtn = document.getElementById('confirm_forward_requirements');
        const modal = document.getElementById('coaOptionsModalForward');
        const overlay = document.getElementById('coa_modal_overlay_forward');
        const modalTitle = document.getElementById('coa_modal_title_forward');
        const optionsList = document.getElementById('coa_options_list_forward');
        const closeBtn = document.getElementById('close_coa_modal_forward');
        const cancelBtn = document.getElementById('coa_modal_cancel_forward');
        const saveBtn = document.getElementById('coa_modal_save_forward');
        const persistBtn = document.getElementById('coa_modal_persist_forward');
        const selectAllBtn = document.getElementById('coa_modal_select_all_forward');

        const hiddenSelected = document.getElementById('selected_coa_options_forward');
        const hiddenCategory = document.getElementById('coa_category_forward_hidden');
        const hiddenSubsection = document.getElementById('coa_subsection_forward_hidden');

        function labelNeedsExtraText(label) {
            const t = String(label || '').trim().toLowerCase();
            return t === 'etc' || t === 'etc.' || t === 'others' || t === 'other';
        }

        function parseChecklistItem(raw) {
            if (raw && typeof raw === 'object' && !Array.isArray(raw) && raw.label) {
                const subs = Array.isArray(raw.subitems)
                    ? raw.subitems.map(function(s) { return String(s || '').trim(); }).filter(Boolean)
                    : [];
                return { label: String(raw.label || '').trim(), subitems: subs };
            }
            return { label: String(raw || '').trim(), subitems: [] };
        }

        function getTemplateLabels(voucherType) {
            const t = templates[voucherType];
            const labels = new Set();
            if (!t || !Array.isArray(t.items)) return labels;
            t.items.forEach(function(raw) {
                const meta = parseChecklistItem(raw);
                if (meta.label) labels.add(meta.label);
                meta.subitems.forEach(function(s) { labels.add(String(s || '').trim()); });
            });
            return labels;
        }

        function loadSavedPrefs(voucherType) {
            const vt = String(voucherType || '').trim();
            if (!vt) return Promise.resolve(null);
            if (Object.prototype.hasOwnProperty.call(coaPrefsCache, vt)) {
                return Promise.resolve(coaPrefsCache[vt]);
            }
            const url = COA_PREFS_API + '?voucher_type=' + encodeURIComponent(vt);
            return fetch(url, { credentials: 'same-origin' })
                .then(function(res) {
                    return res.json().then(function(data) {
                        return { ok: res.ok, data: data };
                    });
                })
                .then(function(payload) {
                    const data = payload && payload.data;
                    if (!payload || !payload.ok || !data || !data.ok || !Array.isArray(data.items)) {
                        coaPrefsCache[vt] = null;
                        return null;
                    }
                    coaPrefsCache[vt] = data.items.length ? data.items : null;
                    return coaPrefsCache[vt];
                })
                .catch(function() {
                    coaPrefsCache[vt] = null;
                    return null;
                });
        }

        function saveSavedPrefsToDb(voucherType, selectedOptions) {
            const vt = String(voucherType || '').trim();
            if (!vt || !Array.isArray(selectedOptions) || selectedOptions.length === 0) {
                return Promise.reject(new Error('No selections to save'));
            }
            return fetch(COA_PREFS_API, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    token: COA_PREFS_TOKEN,
                    voucher_type: vt,
                    selected_options: selectedOptions
                })
            })
                .then(function(res) { return res.json(); })
                .then(function(data) {
                    if (!data || !data.ok) {
                        throw new Error((data && data.error) ? data.error : 'Save failed');
                    }
                    coaPrefsCache[vt] = selectedOptions;
                    return data;
                });
        }

        function splitSavedCoaLabel(full, knownBase) {
            const s = String(full || '').trim();
            const base = String(knownBase || '').trim();
            if (!base) return { base: s, extra: '' };
            if (s === base) return { base: base, extra: '' };
            const prefix = base + ' - ';
            if (s.indexOf(prefix) === 0) {
                return { base: base, extra: s.slice(prefix.length).trim() };
            }
            return { base: s, extra: '' };
        }

        function savedItemMatchesCheckbox(savedOpt, checkboxBase) {
            const full = String((savedOpt && (savedOpt.label || savedOpt.value)) || '').trim();
            const base = String(checkboxBase || '').trim();
            if (!full || !base) return false;
            if (full === base) return true;
            return splitSavedCoaLabel(full, base).base === base;
        }

        function filterSavedToTemplate(voucherType, savedItems) {
            const allowed = getTemplateLabels(voucherType);
            if (!allowed.size) return [];
            return (savedItems || []).filter(function(opt) {
                const full = String((opt && (opt.label || opt.value)) || '').trim();
                if (!full) return false;
                if (allowed.has(full)) return true;
                for (const lab of allowed) {
                    if (full === lab || full.indexOf(lab + ' - ') === 0) return true;
                }
                return false;
            });
        }

        function getCheckboxBaseLabel(cb) {
            return (cb.parentElement && cb.parentElement.querySelector('span')
                ? cb.parentElement.querySelector('span').textContent
                : cb.value) || '';
        }

        function applySelectionsToList(savedItems) {
            if (!optionsList || !Array.isArray(savedItems) || savedItems.length === 0) return;
            const checkboxes = Array.from(optionsList.querySelectorAll('input[type="checkbox"][name="coa_options_checklist_forward[]"]'));
            checkboxes.forEach(function(cb) {
                const base = String(getCheckboxBaseLabel(cb) || '').trim();
                const match = savedItems.find(function(opt) {
                    return savedItemMatchesCheckbox(opt, base);
                });
                cb.checked = !!match;
                const extraInput = cb.parentElement && cb.parentElement.querySelector('input[type="text"][data-coa-extra-text="1"]');
                if (extraInput && match) {
                    const full = String((match.label || match.value) || '').trim();
                    extraInput.value = splitSavedCoaLabel(full, base).extra;
                } else if (extraInput) {
                    extraInput.value = '';
                }
                cb.dispatchEvent(new Event('change', { bubbles: true }));
            });
            if (selectAllBtn && checkboxes.length) {
                const allChecked = checkboxes.every(function(cb) { return cb.checked; });
                selectAllBtn.textContent = allChecked ? 'Unselect all' : 'Select all';
            }
        }

        function getConfirmedSelectionsForVoucher() {
            const raw = String(hiddenSelected && hiddenSelected.value || '').trim();
            if (!raw) return null;
            try {
                const parsed = JSON.parse(raw);
                return Array.isArray(parsed) && parsed.length ? parsed : null;
            } catch (e) {
                return null;
            }
        }

        function collectSelectedOptionsFromCheckboxes() {
            if (!optionsList) return [];
            const allCheckboxes = Array.from(optionsList.querySelectorAll('input[type="checkbox"][name="coa_options_checklist_forward[]"]'));
            const checked = allCheckboxes.filter(function(cb) { return cb.checked; });
            return checked.map(function(cb) {
                const base = cb.parentElement.querySelector('span') ? cb.parentElement.querySelector('span').textContent : cb.value;
                const extra = cb.parentElement.querySelector('input[type="text"][data-coa-extra-text="1"]');
                const extraText = String(extra && extra.value || '').trim();
                const label = extraText ? (String(base || '').trim() + ' - ' + extraText) : String(base || '').trim();
                return {
                    id: cb.getAttribute('data-id'),
                    value: label,
                    label: label
                };
            });
        }

        function applySavedPrefsToHidden(voucherType) {
            if (!hiddenSelected) return Promise.resolve(false);
            return loadSavedPrefs(voucherType).then(function(saved) {
                const filtered = filterSavedToTemplate(voucherType, saved);
                if (!filtered.length) return false;
                hiddenSelected.value = JSON.stringify(filtered);
                hiddenSelected.dispatchEvent(new Event('change', { bubbles: true }));
                return true;
            });
        }

        window.vtramsApplySavedCoaForwardPrefs = function(voucherType) {
            applySavedPrefsToHidden(voucherType);
        };

        function attachExtraTextInput(checkbox, wrapEl, labelText) {
            if (!checkbox || !wrapEl || !labelNeedsExtraText(labelText)) return;

            const extra = document.createElement('input');
            extra.type = 'text';
            extra.className = 'coa-extra-text';
            extra.placeholder = 'Please specify';
            extra.autocomplete = 'off';
            extra.setAttribute('data-coa-extra-text', '1');
            extra.style.cssText = 'margin-left: 10px; flex: 1; min-width: 180px; padding: 6px 8px; border: 1px solid #ccc; border-radius: 4px; font-size: 12px; display: none;';
            wrapEl.appendChild(extra);

            function syncExtraVisibility() {
                const on = !!checkbox.checked;
                extra.style.display = on ? 'block' : 'none';
                extra.disabled = !on;
                if (!on) extra.value = '';
            }
            checkbox.addEventListener('change', syncExtraVisibility);
            syncExtraVisibility();
        }

        function getCurrentVoucherType() {
            const vt = (document.getElementById('voucher_type')?.value ||
                document.getElementById('encoded_type_hidden')?.value ||
                document.getElementById('encoded_type')?.value ||
                '').toString().trim();
            return vt;
        }

        function closeModal() {
            if (modal) modal.style.display = 'none';
            if (overlay) overlay.style.display = 'none';
        }

        function openModal() {
            const voucherType = getCurrentVoucherType();
            if (!voucherType) {
                if (typeof showNotify === 'function') showNotify('Please select a voucher type first.', 'warning', 3000);
                return;
            }
            if (persistBtn) {
                persistBtn.disabled = false;
                persistBtn.textContent = 'Save';
            }

            const t = templates[voucherType] || {
                title: 'SUPPORTING DOCUMENTS',
                items: ['Obligation Request and Status', 'Disbursement Voucher', 'Supporting documents as per checklist', 'Others']
            };

            if (modalTitle) {
                modalTitle.textContent = 'Select COA Requirements - ' + (t.title || voucherType);
            }

            if (optionsList) {
                optionsList.innerHTML = '';

                const header = document.createElement('div');
                header.style.cssText = 'padding: 10px 12px; background-color: #f8f9fa; font-weight: bold; color: #333; border-bottom: 2px solid #667eea;';
                header.textContent = (t.title || voucherType);
                optionsList.appendChild(header);

                const items = Array.isArray(t.items) ? t.items : [];
                if (items.length === 0) {
                    const empty = document.createElement('p');
                    empty.style.cssText = 'padding: 20px; text-align: center; color: #666;';
                    empty.textContent = 'No checklist configured for this voucher type.';
                    optionsList.appendChild(empty);
                } else {
                    items.forEach((raw, idx) => {
                        const meta = parseChecklistItem(raw);
                        const itemLabel = meta.label;
                        if (!itemLabel) return;

                        const row = document.createElement('div');
                        row.style.cssText = 'display: block; padding: 10px 12px; border-bottom: 1px solid #eee; cursor: pointer;';
                        const inner = document.createElement('div');
                        inner.style.cssText = 'display: flex; align-items: center; gap: 8px;';
                        const checkbox = document.createElement('input');
                        checkbox.type = 'checkbox';
                        checkbox.name = 'coa_options_checklist_forward[]';
                        checkbox.value = itemLabel;
                        checkbox.setAttribute('data-id', String(idx + 1));
                        const span = document.createElement('span');
                        span.textContent = itemLabel;
                        inner.appendChild(checkbox);
                        inner.appendChild(span);
                        attachExtraTextInput(checkbox, inner, itemLabel);
                        row.appendChild(inner);
                        // Allow clicking on the main row text to toggle its checkbox
                        row.addEventListener('click', function(e) {
                            const t = e.target;
                            if (t && t.closest && t.closest('.coa-subitem-row')) return; // ignore sub-items
                            if (t && t.tagName === 'INPUT') return;
                            checkbox.checked = !checkbox.checked;
                            checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                        });
                        if (meta.subitems.length) {
                            const subWrap = document.createElement('div');
                            subWrap.style.cssText = 'margin: 6px 0 0 28px; display: flex; flex-direction: column; gap: 2px;';
                            const subCheckboxes = [];
                            meta.subitems.forEach(function(s, subIdx) {
                                const subRow = document.createElement('div');
                                subRow.className = 'coa-subitem-row';
                                subRow.style.cssText = 'display: flex; align-items: center; gap: 8px; font-size: 12px; color: #444;';
                                const subCheckbox = document.createElement('input');
                                subCheckbox.type = 'checkbox';
                                subCheckbox.name = 'coa_options_checklist_forward[]';
                                subCheckbox.value = String(s || '').trim();
                                subCheckbox.setAttribute('data-id', String(idx + 1) + '-' + String(subIdx + 1));
                                const subSpan = document.createElement('span');
                                subSpan.textContent = String(s || '').trim();
                                subRow.appendChild(subCheckbox);
                                subRow.appendChild(subSpan);
                                attachExtraTextInput(subCheckbox, subRow, String(s || '').trim());
                                subWrap.appendChild(subRow);
                                subCheckboxes.push(subCheckbox);
                            });
                            row.appendChild(subWrap);

                            // Parent follows sub-options: checked if at least one sub is checked (one is enough).
                            // Unchecking parent clears all subs; checking parent with none selected ticks the first sub only.
                            function syncParentFromSubs() {
                                checkbox.checked = subCheckboxes.some(function(cb) {
                                    return cb.checked;
                                });
                            }
                            checkbox.addEventListener('change', function() {
                                const on = checkbox.checked;
                                if (!on) {
                                    subCheckboxes.forEach(function(cb) {
                                        cb.checked = false;
                                    });
                                } else if (!subCheckboxes.some(function(cb) {
                                    return cb.checked;
                                }) && subCheckboxes.length) {
                                    subCheckboxes[0].checked = true;
                                }
                            });
                            subCheckboxes.forEach(function(cb) {
                                cb.addEventListener('change', syncParentFromSubs);
                            });
                            syncParentFromSubs();
                        }
                        optionsList.appendChild(row);
                    });
                }

                const confirmed = getConfirmedSelectionsForVoucher();
                const applyToModal = function(savedItems) {
                    const savedForModal = filterSavedToTemplate(voucherType, savedItems);
                    if (savedForModal.length) {
                        applySelectionsToList(savedForModal);
                    }
                };
                if (confirmed) {
                    applyToModal(confirmed);
                } else {
                    loadSavedPrefs(voucherType).then(function(saved) {
                        applyToModal(saved || []);
                    });
                }
            }

            // Reset Select-all button label when list is empty
            if (selectAllBtn && (!optionsList || !optionsList.querySelector('input[type="checkbox"][name="coa_options_checklist_forward[]"]'))) {
                selectAllBtn.textContent = 'Select all';
            }

            // Store the "selection path" in hidden fields for the backend (no UI for these).
            if (hiddenCategory) hiddenCategory.value = voucherType;
            if (hiddenSubsection) hiddenSubsection.value = voucherType;

            if (modal) modal.style.display = 'block';
            if (overlay) overlay.style.display = 'block';
        }

        window.openCoaForwardChecklistModal = openModal;

        if (openBtn) openBtn.addEventListener('click', openModal);
        if (closeBtn) closeBtn.addEventListener('click', closeModal);
        if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
        if (overlay) overlay.addEventListener('click', closeModal);

        if (selectAllBtn) {
            selectAllBtn.addEventListener('click', function() {
                if (!optionsList) return;
                const checkboxes = Array.from(optionsList.querySelectorAll('input[type="checkbox"][name="coa_options_checklist_forward[]"]'));
                if (checkboxes.length === 0) return;
                const allChecked = checkboxes.every(cb => cb.checked);
                checkboxes.forEach(cb => {
                    cb.checked = !allChecked;
                    cb.dispatchEvent(new Event('change', { bubbles: true }));
                });
                selectAllBtn.textContent = allChecked ? 'Select all' : 'Unselect all';
            });
        }

        if (persistBtn) {
            persistBtn.addEventListener('click', function() {
                const selectedOptions = collectSelectedOptionsFromCheckboxes();
                if (selectedOptions.length === 0) {
                    if (typeof showNotify === 'function') showNotify('Please select at least one requirement to save.', 'warning', 3000);
                    return;
                }
                const voucherType = getCurrentVoucherType();
                persistBtn.disabled = true;
                const prevLabel = persistBtn.textContent;
                persistBtn.textContent = 'Saving...';
                saveSavedPrefsToDb(voucherType, selectedOptions)
                    .then(function() {
                        if (typeof showNotify === 'function') {
                            showNotify('Default checklist saved for this voucher type.', 'success', 3000);
                        }
                    })
                    .catch(function(err) {
                        if (typeof showNotify === 'function') {
                            showNotify(err && err.message ? err.message : 'Could not save checklist.', 'error', 3500);
                        }
                    })
                    .finally(function() {
                        persistBtn.disabled = false;
                        persistBtn.textContent = prevLabel;
                    });
            });
        }

        if (saveBtn) {
            saveBtn.addEventListener('click', function() {
                if (!hiddenSelected) return;
                const selectedOptions = collectSelectedOptionsFromCheckboxes();
                if (selectedOptions.length === 0) {
                    if (typeof showNotify === 'function') showNotify('Please select at least one requirement.', 'warning', 3000);
                    return;
                }
                hiddenSelected.value = JSON.stringify(selectedOptions);
                hiddenSelected.dispatchEvent(new Event('change', { bubbles: true }));
                closeModal();
                if (window._slipPrintCoaPending) {
                    window._slipPrintCoaPending = false;
                    if (typeof window.openNatureOfClaimModalForSlip === 'function') {
                        window.openNatureOfClaimModalForSlip();
                    }
                }
            });
        }

        // Prevent forwarding if requirements were not confirmed.
        const forwardForm = document.getElementById('encoded_voucher_form');
        if (forwardForm) {
            forwardForm.addEventListener('submit', function(e) {
                const isForwardSubmit = typeof window.isEncodedVoucherForwardSubmit === 'function'
                    ? window.isEncodedVoucherForwardSubmit(e)
                    : (function() {
                        var submitter = e && e.submitter;
                        var submitName = submitter
                            ? String(submitter.getAttribute('name') || submitter.name || '')
                            : '';
                        return submitName === 'forward_voucher';
                    })();
                if (!isForwardSubmit) {
                    return true;
                }
                const raw = String(hiddenSelected?.value || '').trim();
                if (!raw) {
                    e.preventDefault();
                    if (typeof showNotify === 'function') showNotify('Please click CONFIRM and select the required checklist items before forwarding.', 'error', 3500);
                    return false;
                }
                if (typeof syncVoucherType === 'function') {
                    syncVoucherType();
                }
                return true;
            });
        }
    })();
</script>

<script <?php echo vtrams_csp_nonce_attr(); ?>>
    // DV print: signatory selection modal before window.print()
    (function() {
        const modal = document.getElementById('signatoryModal');
        const overlay = document.getElementById('signatory_modal_overlay');
        const closeBtn = document.getElementById('close_signatory_modal');
        const cancelBtn = document.getElementById('signatory_modal_cancel');
        const printBtn = document.getElementById('signatory_modal_print');
        const certSelect = document.getElementById('dv_sig_cert_select');
        const accountingSelect = document.getElementById('dv_sig_accounting_select');
        const approvedSelect = document.getElementById('dv_sig_approved_select');
        const officeContainer = document.getElementById('dv_sig_office_container');
        const officeSelect = document.getElementById('dv_sig_office_select');
        let signatoryFetchInFlight = null;

        function getSigCfg() {
            return window.DV_SIGNATORY || {};
        }

        function canSelectSignatoryOffice() {
            const cfg = getSigCfg();
            return !!cfg.canSelectOffice;
        }

        function applySignatoryPayload(payload) {
            if (typeof applyDvSignatoryPayload === 'function') {
                applyDvSignatoryPayload(payload);
            }
        }

        function populateOfficeSelect(selectedOffice) {
            if (!officeSelect || !officeContainer) return;
            const cfg = getSigCfg();
            const offices = Array.isArray(cfg.offices) ? cfg.offices : [];
            const defaultOffice = String(cfg.office || cfg.penroOffice || '').trim();
            const resolved = String(selectedOffice || defaultOffice || offices[0] || '').trim();

            officeSelect.innerHTML = '';
            offices.forEach(function(officeName) {
                const option = document.createElement('option');
                option.value = officeName;
                option.textContent = officeName;
                if (officeName === resolved) {
                    option.selected = true;
                }
                officeSelect.appendChild(option);
            });

            if (!officeSelect.value && offices.length) {
                officeSelect.selectedIndex = 0;
            }
        }

        function populateAllSignatorySelects() {
            if (typeof populateAllDvSignatorySelects === 'function') {
                populateAllDvSignatorySelects({
                    cert: certSelect,
                    accounting: accountingSelect,
                    approved: approvedSelect,
                });
            }
        }

        function fetchSignatoriesForOffice(office) {
            const cfg = getSigCfg();
            const url = String(cfg.fetchUrl || (typeof window.vtramsUrl === 'function' ? window.vtramsUrl('protected/handler/fetch_handlers/fetch_dv_signatories.php') : '../../protected/handler/fetch_handlers/fetch_dv_signatories.php'));
            const targetOffice = String(office || cfg.office || '').trim();
            const requestUrl = targetOffice
                ? (url + (url.indexOf('?') >= 0 ? '&' : '?') + 'office=' + encodeURIComponent(targetOffice))
                : url;

            if (signatoryFetchInFlight) {
                return signatoryFetchInFlight;
            }

            signatoryFetchInFlight = fetch(requestUrl, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            }).then(function(res) {
                return res.json().then(function(payload) {
                    return { ok: res.ok, payload: payload };
                });
            }).then(function(result) {
                if (!result.ok || !result.payload || result.payload.error) {
                    throw new Error((result.payload && result.payload.error) ? result.payload.error : 'Failed to load signatories');
                }
                applySignatoryPayload(result.payload);
                populateAllSignatorySelects();
                return result.payload;
            }).finally(function() {
                signatoryFetchInFlight = null;
            });

            return signatoryFetchInFlight;
        }

        function hasPrintableSignatoryOptions() {
            if (typeof hasDvPrintableSignatoryOptions === 'function') {
                return hasDvPrintableSignatoryOptions();
            }

            const cfg = getSigCfg();
            if (cfg.printable === true) {
                return true;
            }

            const byKey = cfg.optionsByKey || {};
            const hasCert = (Array.isArray(byKey.dv_certified_msd) && byKey.dv_certified_msd.length)
                || (Array.isArray(byKey.dv_certified_tsd) && byKey.dv_certified_tsd.length)
                || (Array.isArray(byKey.dv_certified_penro) && byKey.dv_certified_penro.length);
            const hasAccounting = Array.isArray(byKey.dv_accounting_certified) && byKey.dv_accounting_certified.length;
            const hasApproved = Array.isArray(byKey.dv_approved_for_payment) && byKey.dv_approved_for_payment.length;

            return hasCert && hasAccounting && hasApproved;
        }

        function closeSignatoryModal() {
            if (modal) modal.style.display = 'none';
            if (overlay) overlay.style.display = 'none';
        }

        function openSignatoryModal() {
            const cfg = getSigCfg();

            if (officeContainer) {
                officeContainer.style.display = canSelectSignatoryOffice() ? '' : 'none';
            }
            if (canSelectSignatoryOffice()) {
                populateOfficeSelect(cfg.office || '');
            }

            const targetOffice = (canSelectSignatoryOffice() && officeSelect && officeSelect.value)
                ? officeSelect.value
                : String(cfg.office || '').trim();

            if (printBtn) {
                printBtn.disabled = true;
            }

            fetchSignatoriesForOffice(targetOffice).then(function() {
                populateAllSignatorySelects();

                if (!hasPrintableSignatoryOptions()) {
                    if (typeof showNotify === 'function') {
                        const updatedCfg = getSigCfg();
                        const officeLabel = String((updatedCfg && updatedCfg.office) || targetOffice || '').trim();
                        const officeHint = officeLabel
                            ? (' (office: ' + officeLabel + ')')
                            : '';
                        showNotify(
                            'DV signatories are not configured for your office yet' + officeHint + '. A system administrator must set active DV signatories in Utilities for A. Certified, C. Accounting, and D. Approved. PENRO defaults are used when an office has no local entries.',
                            'warning',
                            5000
                        );
                    }
                    return;
                }

                if (modal) modal.style.display = 'block';
                if (overlay) overlay.style.display = 'block';
            }).catch(function(err) {
                if (typeof showNotify === 'function') {
                    showNotify(
                        String(err && err.message ? err.message : 'Failed to load signatories. Please try again.'),
                        'warning',
                        3200
                    );
                }
            }).finally(function() {
                if (printBtn) {
                    printBtn.disabled = false;
                }
            });
        }

        function validateSelections() {
            if (!certSelect || !certSelect.value) {
                if (typeof showNotify === 'function') showNotify('Please select the A. Certified signatory.', 'warning', 2800);
                return false;
            }
            if (!accountingSelect || !accountingSelect.value) {
                if (typeof showNotify === 'function') showNotify('Please select the C. Certified (Accounting) signatory.', 'warning', 2800);
                return false;
            }
            if (!approvedSelect || !approvedSelect.value) {
                if (typeof showNotify === 'function') showNotify('Please select the D. Approved for Payment signatory.', 'warning', 2800);
                return false;
            }
            return true;
        }

        function readSignatoryFromSelect(selectEl) {
            return typeof readDvSignatoryFromSelect === 'function'
                ? readDvSignatoryFromSelect(selectEl)
                : { name: '', pos1: '', pos2: '' };
        }

        function proceedToPrint() {
            if (!validateSelections()) return;

            const selection = {
                cert: readSignatoryFromSelect(certSelect),
                accounting: readSignatoryFromSelect(accountingSelect),
                approved: readSignatoryFromSelect(approvedSelect),
            };

            if (typeof storeDvSignatories === 'function') {
                storeDvSignatories(selection);
            }
            if (typeof applyDvSignatories === 'function') {
                applyDvSignatories(selection);
            }

            closeSignatoryModal();

            window.requestAnimationFrame(function() {
                if (typeof applyDvSignatories === 'function') {
                    applyDvSignatories(selection);
                }
                if (typeof window.prepareDvPrint === 'function') {
                    window.prepareDvPrint();
                }
                window.print();
            });
        }

        window.openSignatoryModal = openSignatoryModal;

        if (closeBtn) closeBtn.addEventListener('click', closeSignatoryModal);
        if (cancelBtn) cancelBtn.addEventListener('click', closeSignatoryModal);
        if (overlay) overlay.addEventListener('click', closeSignatoryModal);
        if (printBtn) printBtn.addEventListener('click', proceedToPrint);
        if (officeSelect) {
            officeSelect.addEventListener('change', function() {
                fetchSignatoriesForOffice(officeSelect.value).catch(function(err) {
                    if (typeof showNotify === 'function') {
                        showNotify(String(err && err.message ? err.message : 'Failed to load signatories for the selected office.'), 'warning', 3200);
                    }
                });
            });
        }
    })();
</script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    // Expose logged user name to external scripts (safe JSON encoding)
    window.__loggedUserEmpName = <?php echo json_encode($_SESSION['logged_user_emp_name'] ?? $logged_user_name ?? ''); ?>;
    window.__encoderForwardsToIcu = <?php echo json_encode($encoder_forwards_to_icu); ?>;
</script>
<?php
$forwardSlipJsPath = __DIR__ . '/../../protected/js/forward_slip.js';
$forwardSlipJsVer = is_file($forwardSlipJsPath) ? (int) filemtime($forwardSlipJsPath) : time();
?>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/amount_helper.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/forward_slip.js?v=<?= $forwardSlipJsVer ?>"></script>
<?php
$voucherActionConfirmJsPath = __DIR__ . '/../../protected/js/voucher_action_confirm.js';
$voucherActionConfirmJsVer = is_file($voucherActionConfirmJsPath) ? (int) filemtime($voucherActionConfirmJsPath) : time();
?>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/voucher_action_confirm.js?v=<?= $voucherActionConfirmJsVer ?>"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        var popup = document.getElementById('returnOptionsPopup');
        var overlay = document.getElementById('returnOptionsOverlay');
        var closeBtn = document.getElementById('close_return_options');
        var cancelBtn = document.getElementById('cancel_return_options');
        var confirmBtn = document.getElementById('confirm_return_options');
        var retractRadio = document.querySelector('input[name="return_destination_popup"][value="retract"]');

        function showPopup() {
            if (retractRadio) retractRadio.checked = true;
            if (popup) popup.style.display = 'block';
            if (overlay) overlay.style.display = 'block';
        }

        function hidePopup() {
            if (popup) popup.style.display = 'none';
            if (overlay) overlay.style.display = 'none';
            var remarksField = document.getElementById('return_remarks_popup');
            if (remarksField) remarksField.value = '';
        }

        window.openReturnOptionsPopup = showPopup;

        if (closeBtn) closeBtn.addEventListener('click', hidePopup);
        if (cancelBtn) cancelBtn.addEventListener('click', hidePopup);
        if (overlay) overlay.addEventListener('click', hidePopup);

        if (confirmBtn) {
            confirmBtn.addEventListener('click', function() {
                var selected = document.querySelector('input[name="return_destination_popup"]:checked');
                if (!selected || selected.value !== 'retract') {
                    if (typeof showNotify === 'function') {
                        showNotify('Please confirm retract for this voucher.', 'error', 3000);
                    }
                    return;
                }

                var remarksValue = (document.getElementById('return_remarks_popup')?.value || '').trim();
                var remarksInput = document.querySelector('#encoded_voucher_form .remarks');
                var form = document.getElementById('encoded_voucher_form');

                if (remarksValue === '') {
                    if (typeof showNotify === 'function') {
                        showNotify('Please enter remarks before retracting this voucher.', 'error', 3000);
                    }
                    var remarksField = document.getElementById('return_remarks_popup');
                    if (remarksField) remarksField.focus();
                    return;
                }

                var processingNo = String((document.querySelector('#encoded_voucher_form .processing_no') || {}).value || '').trim();
                var encodedBy = String((document.querySelector('#encoded_voucher_form .encoded_by') || {}).value || '').trim();
                var encodedFrom = String((document.querySelector('#encoded_voucher_form .encoded_from') || {}).value || '').trim();
                if (typeof showVoucherActionConfirm !== 'function') {
                    if (typeof showNotify === 'function') {
                        showNotify('Unable to confirm this action. Please refresh the page.', 'error', 3000);
                    }
                    return;
                }

                showVoucherActionConfirm({
                    title: 'Confirm Retract',
                    lead: 'Retract this voucher and return it to the encoder for re-use.',
                    processingNo: processingNo,
                    user: encodedBy,
                    unit: encodedFrom,
                    confirmLabel: 'Retract',
                    onConfirm: function() {
                        if (remarksInput) {
                            remarksInput.value = remarksValue;
                        }
                        if (form) {
                            form.setAttribute('action', '../../protected/handler/voucher_return_module/voucher_retract_handler.php');
                            var hiddenRetractSubmit = document.getElementById('hidden_retract_submit');
                            if (hiddenRetractSubmit) {
                                hiddenRetractSubmit.click();
                            } else {
                                form.submit();
                            }
                        }
                        hidePopup();
                    }
                });
            });
        }
    })();
</script>
<?php require_once __DIR__ . '/../../protected/core/components/notifications/notification_flash.inc.php'; ?>
</body>

</html>