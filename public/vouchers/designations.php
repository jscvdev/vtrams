<?php
include('../includes/header.php');
require_once __DIR__ . '/../../protected/core/components/helpers/audit_helper.inc.php';
AuditHelper::logPageView('Designations');

if (!AccessControl::canAccessSystemUtilities()) {
    echo "<script " . vtrams_csp_nonce_attr() . ">process_functionAlert('Access denied!', 'dashboard_redirect')</script>";
    die();
}
include('../../protected/core/components/notifications/err_handler_custom_alert.php');
require_once __DIR__ . '/../../protected/core/components/notifications/custom_alert.php';
require_once __DIR__ . '/../../protected/core/components/notifications/notification.inc.php';
require_once __DIR__ . '/../../protected/core/components/security/filter_input.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/cursor_pagination_helper.php';

if (isset($_SESSION['designation_success'])) {
    echo "<script " . vtrams_csp_nonce_attr() . ">err_handler_functionAlert('" . addslashes($_SESSION['designation_success']) . "', 'designation_success')</script>";
    unset($_SESSION['designation_success']);
}
if (isset($_SESSION['designation_error'])) {
    echo "<script " . vtrams_csp_nonce_attr() . ">err_handler_functionAlert('" . addslashes($_SESSION['designation_error']) . "', 'designation_err')</script>";
    unset($_SESSION['designation_error']);
}

$rawQ = (string) ($_GET['q'] ?? '');
$q = filterInput($rawQ);
$invalidSearch = (trim($rawQ) !== '' && $q === '');
$rowsPerPage = clamp_int($_GET['rowsPerPage'] ?? null, 1, 50, 50);
$maxBrowse = 100;

$searchSql = '';
$searchParams = [];
if (!$invalidSearch && $q !== '') {
    $pat = '%' . $q . '%';
    $searchSql = ' WHERE (`designation` LIKE :sq0 OR `designated_udc` LIKE :sq1)';
    $searchParams[':sq0'] = [$pat, PDO::PARAM_STR];
    $searchParams[':sq1'] = [$pat, PDO::PARAM_STR];
}

if ($invalidSearch) {
    $dbCount = 0;
} else {
    $document_status_queryCount = 'SELECT COUNT(*) AS total FROM designation_limit' . $searchSql;
    $document_status_statementCount = $pdo->prepare($document_status_queryCount);
    foreach ($searchParams as $k => $pair) {
        $document_status_statementCount->bindValue($k, $pair[0], $pair[1]);
    }
    $document_status_statementCount->execute();
    $dbCount = (int) $document_status_statementCount->fetch(PDO::FETCH_ASSOC)['total'];
}

$displayTotal = min($dbCount, $maxBrowse);
$totalPages = $displayTotal > 0 ? (int) ceil($displayTotal / $rowsPerPage) : 1;
$currentPage = isset($_GET['page']) ? (int) $_GET['page'] : 1;
$currentPage = max(1, $currentPage);
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * $rowsPerPage;
$fetchLimit = $displayTotal > 0 ? min($rowsPerPage, max(0, $maxBrowse - $offset)) : 0;

$designation_limit_query = 'SELECT * FROM designation_limit' . ($searchSql !== '' ? $searchSql : '') . ' ORDER BY id ASC LIMIT :lim OFFSET :off';
$fetch_designation_limit = $pdo->prepare($designation_limit_query);
foreach ($searchParams as $k => $pair) {
    $fetch_designation_limit->bindValue($k, $pair[0], $pair[1]);
}
$fetch_designation_limit->bindValue(':lim', $fetchLimit, PDO::PARAM_INT);
$fetch_designation_limit->bindValue(':off', $offset, PDO::PARAM_INT);
$fetch_designation_limit->execute();

$totalRows = $displayTotal;
$qsDesignations = $rawQ !== '' ? ('&q=' . rawurlencode($rawQ)) : '';

