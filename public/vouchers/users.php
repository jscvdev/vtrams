<?php
include('../includes/header.php');
require_once __DIR__ . '/../../protected/core/components/helpers/audit_helper.inc.php';
AuditHelper::logPageView('Developer Tool');
include('../../protected/handler/devtool_module/edit_user_module/edit_account_errhandler.inc.php');
include('../../protected/handler/devtool_module/add_user_module/add_user_errhandler.inc.php');
include('../../protected/core/components/notifications/err_handler_custom_alert.php');
require_once __DIR__ . '/../../protected/core/components/notifications/custom_alert.php';
require_once __DIR__ . '/../../protected/core/components/notifications/notification.inc.php';
require_once __DIR__ . '/../../protected/core/components/security/filter_input.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/cursor_pagination_helper.php';
check_update_account_errors();
check_add_user_errors();

$rawQ = (string) ($_GET['q'] ?? '');
$q = filterInput($rawQ);
$invalidSearch = (trim($rawQ) !== '' && $q === '');
$rawOffice = trim((string) ($_GET['office'] ?? ''));
$rawRole = trim((string) ($_GET['role'] ?? ''));
$blockStatus = trim((string) ($_GET['block'] ?? 'all'));
if (!in_array($blockStatus, ['all', 'active', 'blocked'], true)) {
    $blockStatus = 'all';
}
$rowsPerPage = clamp_int($_GET['rowsPerPage'] ?? null, 1, 50, 50);
$maxBrowse = 100;

$office_options_stmt = $pdo->query(
    "SELECT DISTINCT TRIM(office) AS office
     FROM user_group
     WHERE TRIM(COALESCE(office, '')) <> ''
     ORDER BY office ASC"
);
$office_options = $office_options_stmt
    ? array_values(array_filter(array_map('strval', array_column($office_options_stmt->fetchAll(PDO::FETCH_ASSOC), 'office'))))
    : [];

$fetch_designations_query = 'SELECT designation FROM designation_limit ORDER BY designation ASC';
$fetch_designations = $pdo->prepare($fetch_designations_query);
$fetch_designations->execute();
$designation_options = $fetch_designations->fetchAll(PDO::FETCH_COLUMN) ?: [];
$designation_options = array_values(array_filter(array_map('strval', $designation_options)));

$filterOffice = in_array($rawOffice, $office_options, true) ? $rawOffice : '';
$filterRole = in_array($rawRole, $designation_options, true) ? $rawRole : '';

$whereClauses = [];
$searchParams = [];
if (!$invalidSearch && $q !== '') {
    $pat = '%' . $q . '%';
    $cols = ['emp_id', 'emp_fn', 'emp_mi', 'emp_ln', 'office', 'section', 'division', 'designation', 'udc'];
    $parts = [];
    foreach ($cols as $i => $col) {
        $ph = ':sq' . $i;
        $parts[] = '`' . $col . '` LIKE ' . $ph;
        $searchParams[$ph] = [$pat, PDO::PARAM_STR];
    }
    $whereClauses[] = '(' . implode(' OR ', $parts) . ')';
}
if ($filterOffice !== '') {
    $whereClauses[] = 'TRIM(`office`) = :flt_office';
    $searchParams[':flt_office'] = [$filterOffice, PDO::PARAM_STR];
}
if ($filterRole !== '') {
    $whereClauses[] = '`designation` LIKE :flt_role';
    $searchParams[':flt_role'] = ['%' . $filterRole . '%', PDO::PARAM_STR];
}
if ($blockStatus === 'active') {
    $whereClauses[] = 'COALESCE(`is_blocked`, 0) = 0';
} elseif ($blockStatus === 'blocked') {
    $whereClauses[] = '`is_blocked` = 1';
}

$searchSql = $whereClauses ? (' WHERE ' . implode(' AND ', $whereClauses)) : '';
$isFiltered = (!$invalidSearch && $q !== '') || $filterOffice !== '' || $filterRole !== '' || $blockStatus !== 'all';

