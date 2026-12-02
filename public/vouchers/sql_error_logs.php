<?php
include '../includes/header.php';
require_once __DIR__ . '/../../protected/core/components/helpers/audit_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/notifications/notification.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/sql_error_log_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/redirects/redirect_config.inc.php';

if (!AccessControl::canAccessSqlErrorLogs()) {
    echo '<script ' . vtrams_csp_nonce_attr() . '>window.location.href="' . htmlspecialchars(get_redirect_url('voucher'), ENT_QUOTES, 'UTF-8') . '";</script>';
    echo '<p>Redirecting...</p>';
    exit;
}

AuditHelper::logPageView('SQL Error Logs');
sql_error_logs_ensure_schema($pdo);

$filter = strtolower(trim((string) ($_GET['status'] ?? 'all')));
if (!in_array($filter, ['all', 'unviewed'], true)) {
    $filter = 'all';
}

$unreadCount = sql_error_logs_unread_count($pdo);
$logs = sql_error_logs_fetch($pdo, 200, $filter === 'unviewed');
$viewedBy = (string) ($_SESSION['logged_user_emp_name'] ?? 'System Admin');
sql_error_logs_mark_viewed($pdo, $viewedBy);
$now = date('Y-m-d H:i:s');
foreach ($logs as &$row) {
    if (empty($row['viewed_at'])) {
        $row['viewed_at'] = $now;
        $row['viewed_by'] = $viewedBy;
    }
}
unset($row);
?>
<style>
    .sql-error-type {
        display: inline-block;
        padding: 3px 8px;
        border-radius: 999px;
        background: #fee2e2;
        color: #991b1b;
        font-size: 12px;
        font-weight: 600;
        white-space: nowrap;
    }
    .sql-error-message {
        max-width: 420px;
        white-space: pre-wrap;
        word-break: break-word;
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        font-size: 12px;
        color: #334155;
    }
    .sql-error-handler {
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        font-size: 12px;
        word-break: break-all;
        max-width: 240px;
    }
</style>
<div class="main main--voucher-dashboard" id="main">
    <header class="voucher-dashboard-header">
        <div>
            <h1 class="voucher-dashboard-title">SQL Error Logs</h1>
            <p style="color: rgb(75 85 99 / 0.9); margin: 0.25rem 0 0;">
                Database errors stay listed until a System Admin opens this page or the SQL Errors notification in the header.
            </p>
        </div>
    </header>

    <div class="voucher-card status-report-stats-card" style="margin-bottom: 16px;">
        <div class="status-report-stats">
            <div class="status-report-stat">
                <span class="status-report-stat__label">Unviewed before this visit</span>
                <strong class="status-report-stat__value"><?php echo (int) $unreadCount; ?></strong>
            </div>
            <div class="status-report-stat">
                <span class="status-report-stat__label">Rows shown</span>
                <strong class="status-report-stat__value"><?php echo count($logs); ?></strong>
            </div>
        </div>
    </div>

    <section class="status-report-filter-bar">
        <form method="GET" action="" class="status-report-filter-bar__form">
            <div class="status-report-filter-bar__field">
                <label for="sqlErrorStatus">Show</label>
                <select id="sqlErrorStatus" name="status" data-submit-on-change>
                    <option value="all"<?= $filter === 'all' ? ' selected' : '' ?>>All logged errors</option>
                    <option value="unviewed"<?= $filter === 'unviewed' ? ' selected' : '' ?>>Unviewed only</option>
                </select>
            </div>
        </form>
    </section>

    <div class="voucher-card voucher-card--table status-report-table-card">
        <div class="status-report-table-head">
            <h2 class="voucher-card-title" style="margin:0;">Logged SQL errors</h2>
        </div>
        <style><?php include __DIR__ . '/status_report_styles.inc.php'; ?></style>
        <div class="content-wrapper status-report-table-wrap">
            <table class="table content_table content_table--dashboard" id="sqlErrorLogsTable">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>User</th>
                        <th>Handler</th>
                        <th>Type</th>
                        <th>SQLSTATE</th>
                        <th>Message</th>
                        <th>Viewed</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($logs === []): ?>
                        <tr>
                            <td colspan="7">No SQL errors have been logged.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $row): ?>
                            <tr>
                                <td><?= htmlspecialchars((string) ($row['triggered_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?= htmlspecialchars((string) ($row['user_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (trim((string) ($row['user_udc'] ?? '')) !== ''): ?>
                                        <br><small><?= htmlspecialchars((string) $row['user_udc'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="sql-error-handler"><?= htmlspecialchars((string) ($row['handler'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><span class="sql-error-type"><?= htmlspecialchars((string) ($row['error_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= htmlspecialchars(trim((string) ($row['sql_state'] ?? '') . ' ' . (string) ($row['driver_code'] ?? '')), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="sql-error-message"><?= htmlspecialchars((string) ($row['error_message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if (!empty($row['viewed_at'])): ?>
                                        <?= htmlspecialchars((string) $row['viewed_at'], ENT_QUOTES, 'UTF-8') ?>
                                        <?php if (!empty($row['viewed_by'])): ?>
                                            <br><small><?= htmlspecialchars((string) $row['viewed_by'], ENT_QUOTES, 'UTF-8') ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        Unviewed
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php include '../includes/footer.php'; ?>