// Check if designated_office and visibility columns exist (for older DBs)
$has_extra_columns = false;
try {
    $check = $pdo->query("SELECT designation, designated_office, visibility FROM designation_limit LIMIT 1");
    $has_extra_columns = true;
} catch (PDOException $e) {
    // Columns may not exist
}
?>
<link rel="stylesheet" href="../styles/css/ppop.css">
<style>
    .hidden-on-add {
        display: none;
    }
</style>
<?php require __DIR__ . '/../utilities/partials/list_filter_styles.php'; ?>
<?php require __DIR__ . '/partials/directory_table.php'; ?>
<div class="main main--voucher-dashboard util-premium-page des-page dir-page" id="main">
    <div class="dir-toolbar">
    <header class="voucher-dashboard-header">
        <div class="voucher-dashboard-header__text">
            <h1 class="voucher-dashboard-title">Designations</h1>
            <p class="voucher-dashboard-subtitle">Manage designation limits, UDC assignments, and office visibility for voucher routing.</p>
        </div>
        <div class="voucher-dashboard-header__actions">
            <button type="button" class="dir-add-btn popupForm-add" id="btn_add_designation">
                <i class="ri-add-line" aria-hidden="true"></i> Add designation
            </button>
        </div>
    </header>
    <form method="GET" action="" id="designationsFilterForm" class="dir-filter-grid" data-prevent-submit>
        <div class="dir-field dir-field--search">
            <label for="filterInput">Search</label>
            <div class="dir-search">
                <i class="ri-search-line" aria-hidden="true"></i>
                <input type="text" id="filterInput" name="q" value="<?php echo htmlspecialchars($rawQ, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search designation or UDC" autocomplete="off">
            </div>
        </div>
        <?php if (trim($rawQ) !== ''): ?>
            <a class="dir-clear" href="designations.php">Clear</a>
        <?php endif; ?>
    </form>
    </div>

    <div class="popup-form voucher-premium-modal popup-form--compact" id="popupForm2">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p id="designation_form_title">Edit Designation</p>
                <i class="ri-close-fill close-icon" id="close_popup"></i>
            </div>
            <form action="" id="designation_form_container" class="f-container" method="post">
                <input type="hidden" name="designation_id" id="designation_id" value="">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="designation_name">Designation</label>
                                <input type="text" class="form-custom-input" name="designation" id="designation_name" placeholder="Designation name" required>
                            </div>
                            <div class="label-input__container hidden-on-add">
                                <label for="designated_udc">Designated UDC</label>
                                <input type="text" class="form-custom-input" name="designated_udc" id="designated_udc" placeholder="User designation code(s)">
                            </div>
                            <div class="label-input__container hidden-on-add">
                                <label for="current_designated">Current Designated</label>
                                <input type="number" class="form-custom-input" name="current_designated" id="current_designated" placeholder="0" min="0" value="0">
                            </div>
                            <div class="label-input__container">
                                <label for="max_designated">Max Designated</label>
                                <input type="number" class="form-custom-input" name="max_designated" id="max_designated" placeholder="0" min="0" value="0" required>
                            </div>
                            <?php if ($has_extra_columns) : ?>
                                <div class="label-input__container hidden-on-add">
                                    <label for="designated_office">Designated Office</label>
                                    <input type="text" class="form-custom-input" name="designated_office" id="designated_office" placeholder="Comma-separated offices">
                                </div>
                                <div class="label-input__container hidden-on-add">
                                    <label for="visibility">Visibility</label>
                                    <select class="form-custom-input" name="visibility" id="visibility">
                                        <option value="1">Visible (1)</option>
                                        <option value="0">Hidden (0)</option>
                                    </select>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn transparent success btn-designation-save" name="edit_designation" type="submit">SAVE</button>
                        <button class="btn secondary transparent" id="close_popup2" type="button">CANCEL</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="overlay voucher-premium-overlay" id="overlay"></div>
    <?php $designationCols = $has_extra_columns ? 7 : 5; ?>
    <div class="voucher-card voucher-card--table dir-table-card">
        <div class="content-wrapper content-wrapper--flush dir-table-scroll">
            <table class="table dir-table" id="my-Table">
                <thead>
                    <tr>
                        <th>Designation</th>
                        <th>Designated UDC</th>
                        <?php if ($has_extra_columns) : ?><th>Office</th><?php endif; ?>
                        <th>Current</th>
                        <th>Max</th>
                        <?php if ($has_extra_columns) : ?><th>Visibility</th><?php endif; ?>
                        <th class="dir-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $hasDesignationRows = false;
                    while ($row = $fetch_designation_limit->fetch(PDO::FETCH_ASSOC)) :
                        $hasDesignationRows = true;
                        $designationName = trim((string) ($row['designation'] ?? ''));
                        $udcRaw = trim((string) ($row['designated_udc'] ?? ''));
                        $udcParts = $udcRaw === '' ? [] : array_map('trim', explode(',', $udcRaw));
                        $officeRaw = trim((string) ($row['designated_office'] ?? ''));
                        $officeShort = $officeRaw;
                        if (strlen($officeRaw) > 50) {
                            $officeShort = substr($officeRaw, 0, 50) . '...';
                        }
                        $currentCount = (string) ($row['current_designated'] ?? '');
                        $maxCount = (string) ($row['max_designated'] ?? '');
                        $visibilityRaw = (string) ($row['visibility'] ?? '1');
                        $isVisible = $visibilityRaw === '' || $visibilityRaw === '1';
                    ?>
                        <tr>
                            <td>
                                <div class="dir-person">
                                    <span class="dir-avatar" style="<?php echo dir_avatar_style($designationName); ?>"><?php echo dir_h(dir_initials($designationName)); ?></span>
                                    <span class="dir-person__text">
                                        <span class="dir-person__name"><?php echo $designationName !== '' ? dir_h($designationName) : 'Untitled'; ?></span>
                                    </span>
                                </div>
                                <span class="dir-hidden" data-label="id"><?php echo dir_h($row['id'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="designation"><?php echo dir_h($designationName); ?></span>
                                <span class="dir-hidden" data-label="designated_udc"><?php echo dir_h($udcRaw); ?></span>
                                <span class="dir-hidden" data-label="current_designated"><?php echo dir_h($currentCount); ?></span>
                                <span class="dir-hidden" data-label="max_designated"><?php echo dir_h($maxCount); ?></span>
                                <span class="dir-hidden" data-label="designated_office_raw"><?php echo dir_h($officeRaw); ?></span>
                                <span class="dir-hidden" data-label="visibility_raw"><?php echo dir_h($visibilityRaw === '' ? '1' : $visibilityRaw); ?></span>
                            </td>
                            <td><?php echo dir_pills($udcParts); ?></td>
                            <?php if ($has_extra_columns) : ?>
                                <td title="<?php echo dir_h($officeRaw); ?>"><?php echo dir_text($officeShort); ?></td>
                            <?php endif; ?>
                            <td class="dir-mono"><?php echo dir_text($currentCount); ?></td>
                            <td class="dir-mono"><?php echo dir_text($maxCount); ?></td>
                            <?php if ($has_extra_columns) : ?>
                                <td>
                                    <span class="dir-status <?php echo $isVisible ? 'dir-status--active' : 'dir-status--muted'; ?>">
                                        <?php echo $isVisible ? 'Visible' : 'Hidden'; ?>
                                    </span>
                                </td>
                            <?php endif; ?>
                            <td class="dir-col-actions">
                                <div class="dir-actions">
                                    <button class="dir-action btn-target popupForm-edit_user" type="button" id="btn_edit_designation" title="Edit" aria-label="Edit designation">
                                        <i class="ri-pencil-line" aria-hidden="true"></i>
                                    </button>
                                    <a data-confirm-nav="Are you sure you want to delete this designation?"
                                        href="../../protected/handler/designation_module/delete_designation_handler.inc.php?deleteid=<?php echo (int) $row['id']; ?>"
                                        class="dir-action dir-action--danger" title="Delete" aria-label="Delete designation">
                                        <i class="ri-delete-bin-line" aria-hidden="true"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    <?php if (!$hasDesignationRows): ?>
                        <tr class="dir-empty">
                            <td colspan="<?php echo (int) $designationCols; ?>">No designations to display</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php dir_render_footer($currentPage, $totalPages, $rowsPerPage, $displayTotal, $qsDesignations); ?>
    </div>
</div>

<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/main.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/popscript.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    document.addEventListener('DOMContentLoaded', function() {
        var filterInput = document.getElementById('filterInput');
        if (filterInput) {
            var initial = String(filterInput.value || '');
            function applyFilterSearch() {
                var v = String(filterInput.value || '');
                if (v === initial) return;
                var u = new URL(window.location.href);
                u.searchParams.set('page', '1');
                var rowsEl = document.getElementById('dirRowsPerPage');
                u.searchParams.set('rowsPerPage', rowsEl ? rowsEl.value : (u.searchParams.get('rowsPerPage') || '50'));
                if (v === '') u.searchParams.delete('q');
                else u.searchParams.set('q', v);
                window.location.href = u.toString();
            }
            filterInput.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    applyFilterSearch();
                }
            });
        }
        var form = document.getElementById('designation_form_container');
        var formTitle = document.getElementById('designation_form_title');
        var hasExtraColumns = <?php echo $has_extra_columns ? 'true' : 'false'; ?>;

        // Handle Add button click
        document.getElementById('btn_add_designation').addEventListener('click', function() {
            formTitle.textContent = 'Add New Designation';
            form.setAttribute('action', '../../protected/handler/designation_module/add_designation_handler.php');
            document.querySelector('.btn-designation-save').setAttribute('name', 'add_designation');
            document.getElementById('designation_id').value = '';
            document.getElementById('designation_name').value = '';
            document.getElementById('designated_udc').value = '';
            document.getElementById('current_designated').value = '0';
            document.getElementById('max_designated').value = '0';
            if (hasExtraColumns) {
                document.getElementById('designated_office').value = '';
                document.getElementById('visibility').value = '1';
            }
            document.getElementById('designation_name').readOnly = false;
            document.querySelectorAll('.hidden-on-add').forEach(function(el) {
                el.style.display = 'none';
            });
        });

        // Handle Edit button clicks
        var buttons = document.querySelectorAll('.btn-target');
        buttons.forEach(function(button) {
            button.addEventListener('click', function() {
                var id = this.getAttribute('id');
                if (id === 'btn_edit_designation') {
                    var row = this.closest('tr');
                    formTitle.textContent = 'Edit Designation';
                    form.setAttribute('action', '../../protected/handler/designation_module/edit_designation_handler.php');
                    document.querySelector('.btn-designation-save').setAttribute('name', 'edit_designation');
                    document.getElementById('designation_id').value = row.querySelector('[data-label="id"]').textContent.trim();
                    document.getElementById('designation_name').value = row.querySelector('[data-label="designation"]').textContent.trim();
                    document.getElementById('designated_udc').value = row.querySelector('[data-label="designated_udc"]').textContent.trim();
                    document.getElementById('current_designated').value = row.querySelector('[data-label="current_designated"]').textContent.trim() || '0';
                    document.getElementById('max_designated').value = row.querySelector('[data-label="max_designated"]').textContent.trim() || '0';
                    if (hasExtraColumns) {
                        var officeCell = row.querySelector('[data-label="designated_office_raw"]');
                        var visCell = row.querySelector('[data-label="visibility_raw"]');
                        document.getElementById('designated_office').value = officeCell ? officeCell.textContent.trim() : '';
                        document.getElementById('visibility').value = visCell ? visCell.textContent.trim() : '1';
                    }
                    document.getElementById('designation_name').readOnly = false;
                    document.querySelectorAll('.hidden-on-add').forEach(function(el) {
                        el.style.display = 'block';
                    });
                }
            });
        });
    });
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
            showNotify('No matching designations for your search.', 'warning', 2200);
        }
    });
</script>
<?php endif; ?>
</body>

</html>