if ($invalidSearch) {
    $dbCount = 0;
} else {
    $document_status_queryCount = 'SELECT COUNT(*) AS total FROM user_group' . $searchSql;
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

$fetch_users_query = 'SELECT * FROM user_group' . $searchSql . ' ORDER BY id ASC LIMIT :lim OFFSET :off';
$fetch_users = $pdo->prepare($fetch_users_query);
foreach ($searchParams as $k => $pair) {
    $fetch_users->bindValue($k, $pair[0], $pair[1]);
}
$fetch_users->bindValue(':lim', $fetchLimit, PDO::PARAM_INT);
$fetch_users->bindValue(':off', $offset, PDO::PARAM_INT);
$fetch_users->execute();

$totalRows = $displayTotal;
$qsDevtoolParts = [];
if ($rawQ !== '') {
    $qsDevtoolParts[] = 'q=' . rawurlencode($rawQ);
}
if ($filterOffice !== '') {
    $qsDevtoolParts[] = 'office=' . rawurlencode($filterOffice);
}
if ($filterRole !== '') {
    $qsDevtoolParts[] = 'role=' . rawurlencode($filterRole);
}
if ($blockStatus !== 'all') {
    $qsDevtoolParts[] = 'block=' . rawurlencode($blockStatus);
}
$qsDevtool = $qsDevtoolParts ? ('&' . implode('&', $qsDevtoolParts)) : '';

$nextEmpId = '1';
try {
    $lastEmpIdStmt = $pdo->prepare("SELECT emp_id FROM user_group ORDER BY id DESC LIMIT 1");
    $lastEmpIdStmt->execute();
    $lastEmpIdRaw = $lastEmpIdStmt->fetchColumn();
    $lastEmpIdRaw = is_string($lastEmpIdRaw) ? trim($lastEmpIdRaw) : $lastEmpIdRaw;

    if ($lastEmpIdRaw === null || $lastEmpIdRaw === '') {
        $nextEmpId = '1';
    } elseif (preg_match('/^(.*?)(\d+)$/', (string)$lastEmpIdRaw, $m)) {
        $prefix = $m[1];
        $lastNumRaw = $m[2];
        $nextNum = ((int) $lastNumRaw) + 1;
        $nextEmpId = $prefix . str_pad((string) $nextNum, strlen($lastNumRaw), '0', STR_PAD_LEFT);
    } elseif (is_numeric($lastEmpIdRaw)) {
        $nextEmpId = (string) (((int) $lastEmpIdRaw) + 1);
    } else {
        // Fallback: best-effort increment for non-numeric formats.
        $nextEmpId = (string) (((int) $lastEmpIdRaw) + 1);
    }
} catch (Exception $e) {
    // Keep default $nextEmpId = '1'
}

require_once __DIR__ . '/../../protected/core/components/helpers/udc_generator_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/utilities_emp_tag_helper.inc.php';
require_once __DIR__ . '/../../protected/core/components/helpers/user_login_security_helper.inc.php';
$nextUdc = '';
try {
    $nextUdc = generate_unique_udc($pdo);
} catch (Exception $e) {
    // Handler regenerates on submit if empty
}

utilities_emp_tag_ensure_schema($pdo);
user_login_ensure_schema($pdo);
$emp_tag_options = utilities_emp_tag_fetch_active($pdo);
$default_emp_tag = utilities_emp_tag_default_value($pdo);
if (!$emp_tag_options) {
    foreach (utilities_emp_tag_builtin_defaults() as $row) {
        $emp_tag_options[] = [
            'tag_value' => $row['tag_value'],
            'uacs_code' => $row['uacs_code'],
            'is_default' => $row['is_default'],
        ];
    }
}

?>
<!--=============== MAIN ===============!-->
<link rel="stylesheet" href="../styles/css/ppop.css">
<?php require __DIR__ . '/partials/directory_table.php'; ?>
<div class="main main--dashboard dir-page" id="main">
    <div class="dir-toolbar">
    <header class="voucher-dashboard-header">
        <h1 class="voucher-dashboard-title">User Management</h1>
        <button type="button" class="dir-add-btn popupForm-add" id="btn_add_user">
            <i class="ri-add-line" aria-hidden="true"></i>
            Add user
        </button>
    </header>
    <form method="GET" action="" id="devtoolFilterForm" class="dir-filter-grid">
        <div class="dir-field dir-field--search">
            <label for="filterInput">Search</label>
            <div class="dir-search">
                <i class="ri-search-line" aria-hidden="true"></i>
                <input type="text" id="filterInput" name="q" value="<?php echo htmlspecialchars($rawQ, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search name or emp #" autocomplete="off">
            </div>
        </div>
        <div class="dir-field">
            <label for="filterOffice">Office</label>
            <select name="office" id="filterOffice">
                <option value=""<?php echo $filterOffice === '' ? ' selected' : ''; ?>>All offices</option>
                <?php foreach ($office_options as $officeOption): ?>
                    <option value="<?php echo htmlspecialchars($officeOption, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $filterOffice === $officeOption ? ' selected' : ''; ?>>
                        <?php echo htmlspecialchars($officeOption, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="dir-field">
            <label for="filterRole">Role</label>
            <select name="role" id="filterRole">
                <option value=""<?php echo $filterRole === '' ? ' selected' : ''; ?>>All roles</option>
                <?php foreach ($designation_options as $roleOption): ?>
                    <option value="<?php echo htmlspecialchars($roleOption, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $filterRole === $roleOption ? ' selected' : ''; ?>>
                        <?php echo htmlspecialchars($roleOption, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="dir-field">
            <label for="filterBlock">Status</label>
            <select name="block" id="filterBlock">
                <option value="all"<?php echo $blockStatus === 'all' ? ' selected' : ''; ?>>All</option>
                <option value="active"<?php echo $blockStatus === 'active' ? ' selected' : ''; ?>>Active</option>
                <option value="blocked"<?php echo $blockStatus === 'blocked' ? ' selected' : ''; ?>>Blocked</option>
            </select>
        </div>
        <?php if ($isFiltered): ?>
            <a class="dir-clear" href="users.php">Clear</a>
        <?php endif; ?>
        <button type="submit" class="dir-sr-only">Apply filters</button>
    </form>
    </div>

    <div class="popup-form voucher-premium-modal popup-form--compact" id="popupForm2">
        <div class="popupForm-box__container">
            <div class="popupForm-header__container">
                <p id="form_title">Edit User</p>
                <i class="ri-close-fill close-icon" id="close_popup"></i>
            </div>
            <form action="" id="account_form_container" class="f-container" method="post">
                <div class="box-body__container flex-row">
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Employee ID</label>
                                <input type="text" class="emp_id form-custom-input" name="emp_id" id="emp_id" value="<?php echo htmlspecialchars($nextEmpId, ENT_QUOTES, 'UTF-8'); ?>" placeholder="emp_id" readonly>
                            </div>
                            <div class="label-input__container">
                                <label for="">First Name</label>
                                <input type="text" class="emp_fn form-custom-input" name="emp_fn" placeholder="emp_fn">
                            </div>
                            <div class="label-input__container">
                                <label for="">Middle Initial (optional)</label>
                                <input type="text" class="emp_mi form-custom-input" name="emp_mi" placeholder="emp_mi">
                            </div>
                            <div class="label-input__container">
                                <label for="">Last Name</label>
                                <input type="text" class="emp_ln form-custom-input" name="emp_ln" placeholder="emp_ln">
                            </div>
                            <div class="label-input__container">
                                <label for="">Access Level</label>
                                <input type="text" class="acl form-custom-input" name="acl" placeholder="access level">
                            </div>
                            <div class="label-input__container dynamic_input_udc">
                                <label for="">UDC</label>
                                <input type="text" class="udc form-custom-input" name="udc" id="udc" value="<?php echo htmlspecialchars($nextUdc, ENT_QUOTES, 'UTF-8'); ?>" data-default-udc="<?php echo htmlspecialchars($nextUdc, ENT_QUOTES, 'UTF-8'); ?>" placeholder="user designation code" readonly>
                            </div>
                            <div class="label-input__container tag_input_container">
                                <label for="tag">Tag</label>
                                <select class="tag form-custom-input" name="tag" id="tag">
                                    <?php foreach ($emp_tag_options as $tagRow):
                                        $tagVal = (string) ($tagRow['tag_value'] ?? '');
                                        if ($tagVal === '') {
                                            continue;
                                        }
                                        $selected = $tagVal === $default_emp_tag ? ' selected' : '';
                                    ?>
                                        <option value="<?= htmlspecialchars($tagVal, ENT_QUOTES, 'UTF-8') ?>"<?= $selected ?>><?= htmlspecialchars($tagVal, ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="popupForm-body__container">
                        <div class="form-container">
                            <div class="label-input__container">
                                <label for="">Section/Unit</label>
                                <input type="text" class="section form-custom-input" name="section" placeholder="section">
                            </div>
                            <div class="label-input__container">
                                <label for="">Division</label>
                                <input type="text" class="division form-custom-input" name="division" placeholder="division">
                            </div>
                            <div class="label-input__container">
                                <label for="">Designation</label>
                                <!--                   <input multiple type="text" class="position" name="position" placeholder="section">-->
                                <select multiple class="designation form-custom-multi-input" name="designation[]" id="designation" data-change="check_selected">
                                    <?php foreach ($designation_options as $designationOption): ?>
                                        <option value="<?php echo htmlspecialchars($designationOption, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($designationOption, ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="label-input__container dynamic_input_office hidden_input">
                                <label for="">Office</label>
                                <input type="text" class="office form-custom-input" name="office" placeholder="office">
                            </div>

                            <?php
                            ?>
                            <div class="label-input__container">
                                <label for="">Password</label>
                                <input type="text" class="password form-custom-input" name="password" placeholder="password">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="popupForm-footer__container">
                    <div class="footer-button__container">
                        <button class="btn transparent success btn-dynamic" name="" type="submit">SAVE</button>
                        <button class="btn secondary transparent" id="close_popup2" type="button">CANCEL</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="overlay voucher-premium-overlay" id="overlay"></div>
    <div class="voucher-card voucher-card--table dir-table-card">
        <div class="content-wrapper dir-table-scroll">
            <table class="table dir-table" id="my-Table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Office</th>
                        <th>Section</th>
                        <th>Division</th>
                        <th>Designation</th>
                        <th>UDC</th>
                        <th>Tag</th>
                        <th>Access</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th class="dir-col-actions">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $hasUserRows = false;
                    while ($row = $fetch_users->fetch(PDO::FETCH_ASSOC)) :
                        $hasUserRows = true;
                        $fn = trim((string) ($row['emp_fn'] ?? ''));
                        $mi = trim((string) ($row['emp_mi'] ?? ''));
                        $ln = trim((string) ($row['emp_ln'] ?? ''));
                        $given = trim($fn . ($mi !== '' ? ' ' . $mi : ''));
                        if ($ln !== '' && $given !== '') {
                            $displayName = $ln . ', ' . $given;
                        } else {
                            $displayName = trim($ln . ' ' . $given);
                        }
                        if ($displayName === '') {
                            $displayName = 'Unnamed user';
                        }
                        $empId = (string) ($row['emp_id'] ?? '');
                        $isBlocked = (int) ($row['is_blocked'] ?? 0) === 1;
                        $designationRaw = trim((string) ($row['designation'] ?? ''));
                        $designationParts = $designationRaw === '' ? [] : array_map('trim', explode(',', $designationRaw));
                        $tagRaw = trim((string) ($row['emp_tag'] ?? ''));
                        $createdRaw = trim((string) ($row['created_at'] ?? ''));
                        $createdLabel = $createdRaw;
                        if ($createdRaw !== '') {
                            $createdTs = strtotime($createdRaw);
                            if ($createdTs !== false) {
                                $createdLabel = date('M j, Y', $createdTs);
                            }
                        }
                    ?>
                        <tr>
                            <td>
                                <div class="dir-person">
                                    <span class="dir-avatar" style="<?php echo dir_avatar_style($displayName . '|' . $empId); ?>"><?php echo dir_h(dir_initials($fn !== '' ? $fn : $displayName, $ln)); ?></span>
                                    <span class="dir-person__text">
                                        <span class="dir-person__name"><?php echo dir_h($displayName); ?></span>
                                        <span class="dir-person__meta"><?php echo $empId !== '' ? dir_h($empId) : '—'; ?></span>
                                    </span>
                                </div>
                                <span class="dir-hidden" data-label="id"><?php echo dir_h($row['id'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="emp_id"><?php echo dir_h($empId); ?></span>
                                <span class="dir-hidden" data-label="emp_fn"><?php echo dir_h($fn); ?></span>
                                <span class="dir-hidden" data-label="emp_mi"><?php echo dir_h($mi); ?></span>
                                <span class="dir-hidden" data-label="emp_ln"><?php echo dir_h($ln); ?></span>
                                <span class="dir-hidden" data-label="office"><?php echo dir_h($row['office'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="section"><?php echo dir_h($row['section'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="division"><?php echo dir_h($row['division'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="designation"><?php echo dir_h($designationRaw); ?></span>
                                <span class="dir-hidden" data-label="udc"><?php echo dir_h($row['udc'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="emp_tag"><?php echo dir_h($tagRaw); ?></span>
                                <span class="dir-hidden" data-label="acl"><?php echo dir_h($row['access_level'] ?? ''); ?></span>
                                <span class="dir-hidden" data-label="is_blocked"><?php echo $isBlocked ? '1' : '0'; ?></span>
                                <span class="dir-hidden" data-label="created_at"><?php echo dir_h($createdRaw); ?></span>
                                <span class="dir-hidden" data-label="password"><?php echo dir_h($row['password'] ?? ''); ?></span>
                            </td>
                            <td><?php echo dir_text($row['office'] ?? ''); ?></td>
                            <td><?php echo dir_text($row['section'] ?? ''); ?></td>
                            <td><?php echo dir_text($row['division'] ?? ''); ?></td>
                            <td><?php echo dir_pills($designationParts); ?></td>
                            <td class="dir-mono"><?php echo dir_text($row['udc'] ?? ''); ?></td>
                            <td><?php echo $tagRaw !== '' ? dir_pills([$tagRaw]) : dir_text(''); ?></td>
                            <td><?php echo dir_text($row['access_level'] ?? ''); ?></td>
                            <td>
                                <span class="dir-status <?php echo $isBlocked ? 'dir-status--blocked' : 'dir-status--active'; ?>">
                                    <?php echo $isBlocked ? 'Blocked' : 'Active'; ?>
                                </span>
                            </td>
                            <td><?php echo $createdLabel !== '' ? dir_h($createdLabel) : dir_text(''); ?></td>
                            <td class="dir-col-actions">
                                <div class="dir-actions">
                                    <button class="dir-action btn-target popupForm-edit_user" id="btn_edit" name="btn-edit" type="button" title="Edit" aria-label="Edit user">
                                        <i class="ri-pencil-line" aria-hidden="true"></i>
                                    </button>
                                    <?php if (!$isBlocked): ?>
                                        <a href="#"
                                            data-url="<?php echo '../../protected/handler/devtool_module/block_user_module/block_user_handler.inc.php?emp_id=' . rawurlencode($empId); ?>"
                                            class="dir-action dir-action--warn devtool-block-btn" title="Block" aria-label="Block user">
                                            <i class="ri-forbid-line" aria-hidden="true"></i>
                                        </a>
                                    <?php else: ?>
                                        <a href="#"
                                            data-url="<?php echo '../../protected/handler/devtool_module/unblock_user_module/unblock_user_handler.inc.php?emp_id=' . rawurlencode($empId); ?>"
                                            class="dir-action devtool-unblock-btn" title="Unblock" aria-label="Unblock user">
                                            <i class="ri-lock-unlock-line" aria-hidden="true"></i>
                                        </a>
                                    <?php endif; ?>
                                    <a data-confirm-nav="Are you sure to delete this user?"
                                        href="<?php echo '../../protected/handler/devtool_module/delete_user_module/delete_user_handler.inc.php?deleteid=' . rawurlencode($empId); ?>"
                                        class="dir-action dir-action--danger" title="Delete" aria-label="Delete user">
                                        <i class="ri-delete-bin-line" aria-hidden="true"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    <?php if (!$hasUserRows): ?>
                        <tr class="dir-empty">
                            <td colspan="11">No users to display</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php dir_render_footer($currentPage, $totalPages, $rowsPerPage, $displayTotal, $qsDevtool); ?>
    </div>
</div>
<!--=============== MAIN.JS ===============!-->
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/main.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="../../protected/js/popscript.js"></script>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    (function() {
        var form = document.getElementById('devtoolFilterForm');
        var inp = document.getElementById('filterInput');
        if (!form || !inp) return;

        var initial = {
            q: String(inp.value || ''),
            office: String((document.getElementById('filterOffice') || {}).value || ''),
            role: String((document.getElementById('filterRole') || {}).value || ''),
            block: String((document.getElementById('filterBlock') || {}).value || 'all')
        };

        function currentValues() {
            return {
                q: String(inp.value || ''),
                office: String((document.getElementById('filterOffice') || {}).value || ''),
                role: String((document.getElementById('filterRole') || {}).value || ''),
                block: String((document.getElementById('filterBlock') || {}).value || 'all')
            };
        }

        function valuesChanged(current) {
            return current.q !== initial.q
                || current.office !== initial.office
                || current.role !== initial.role
                || current.block !== initial.block;
        }

        function applyFilterSearch() {
            var current = currentValues();
            if (!valuesChanged(current)) return;
            var u = new URL(window.location.href);
            u.searchParams.set('page', '1');
            var rowsEl = document.getElementById('dirRowsPerPage');
            u.searchParams.set('rowsPerPage', rowsEl ? rowsEl.value : (u.searchParams.get('rowsPerPage') || '50'));
            if (current.q === '') u.searchParams.delete('q');
            else u.searchParams.set('q', current.q);
            if (current.office === '') u.searchParams.delete('office');
            else u.searchParams.set('office', current.office);
            if (current.role === '') u.searchParams.delete('role');
            else u.searchParams.set('role', current.role);
            if (current.block === 'all') u.searchParams.delete('block');
            else u.searchParams.set('block', current.block);
            window.location.href = u.toString();
        }

        inp.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                applyFilterSearch();
            }
        });

        ['filterOffice', 'filterRole', 'filterBlock'].forEach(function(id) {
            var select = document.getElementById(id);
            if (!select) return;
            select.addEventListener('change', applyFilterSearch);
        });

        form.addEventListener('submit', function(e) {
            e.preventDefault();
            applyFilterSearch();
        });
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
<?php elseif ($isFiltered && !$invalidSearch && $displayTotal < 1): ?>
<script <?php echo vtrams_csp_nonce_attr(); ?>>
    document.addEventListener('DOMContentLoaded', function() {
        if (typeof showNotify === 'function') {
            showNotify('No matching users for your search or filters.', 'warning', 2200);
        }
    });
</script>
<?php endif; ?>
<script <?php echo vtrams_csp_nonce_attr(); ?> src="https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.min.js"></script>

<script <?php echo vtrams_csp_nonce_attr(); ?>>
    var nextEmpId = <?php echo json_encode($nextEmpId); ?>;
    var nextUdc = <?php echo json_encode($nextUdc); ?>;
    var defaultEmpTag = <?php echo json_encode($default_emp_tag); ?>;
    var nextUdcFetchUrl = '../../protected/handler/devtool_module/add_user_module/next_udc.php';
    var nextUdcFetchInFlight = null;

    function setUdcField(value, readOnly) {
        var udcEl = document.getElementById('udc');
        if (!udcEl) return;
        var resolved = (value || nextUdc || udcEl.getAttribute('data-default-udc') || '').trim();
        udcEl.value = resolved;
        udcEl.readOnly = !!readOnly;
        if (readOnly && resolved) {
            udcEl.setAttribute('data-default-udc', resolved);
        }
    }

    function prefetchNextUdc() {
        if (nextUdcFetchInFlight) return nextUdcFetchInFlight;
        nextUdcFetchInFlight = fetch(nextUdcFetchUrl, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function(res) {
            if (!res.ok) throw new Error('UDC fetch failed');
            return res.json();
        }).then(function(data) {
            if (data && data.udc) {
                nextUdc = data.udc;
            }
        }).catch(function() {
            // Keep existing nextUdc / data-default-udc
        }).finally(function() {
            nextUdcFetchInFlight = null;
        });
        return nextUdcFetchInFlight;
    }

    function prepareAddUserForm() {
        var empIdInput = document.getElementById('emp_id');
        document.getElementById('form_title').textContent = 'Add User';
        document.getElementById('account_form_container').setAttribute(
            'action',
            '../../protected/handler/devtool_module/add_user_module/add_user_handler.inc.php'
        );
        if (empIdInput) empIdInput.readOnly = true;

        setUdcField(nextUdc, true);
        document.querySelector('.emp_id').value = nextEmpId;
        document.querySelector('.emp_fn').value = '';
        document.querySelector('.emp_mi').value = '';
        document.querySelector('.emp_ln').value = '';
        document.querySelector('.office').value = '';
        document.querySelector('.section').value = '';
        document.querySelector('.division').value = '';
        document.querySelector('.password').value = '';
        document.querySelector('.acl').value = '';
        document.querySelector('.tag').value = defaultEmpTag;

        var designationEl = document.querySelector('.designation');
        if (designationEl) {
            Array.from(designationEl.options).forEach(function(opt) { opt.selected = false; });
            designationEl.dispatchEvent(new Event('change', { bubbles: true }));
        }

        document.querySelector('.btn-dynamic').setAttribute('name', 'add_new_user');
        document.querySelector('.dynamic_input_udc').style.display = '';
        document.querySelector('.dynamic_input_office').classList.remove('hidden_input');
    }

    function prepareEditUserForm(row) {
        var empIdInput = document.getElementById('emp_id');
        document.getElementById('account_form_container').setAttribute(
            'action',
            '../../protected/handler/devtool_module/edit_user_module/edit_account_handler.php'
        );
        document.getElementById('form_title').textContent = 'Edit User';
        if (empIdInput) empIdInput.readOnly = true;

        var empId = row.querySelector('[data-label="emp_id"]').textContent.trim();
        var emp_fn = row.querySelector('[data-label="emp_fn"]').textContent.trim();
        var emp_mi = row.querySelector('[data-label="emp_mi"]').textContent.trim();
        var emp_ln = row.querySelector('[data-label="emp_ln"]').textContent.trim();
        var office = row.querySelector('[data-label="office"]').textContent.trim();
        var section = row.querySelector('[data-label="section"]').textContent.trim();
        var division = row.querySelector('[data-label="division"]').textContent.trim();
        var designation = row.querySelector('[data-label="designation"]').textContent.trim();
        var password = row.querySelector('[data-label="password"]').textContent.trim();
        var acl = row.querySelector('[data-label="acl"]').textContent.trim();
        var udc = row.querySelector('[data-label="udc"]').textContent.trim();
        var emp_tag_el = row.querySelector('[data-label="emp_tag"]');
        var emp_tag = emp_tag_el ? emp_tag_el.textContent.trim() : '';
        if (!emp_tag) emp_tag = defaultEmpTag;

        document.querySelector('.emp_id').value = empId;
        document.querySelector('.emp_fn').value = emp_fn;
        document.querySelector('.emp_mi').value = emp_mi;
        document.querySelector('.emp_ln').value = emp_ln;
        document.querySelector('.office').value = office;
        document.querySelector('.section').value = section;
        document.querySelector('.division').value = division;
        document.querySelector('.password').value = password;
        document.querySelector('.acl').value = acl;
        setUdcField(udc, false);
        document.querySelector('.tag').value = emp_tag;

        var formattedPosition = designation.split(',');
        var designationEl = document.querySelector('.designation');
        if (designationEl) {
            Array.from(designationEl.options).forEach(function(opt) {
                opt.selected = formattedPosition.indexOf(opt.value) !== -1;
            });
            designationEl.dispatchEvent(new Event('change', { bubbles: true }));
        }

        document.querySelector('.btn-dynamic').setAttribute('name', 'edit_account');
        document.querySelector('.dynamic_input_udc').style.display = '';
        document.querySelector('.dynamic_input_office').classList.remove('hidden_input');
    }

    // Run before popscript.js openPopup2 (bubble) so fields are ready when the modal appears.
    var addUserWrap = document.querySelector('.popupForm-add');
    if (addUserWrap) {
        addUserWrap.addEventListener('click', function(e) {
            e.preventDefault();
            prepareAddUserForm();
            prefetchNextUdc();
        }, true);
    }

    document.addEventListener('DOMContentLoaded', function() {
        prefetchNextUdc();
    });

    document.querySelectorAll('.btn-target').forEach(function(button) {
        if (button.id === 'btn_add_user') return;

        button.addEventListener('click', function() {
            if (this.getAttribute('id') !== 'btn_edit') return;
            var row = this.closest('tr');
            if (!row) return;
            prepareEditUserForm(row);
        }, true);
    });
</script>

<script <?php echo vtrams_csp_nonce_attr(); ?>>
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.devtool-block-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                var url = btn.getAttribute('data-url');
                if (!url) return;
                if (typeof functionAlert !== 'function') {
                    window.location.href = url;
                    return;
                }
                functionAlert('Block this user? They will not be able to log in until unblocked.', '', function() {
                    window.location.href = url;
                });
            });
        });

        document.querySelectorAll('.devtool-unblock-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                var url = btn.getAttribute('data-url');
                if (!url) return;
                if (typeof functionAlert !== 'function') {
                    window.location.href = url;
                    return;
                }
                functionAlert('Unblock this user and reset failed login attempts?', '', function() {
                    window.location.href = url;
                });
            });
        });
    });
</script>

<script <?php echo vtrams_csp_nonce_attr(); ?>>
    function check_selected(selectObject) {
        let selectedOptions = selectObject.selectedOptions;

        for (let i = 0; i < selectedOptions.length; i++) {
            // console.log(selectedOptions[i]);

            if (selectedOptions[i].text === "Officer-In-Charge (PENR Office)") {
                // Remove classes to show inputs
                if (document.querySelector('.dynamic_input')) {
                    document.querySelector('.dynamic_input').classList.remove("hidden_input");
                }
                if (document.querySelector('.dynamic_input2')) {
                    document.querySelector('.dynamic_input2').classList.remove("hidden_input");
                }
                if (document.querySelector('.dynamic_input3')) {
                    document.querySelector('.dynamic_input3').classList.remove("hidden_input");
                }

                // Exit the loop early if match is found
                break;
            } else {
                // Add classes to hide inputs
                if (document.querySelector('.dynamic_input')) {
                    document.querySelector('.dynamic_input').classList.add("hidden_input");
                }
                if (document.querySelector('.dynamic_input2')) {
                    document.querySelector('.dynamic_input2').classList.add("hidden_input");
                }
                if (document.querySelector('.dynamic_input3')) {
                    document.querySelector('.dynamic_input3').classList.add("hidden_input");
                }
            }
        }
    }
</script>
</body>

</html>