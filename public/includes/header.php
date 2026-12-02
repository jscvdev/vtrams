<?php
require_once __DIR__ . '/../../protected/core/components/helpers/http_cache_helper.inc.php';
send_no_cache_headers();
header('Content-type: text/html; charset=utf-8');
require '../../protected/core/components/security/err_blocker.inc.php';
require '../../protected/dbconnection.inc.php';
require '../../protected/core/components/security/config_session.inc.php';
require '../../protected/core/components/security/router.inc.php';
require '../../protected/core/components/security/user_check.php';
require '../../protected/handler/change_password_module/change_password_errhandler.inc.php';
require_once '../../protected/page_title_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/asset_version_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/redirects/redirect_config.inc.php';

$vtramsPageHref = static function (string $file): string {
    return htmlspecialchars(public_page_url($file), ENT_QUOTES, 'UTF-8');
};
$vtramsPageBaseHref = htmlspecialchars(vtrams_page_base_href(), ENT_QUOTES, 'UTF-8');

$vtramsStylesDir = __DIR__ . '/../styles/css';
$vtramsStylesHref = '/vtrams/public/styles/css/';

check_change_password_errors();

require_once '../../protected/core/components/helpers/table_exists_helper.php';

// Sidebar badge counts only — avoid loading full voucher rows on every page.
$header_udc_param = '%' . ($_SESSION['logged_user_udc'] ?? '') . '%';
$header_encoded_by = (string) ($_SESSION['logged_user_emp_name'] ?? '');
$header_office_to = (string) ($_SESSION['logged_user_office'] ?? '');

$header_voucher_pending_count = 0;
$header_voucher_incoming_count = 0;
$header_voucher_forwarding_count = 0;
$header_voucher_sent_count = 0;
$header_retract_approval_count = 0;

if ($header_encoded_by !== '') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM vouchers WHERE encoded_by = :encoded_by');
    $stmt->bindValue(':encoded_by', $header_encoded_by, PDO::PARAM_STR);
    $stmt->execute();
    $header_voucher_pending_count = (int) $stmt->fetchColumn();
}

if ($header_udc_param !== '%%' && $header_office_to !== '') {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM voucher_incoming
         WHERE receiver_udc LIKE :udc AND office_to = :office_to'
    );
    $stmt->bindValue(':udc', $header_udc_param, PDO::PARAM_STR);
    $stmt->bindValue(':office_to', $header_office_to, PDO::PARAM_STR);
    $stmt->execute();
    $header_voucher_incoming_count = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM voucher_receiving
         WHERE receiver_udc LIKE :udc AND office_to = :office_to'
    );
    $stmt->bindValue(':udc', $header_udc_param, PDO::PARAM_STR);
    $stmt->bindValue(':office_to', $header_office_to, PDO::PARAM_STR);
    $stmt->execute();
    $header_voucher_forwarding_count = (int) $stmt->fetchColumn();
}

if ($header_udc_param !== '%%') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM voucher_sent WHERE sender_udc LIKE :udc');
    $stmt->bindValue(':udc', $header_udc_param, PDO::PARAM_STR);
    $stmt->execute();
    $header_voucher_sent_count = (int) $stmt->fetchColumn();
}
if (class_exists('AccessControl') && AccessControl::hasRole('System Admin')) {
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM voucher_retract_requests WHERE status = 'pending'");
        $header_retract_approval_count = (int) ($stmt ? $stmt->fetchColumn() : 0);
    } catch (Throwable $e) {
        $header_retract_approval_count = 0;
    }
}

$header_sql_error_unread = 0;
$header_sql_error_preview = [];
$header_can_view_sql_errors = class_exists('AccessControl') && AccessControl::canAccessSqlErrorLogs();
if ($header_can_view_sql_errors) {
    require_once __DIR__ . '/../../protected/core/components/helpers/sql_error_log_helper.inc.php';
    $header_sql_error_unread = sql_error_logs_unread_count($pdo);
    $header_sql_error_preview = sql_error_logs_fetch($pdo, 8, true);
}
$target = explode(",", $_SESSION['logged_user_designation']);

function generateToken()
{
    return bin2hex(random_bytes(16)); // Generates a 32-character hexadecimal string
}

if (!isset($_SESSION['token'])) {
    $_SESSION['token'] = generateToken(); // Generate and store the token
}

date_default_timezone_set('Asia/Singapore');

// Load configurable system settings (title/header text)
/** @var PageTitleHelper $pageTitleHelper */
$pageTitleHelper = new PageTitleHelper($pdo);
$browser_title = $pageTitleHelper->getBrowserTitle();
$header_text = $pageTitleHelper->getHeaderText();
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <?php require_once __DIR__ . '/../../protected/core/components/helpers/analytics_guard.inc.php'; ?>
    <meta name="viewport"
        content="width=device-width, user-scalable=no, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0">
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <base href="<?php echo $vtramsPageBaseHref; ?>">
    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        window.VTRAMS_APP_BASE = <?php echo json_encode(vtrams_app_path(), JSON_UNESCAPED_SLASHES); ?>;
        window.vtramsUrl = function (path) {
            var base = String(window.VTRAMS_APP_BASE || '/vtrams').replace(/\/$/, '');
            return base + '/' + String(path || '').replace(/^\//, '');
        };
    </script>
    <title><?php echo htmlspecialchars($browser_title, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php if (function_exists('vtrams_csrf_token')): ?>
    <meta name="csrf-token" content="<?php echo htmlspecialchars(vtrams_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>
    <?php
    $file_name = basename(htmlspecialchars($_SERVER['PHP_SELF']));
    $file_path = htmlspecialchars($_SERVER['PHP_SELF']);
    $scriptFile = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));

    // Check if the current file is in a section that uses base layout styles
    if (
        strpos($file_path, '/vouchers/') !== false || strpos($file_path, '\\vouchers\\') !== false ||
        strpos($file_path, '/utilities/') !== false || strpos($file_path, '\\utilities\\') !== false ||
        strpos($scriptFile, '/public/vouchers/') !== false || strpos($scriptFile, '/public/utilities/') !== false
    ) {
        asset_base_stylesheets($vtramsStylesHref, $vtramsStylesDir);
        asset_stylesheet($vtramsStylesHref . 'modern_filter_card.css', $vtramsStylesDir . '/modern_filter_card.css');
        asset_stylesheet($vtramsStylesHref . 'voucher_premium_modal.css', $vtramsStylesDir . '/voucher_premium_modal.css');
        asset_stylesheet($vtramsStylesHref . 'voucher_amount_stack.css', $vtramsStylesDir . '/voucher_amount_stack.css');
    } elseif ($file_name == 'upload.php') {
        asset_base_stylesheets($vtramsStylesHref, $vtramsStylesDir);
        asset_stylesheet($vtramsStylesHref . 'ustyle.css', $vtramsStylesDir . '/ustyle.css');
    }
    if ($file_name == 'devtool.php') {
        asset_base_stylesheets($vtramsStylesHref, $vtramsStylesDir);
    }
    ?>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <!--    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.4.1/dist/css/bootstrap.min.css" integrity="sha384-Vkoo8x4CGsO3+Hhxv8T/Q5PaXtkKtu6ug5TOeNV6gBiFeWPGFN9MuhOf23Q9Ifjh" crossorigin="anonymous">-->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/remixicon/4.1.0/remixicon.css" />
    <link rel="shortcut icon" href="../assets/icons/vtlogo.ico">
    <style id="main-loader-critical">
        html.page-loading #main {
            position: relative;
            min-height: 320px;
            overflow: hidden;
        }

        html.page-loading #main > * {
            visibility: hidden !important;
        }

        html.page-loading #main::before {
            content: "";
            position: absolute;
            inset: 1.25rem 1.5rem;
            border-radius: 12px;
            background: linear-gradient(90deg, #e8eaed 0%, #f3f4f6 45%, #e8eaed 90%);
            background-size: 200% 100%;
            animation: mainSkeletonShimmer 1.15s ease-in-out infinite;
            z-index: 2;
        }

        html.page-loading #main::after {
            content: "";
            position: absolute;
            left: 2rem;
            right: 40%;
            top: 2rem;
            height: 1.75rem;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.55);
            z-index: 3;
            pointer-events: none;
        }

        @keyframes mainSkeletonShimmer {
            0% {
                background-position: 100% 0;
            }

            100% {
                background-position: -100% 0;
            }
        }
    </style>
    <script <?php echo vtrams_csp_nonce_attr(); ?> src="<?php echo htmlspecialchars(asset_url('../../protected/js/main_content_loader.js', __DIR__ . '/../../protected/js/main_content_loader.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
    <script <?php echo vtrams_csp_nonce_attr(); ?> src="https://ajax.googleapis.com/ajax/libs/jquery/3.6.0/jquery.min.js"></script>
    <script <?php echo vtrams_csp_nonce_attr(); ?> src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<div class="overlay" id="header_overlay"></div>
<?php require '../../protected/core/components/notifications/custom_alert.php'; ?>
<?php require_once __DIR__ . '/../../protected/core/components/notifications/notification.inc.php'; ?>
<?php require_once __DIR__ . '/../../protected/core/components/notifications/notification_flash.inc.php'; ?>

<body>
    <?php asset_script('../../protected/js/table_loader.js', __DIR__ . '/../../protected/js/table_loader.js'); ?>
    <?php asset_script('../../protected/js/csp_dom_events.js', __DIR__ . '/../../protected/js/csp_dom_events.js'); ?>
    <div class="popup-form3" id="popupForm3">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p>Change Password</p>
                <i class="ri-close-fill close-icon" id="change_password_close"></i>
            </div>
            <form action="../../protected/handler/change_password_module/change_password_handler.php" class="f-container" method="post" id="myForm">
                <div class="box-body__container">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">New Password</label>
                                <input class="form-custom-input" type="text" name="new_password" id="new_password" value="" placeholder="New Password" required>
                            </div>
                            <div class="label-input__container">
                                <label for="">Confirm Password</label>
                                <input class="form-custom-input" type="text" name="confirm_password" id="confirm_password" value="" placeholder="Confirm Password" required>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn success transparent btn-save" name="change_password" type="submit">SAVE</button>
                        <button class="btn secondary transparent btn-close" id="change_password_close2" type="button">CANCEL</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <!--=============== SIDEBAR BACKGROUND ===============!-->
    <!--=============== HEADER ===============!-->
    <header class="header">
        <div class="header__container">
            <div class="menu-logo__container">
                <div class="header__toggle" id="header-toggle">
                    <i class="ri-menu-2-line"></i>
                </div>
                <div class="header-logo__container">
                    <a href="#" class="header__logo">
                        <img src="../assets/img/vtlogo2.png" alt="">
                    </a>
                    <p><?php echo htmlspecialchars($header_text, ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            </div>
            <div class="sidebar__account">
                <p id="time"></p>

                <?php if (!empty($header_can_view_sql_errors)): ?>
                <div class="header-sql-notify" id="headerSqlNotify">
                    <button type="button" class="header-sql-notify__trigger" id="headerSqlNotifyTrigger" aria-label="SQL error notifications" aria-haspopup="true" aria-expanded="false">
                        <i class="ri-error-warning-line" aria-hidden="true"></i>
                        <span class="header-sql-notify__badge<?= $header_sql_error_unread > 0 ? ' is-visible' : '' ?>" id="headerSqlNotifyBadge"><?php echo (int) $header_sql_error_unread; ?></span>
                    </button>
                    <div class="header-sql-notify__panel" id="headerSqlNotifyPanel" role="dialog" aria-label="SQL error notifications">
                        <div class="header-sql-notify__head">
                            <span>SQL Errors</span>
                            <span id="headerSqlNotifyCount"><?php echo (int) $header_sql_error_unread; ?> unviewed</span>
                        </div>
                        <?php if ($header_sql_error_preview === []): ?>
                            <div class="header-sql-notify__empty">No unviewed SQL errors.</div>
                        <?php else: ?>
                            <?php foreach ($header_sql_error_preview as $sqlLog): ?>
                                <div class="header-sql-notify__item">
                                    <div class="header-sql-notify__type"><?php echo htmlspecialchars((string) ($sqlLog['error_type'] ?? 'SQL error'), ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="header-sql-notify__meta">
                                        <?php echo htmlspecialchars((string) ($sqlLog['user_name'] ?? 'Unknown user'), ENT_QUOTES, 'UTF-8'); ?>
                                        · <?php echo htmlspecialchars((string) ($sqlLog['handler'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                                        <br><?php echo htmlspecialchars((string) ($sqlLog['triggered_at'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <div class="header-sql-notify__foot">
                            <a href="<?php echo $vtramsPageHref('sql_error_logs.php'); ?>">Open SQL error logs</a>
                        </div>
                    </div>
                </div>
                <script <?php echo vtrams_csp_nonce_attr(); ?>>
                    (function () {
                        var trigger = document.getElementById('headerSqlNotifyTrigger');
                        var panel = document.getElementById('headerSqlNotifyPanel');
                        var badge = document.getElementById('headerSqlNotifyBadge');
                        var countEl = document.getElementById('headerSqlNotifyCount');
                        if (!trigger || !panel) return;
                        var marked = false;
                        function closePanel() {
                            trigger.classList.remove('is-open');
                            panel.classList.remove('is-open');
                            trigger.setAttribute('aria-expanded', 'false');
                        }
                        function markViewed() {
                            if (marked) return;
                            marked = true;
                            var body = new URLSearchParams();
                            body.set('action', 'mark_viewed');
                            body.set('token', <?php echo json_encode((string) ($_SESSION['token'] ?? ''), JSON_UNESCAPED_UNICODE); ?>);
                            fetch(<?php echo json_encode((function_exists('redirect_base_url') ? redirect_base_url() : '/vtrams') . '/protected/handler/sql_error_logs_module/sql_error_logs_handler.php', JSON_UNESCAPED_SLASHES); ?>, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: body.toString(),
                                credentials: 'same-origin'
                            }).then(function (res) { return res.json(); }).then(function (data) {
                                if (!data || !data.ok) return;
                                if (badge) {
                                    badge.textContent = '0';
                                    badge.classList.remove('is-visible');
                                }
                                if (countEl) countEl.textContent = '0 unviewed';
                            }).catch(function () {});
                        }
                        trigger.addEventListener('click', function (e) {
                            e.stopPropagation();
                            var open = panel.classList.contains('is-open');
                            if (open) {
                                closePanel();
                                return;
                            }
                            trigger.classList.add('is-open');
                            panel.classList.add('is-open');
                            trigger.setAttribute('aria-expanded', 'true');
                            markViewed();
                        });
                        document.addEventListener('click', function (e) {
                            if (!document.getElementById('headerSqlNotify').contains(e.target)) {
                                closePanel();
                            }
                        });
                    })();
                </script>
                <?php endif; ?>

                <div class="header-user-menu">
                    <button type="button" class="header-user-menu__trigger" id="target_select" aria-label="Account menu" aria-haspopup="menu" aria-expanded="false">
                        <img src="../assets/img/denr.png" alt="" class="header-user-menu__avatar">
                        <span class="header-user-menu__name"><?php echo htmlspecialchars((string) $_SESSION["logged_user_emp_name"], ENT_QUOTES, 'UTF-8'); ?></span>
                        <i class="ri-arrow-down-s-line header-user-menu__chevron" aria-hidden="true"></i>
                    </button>
                    <ul class="header-user-menu__dropdown" id="select" role="menu">
                        <li role="menuitem" data-value="2" id="test_click" data-click="changePassword"><i class="ri-shield-keyhole-line" aria-hidden="true"></i><span>Password</span></li>
                        <li class="header-user-menu__divider" aria-hidden="true"></li>
                        <li role="menuitem" data-value="3" data-alert-message="Are you sure to logout?" data-alert-code="logout"><i class="ri-logout-box-r-line" aria-hidden="true"></i><span>Logout</span></li>
                    </ul>
                    <script <?php echo vtrams_csp_nonce_attr(); ?>>
                        function callCD(param) {
                            var xhr = new XMLHttpRequest();
                            var url = '../../protected/change_type.php?param=' + encodeURIComponent(param);
                            xhr.open('GET', url, true);
                            xhr.send(null);
                            xhr.onload = function() {
                                if (xhr.status === 200 && param === "vouchers") {
                                    window.location.href = <?php echo json_encode(public_page_url('voucher.php'), JSON_UNESCAPED_SLASHES); ?>;
                                }
                            };
                        }
                    </script>
                </div>
            </div>
        </div>
    </header>
    <!--=============== SIDEBAR ===============!-->
    <div class="sidebar" id="sidebar">
        <nav class="sidebar__container">
            <div class="sidebar__content">
                <?php if (!empty($_SESSION["change_type"]) and $_SESSION["change_type"] === "vouchers") : ?>
                    <div id="tab2">
                        <?php
                        $can_view_voucher_overview_pages = AccessControl::canAccessVoucherOverviewPages();
                        $can_view_dashboard = AccessControl::canAccessOverviewReports();
                        $can_view_system_utilities = AccessControl::canAccessSystemUtilities();
                        $can_view_designations = $can_view_system_utilities;
                        $can_view_performance = AccessControl::canAccessExtended();
                        $can_view_processing = AccessControl::canAccessVoucherProcessingPages();
                        $can_view_returned_liaison = AccessControl::canAccessLiaisonReturnedVouchers();
                        $can_view_retract_approvals = AccessControl::canAccessRetractApprovals();
                        $can_view_sql_error_logs = AccessControl::canAccessSqlErrorLogs();

                        $show_general_section = (
                            $can_view_voucher_overview_pages
                            || $can_view_dashboard
                            || $can_view_system_utilities
                            || $can_view_performance
                        );
                        $show_system_admin_section = (
                            $can_view_system_utilities
                            || $can_view_designations
                            || $can_view_retract_approvals
                            || $can_view_sql_error_logs
                        );
                        ?>

                        <?php if ($_SESSION['acl'] >= 999) : ?>
                            <div class='sidebar__content cs2'>
                                <h3 class='sidebar__title'>
                                    <span>Tools</span>
                                </h3>
                                <div class='sidebar__list'>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('devtool.php'); ?>" class='sidebar__link'>
                                            <i class='ri-team-line'></i>
                                            <span class='sidebar__link-name'>Users</span>
                                            <span class='sidebar__link-floating'>Users</span>
                                        </a>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($show_system_admin_section): ?>
                            <div class="sidebar__content">
                                <h3 class="sidebar__title">
                                    <span>System Admin</span>
                                </h3>
                                <div class="sidebar__list">
                                    <?php if ($can_view_system_utilities): ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('utilities.php'); ?>" class="sidebar__link">
                                                <i class="ri-file-user-line"></i>
                                                <span class="sidebar__link-name">Signatories</span>
                                                <span class="sidebar__link-floating">Signatories</span>
                                            </a>
                                        </div>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('types.php'); ?>" class="sidebar__link">
                                                <i class="ri-stack-line"></i>
                                                <span class="sidebar__link-name">Types</span>
                                                <span class="sidebar__link-floating">Types</span>
                                            </a>
                                        </div>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('checklist.php'); ?>" class="sidebar__link">
                                                <i class="ri-checkbox-multiple-line"></i>
                                                <span class="sidebar__link-name">Checklist</span>
                                                <span class="sidebar__link-floating">Checklist</span>
                                            </a>
                                        </div>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('routing.php'); ?>" class="sidebar__link">
                                                <i class="ri-route-line"></i>
                                                <span class="sidebar__link-name">Routing</span>
                                                <span class="sidebar__link-floating">Routing</span>
                                            </a>
                                        </div>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('uacs.php'); ?>" class="sidebar__link">
                                                <i class="ri-book-2-line"></i>
                                                <span class="sidebar__link-name">UACS Codes</span>
                                                <span class="sidebar__link-floating">UACS Codes</span>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($can_view_designations): ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('designations.php'); ?>" class="sidebar__link">
                                                <i class="ri-briefcase-line"></i>
                                                <span class="sidebar__link-name">Designations</span>
                                                <span class="sidebar__link-floating">Designations</span>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($can_view_system_utilities): ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('settings.php'); ?>" class="sidebar__link">
                                                <i class="ri-settings-3-line"></i>
                                                <span class="sidebar__link-name">Settings</span>
                                                <span class="sidebar__link-floating">Settings</span>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($can_view_retract_approvals): ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('voucher_retract_approvals.php'); ?>" class="sidebar__link">
                                                <i class="ri-file-reduce-line sidebar__link_incoming" id="vouchers_retract_approvals"></i>
                                                <span class="sidebar__link-name">Retract Approvals</span>
                                                <span class="sidebar__link-floating">Retract Approvals</span>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($can_view_sql_error_logs): ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('sql_error_logs.php'); ?>" class="sidebar__link">
                                                <i class="ri-bug-line sidebar__link_incoming" id="sql_error_logs_tab"></i>
                                                <span class="sidebar__link-name">SQL Error Logs</span>
                                                <span class="sidebar__link-floating">SQL Error Logs</span>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($show_general_section): ?>
                            <h3 class="sidebar__title">
                                <span>General</span>
                            </h3>
                            <div class="sidebar__list">
                                <?php if ($can_view_dashboard): ?>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('dashboard.php'); ?>" class="sidebar__link" id="button1">
                                            <i class="ri-dashboard-3-line"></i>
                                            <span class="sidebar__link-name">Dashboard</span>
                                            <span class="sidebar__link-floating">Dashboard</span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                                <?php if ($can_view_system_utilities): ?>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('dashboard_calculation_breakdown.php'); ?>" class="sidebar__link">
                                            <i class="ri-calculator-line"></i>
                                            <span class="sidebar__link-name">Calculation Breakdown</span>
                                            <span class="sidebar__link-floating">Calculation Breakdown</span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                                <?php if ($can_view_dashboard): ?>
                                    <div class="sidebar-link-container new_label_tab">
                                        <a href="<?php echo $vtramsPageHref('voucher_status_report.php'); ?>" class="sidebar__link">
                                            <i class="ri-file-chart-line"></i>
                                            <span class="sidebar__link-name">Status Report</span>
                                            <span class="sidebar__link-floating">Status Report</span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                                <?php if ($can_view_voucher_overview_pages): ?>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('voucher_status.php'); ?>" class="sidebar__link" id="button1">
                                            <i class="ri-pulse-line"></i>
                                            <span class="sidebar__link-name">Status</span>
                                            <span class="sidebar__link-floating">Status</span>
                                        </a>
                                    </div>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('voucher_system_logs.php'); ?>" class="sidebar__link">
                                            <i class="ri-map-pin-time-line"></i>
                                            <span class="sidebar__link-name">Tracking</span>
                                            <span class="sidebar__link-floating">Tracking</span>
                                        </a>
                                    </div>
                                <?php endif; ?>

                                <?php if ($can_view_performance): ?>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('voucher_performance.php'); ?>" class="sidebar__link">
                                            <i class="ri-speed-up-line"></i>
                                            <span class="sidebar__link-name">Performance</span>
                                            <span class="sidebar__link-floating">Performance</span>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class='sidebar__content'>
                            <h3 class='sidebar__title'>
                                <span>Vouchers</span>
                            </h3>
                            <div class='sidebar__list'>
                                <div class="sidebar-link-container">
                                    <a href="<?php echo $vtramsPageHref('voucher.php'); ?>" class='sidebar__link'>
                                        <i class='ri-file-add-line sidebar__link_incoming' id='vouchers_pending'></i>
                                        <span class='sidebar__link-name'>Voucher</span>
                                        <span class='sidebar__link-floating'>Voucher</span>
                                    </a>
                                </div>
                                <div class="sidebar-link-container">
                                    <a href="<?php echo $vtramsPageHref('voucher_encoded.php'); ?>" class='sidebar__link'>
                                        <i class='ri-file-check-line sidebar__link_incoming'></i>
                                        <span class='sidebar__link-name'>Encoded</span>
                                        <span class='sidebar__link-floating'>Encoded</span>
                                    </a>
                                </div>
                                <?php if (AccessControl::canAccessVoucherWorkflowPages()) : ?>
                                    <?php if ($can_view_processing) : ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('voucher_incoming.php'); ?>" class='sidebar__link'>
                                                <i class='ri-inbox-archive-line sidebar__link_incoming' id='vouchers_incoming'></i>
                                                <span class='sidebar__link-name'>Incoming</span>
                                                <span class='sidebar__link-floating'>Incoming</span>
                                            </a>
                                        </div>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('voucher_forwarding.php'); ?>" class='sidebar__link' id='button1'>
                                                <i class='ri-loop-left-line sidebar__link_incoming' id='vouchers_forwarding'></i>
                                                <span class='sidebar__link-name'>Processing</span>
                                                <span class='sidebar__link-floating'>Processing</span>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                    <div class="sidebar-link-container">
                                        <a href="<?php echo $vtramsPageHref('voucher_sent.php'); ?>" class='sidebar__link'>
                                            <i class='ri-send-plane-2-line sidebar__link_incoming' id='vouchers_sent'></i>
                                            <span class='sidebar__link-name'>Forwarded</span>
                                            <span class='sidebar__link-floating'>Forwarded</span>
                                        </a>
                                    </div>
                                    <?php if (AccessControl::canAccessVoucherArchives()) : ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('voucher_archives.php'); ?>" class="sidebar__link">
                                                <i class="ri-archive-line"></i>
                                                <span class="sidebar__link-name">Processed</span>
                                                <span class="sidebar__link-floating">Processed</span>
                                            </a>
                                        </div>
                                    <?php endif ?>
                                    <?php if ($can_view_returned_liaison) : ?>
                                        <div class="sidebar-link-container">
                                            <a href="<?php echo $vtramsPageHref('voucher_returned_liaison.php'); ?>" class="sidebar__link">
                                                <i class="ri-arrow-go-back-line"></i>
                                                <span class="sidebar__link-name">Returned Vouchers</span>
                                                <span class="sidebar__link-floating">Returned Vouchers</span>
                                            </a>
                                        </div>
                                    <?php endif ?>
                            </div>
                        <?php endif ?>
                        </div>
                    </div>
                <?php endif; ?>
                <h3 class="sidebar__title">
                    <span>Others</span>
                </h3>
                <!--=============== SECOND LIST ===============!-->
                <div class="sidebar__list">
                    <?php if ($can_view_system_utilities): ?>
                        <div class="sidebar-link-container">
                            <a href="<?php echo $vtramsPageHref('auditing.php'); ?>" class='sidebar__link'>
                                <i class='ri-file-shield-2-line'></i>
                                <span class='sidebar__link-name'>Auditing</span>
                                <span class='sidebar__link-floating'>Auditing</span>
                            </a>
                        </div>
                    <?php endif; ?>
                    <div class="sidebar-link-container">
                        <a class="sidebar__link" href="#" data-alert-message="Are you sure to logout?" data-alert-code="logout">
                            <i class="ri-logout-circle-line"></i>
                            <span class="sidebar__link-name">Logout</span>
                            <span class="sidebar__link-floating">Logout</span>
                        </a>
                    </div>
                </div>
            </div>
        </nav>
    </div>

    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        window.addEventListener('load', function() {
            const activeElement = document.querySelector('.active');
            if (activeElement) {
                activeElement.scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
            }
        });
    </script>

    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        $(document).ready(function() {
            function fetchPHPPage() {
                $.ajax({
                    url: window.location.pathname + window.location.search,
                    method: 'GET',
                    success: function(response) {},
                    error: function(xhr, status, error) {
                        console.error('Error:', error);
                    }
                });
            }

            // Run fetchPHPPage every 2 seconds
            setInterval(fetchPHPPage, 2000);
        });
    </script>

    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        // Get the current URL
        let currentUrl = window.location.href;

        // Get the page or file name
        let pathname = new URL(currentUrl).pathname;
        let fileName = pathname.split('/').pop();

        // Get all elements with the class 'sidebar__link'
        var elements = document.getElementsByClassName('sidebar__link');

        // Iterate through each element
        for (var i = 0; i < elements.length; i++) {
            var href = elements[i].href; // Get the href attribute of the current element

            // Check if the href contains the target PHP file name
            if (href.includes(fileName)) {
                // Add class to the parent div with class 'sidebar-link-container'
                var parentDiv = elements[i].closest('.sidebar-link-container');
                if (parentDiv) {
                    parentDiv.classList.add('active');
                }
            } else {
                // Optional: Remove class from parent div if it doesn't match
                var parentDiv = elements[i].closest('.sidebar-link-container');
                if (parentDiv) {
                    parentDiv.classList.remove('active');
                }
            }
        }
    </script>


    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        function confirmLogout() {
            var confirmation = confirm("Are you sure to logout?")
            if (confirmation) {
                window.location.href = <?php
                                        require_once __DIR__ . '/../../protected/core/components/redirects/redirect_config.inc.php';
                                        echo json_encode(redirect_base_url() . '/protected/core/components/security/logout_handler.inc.php', JSON_UNESCAPED_SLASHES);
                                        ?>;
                document.getElementById("user-options").selectedIndex = 0;
            } else {
                document.getElementById("user-options").selectedIndex = 0;
            }
        }
    </script>
    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        function changePassword() {
            function openPopup_header() {
                document.getElementById("popupForm3").style.display = "block";
                document.getElementById("popupForm3").style.animation = "slideIn 0.5s ease"
                document.getElementById("header_overlay").style.display = "block";
            }
            openPopup_header();

            function closePopup_header() {
                document.getElementById("popupForm3").style.display = "none";
                document.getElementById("header_overlay").style.display = "none";
            }

            if (document.getElementById("header_overlay")) {
                document.getElementById("header_overlay").addEventListener("click", closePopup_header);
            }

            if (document.getElementById('change_password_close')) {
                document.getElementById("change_password_close").addEventListener("click", closePopup_header);
            }
            if (document.getElementById('change_password_close2')) {
                document.getElementById("change_password_close2").addEventListener("click", closePopup_header);
            }
        }
    </script>

    <!-- NOTIFICATIONS (voucher only) -->

    <?php $rowCount6 = $header_voucher_pending_count; ?>
    <?php if (!empty($rowCount6)) { ?>
        <script <?php echo vtrams_csp_nonce_attr(); ?>>
            // Create a style element
            var style = document.createElement('style');

            var count = <?php echo json_encode($rowCount6); ?>;
            // Define the CSS rule with the content for the :after pseudo-element
            var css = '#vouchers_pending:after { display: inline-block; content: "' + count + '"; }';

            // Add the CSS rule to the style element
            style.appendChild(document.createTextNode(css));

            // Insert the style element into the document head
            document.head.appendChild(style);
        </script>
    <?php } ?>


    <?php $rowCount7 = $header_voucher_incoming_count; ?>
    <?php if (!empty($rowCount7)) { ?>
        <script <?php echo vtrams_csp_nonce_attr(); ?>>
            // Create a style element
            var style = document.createElement('style');

            var count = <?php echo json_encode($rowCount7); ?>;
            // Define the CSS rule with the content for the :after pseudo-element
            var css = '#vouchers_incoming:after { display: inline-block; content: "' + count + '"; }';
            var css2 = '#target_select:after { display: inline-block; content: "' + count + '"; }';

            // Add the CSS rule to the style element
            style.appendChild(document.createTextNode(css));
            style.appendChild(document.createTextNode(css2));

            // Insert the style element into the document head
            document.head.appendChild(style);
        </script>
    <?php } ?>

    <?php $rowCount8 = $header_voucher_forwarding_count; ?>
    <?php if (!empty($rowCount8)) { ?>
        <script <?php echo vtrams_csp_nonce_attr(); ?>>
            // Create a style element
            var style = document.createElement('style');

            var count = <?php echo json_encode($rowCount8); ?>;
            // Define the CSS rule with the content for the :after pseudo-element
            var css = '#vouchers_forwarding:after { display: inline-block; content: "' + count + '"; }';

            // Add the CSS rule to the style element
            style.appendChild(document.createTextNode(css));

            // Insert the style element into the document head
            document.head.appendChild(style);
        </script>
    <?php } ?>

    <?php $rowCount9 = $header_voucher_sent_count; ?>
    <?php if (!empty($rowCount9)) { ?>
        <script <?php echo vtrams_csp_nonce_attr(); ?>>
            var style = document.createElement('style');
            var count = <?php echo json_encode($rowCount9); ?>;
            var css = '#vouchers_sent:after { display: inline-block; content: "' + count + '"; }';
            style.appendChild(document.createTextNode(css));
            document.head.appendChild(style);
        </script>
    <?php } ?>

    <?php $rowCountRetract = $header_retract_approval_count; ?>
    <?php if (!empty($rowCountRetract)) { ?>
        <script <?php echo vtrams_csp_nonce_attr(); ?>>
            var style = document.createElement('style');
            var count = <?php echo json_encode($rowCountRetract); ?>;
            var css = '#vouchers_retract_approvals:after { display: inline-block; content: "' + count + '"; }';
            style.appendChild(document.createTextNode(css));
            document.head.appendChild(style);
        </script>
    <?php } ?>

    <?php if (!empty($header_sql_error_unread)) { ?>
        <script <?php echo vtrams_csp_nonce_attr(); ?>>
            var style = document.createElement('style');
            var count = <?php echo json_encode((int) $header_sql_error_unread); ?>;
            var css = '#sql_error_logs_tab:after { display: inline-block; content: "' + count + '"; }';
            style.appendChild(document.createTextNode(css));
            document.head.appendChild(style);
        </script>
    <?php } ?>

    <script <?php echo vtrams_csp_nonce_attr(); ?>>
        var password = document.getElementById("new_password"),
            confirm_password = document.getElementById("confirm_password");

        function validatePassword() {
            if (password.value != confirm_password.value) {
                confirm_password.setCustomValidity("Passwords Don't Match");
            } else {
                confirm_password.setCustomValidity('');
            }
        }

        password.onchange = validatePassword;
        confirm_password.onkeyup = validatePassword;
    </script>