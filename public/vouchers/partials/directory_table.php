<?php

if (!function_exists('dir_h')) {
    function dir_h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    function dir_text($value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '<span class="dir-muted">—</span>';
        }
        return dir_h($text);
    }

    function dir_initials(string $primary, string $secondary = ''): string
    {
        $letter = static function (string $value): string {
            $value = ltrim($value);
            $stripped = preg_replace('/^[^A-Za-z0-9]+/', '', $value);
            return strtoupper(substr($stripped ?? '', 0, 1));
        };
        if (trim($secondary) === '') {
            $parts = preg_split('/\s+/', trim($primary)) ?: [];
            $letters = $letter((string) ($parts[0] ?? '')) . $letter((string) ($parts[1] ?? ''));
        } else {
            $letters = $letter($primary) . $letter($secondary);
        }
        return $letters !== '' ? $letters : '•';
    }

    function dir_avatar_style(string $seed): string
    {
        $palette = [
            ['#dbeafe', '#1d4ed8'],
            ['#e0e7ff', '#4338ca'],
            ['#ede9fe', '#6d28d9'],
            ['#dcfce7', '#15803d'],
            ['#ffedd5', '#c2410c'],
            ['#fce7f3', '#be185d'],
            ['#e0f2fe', '#0369a1'],
            ['#f1f5f9', '#334155'],
        ];
        $index = abs(crc32($seed)) % count($palette);
        return 'background:' . $palette[$index][0] . ';color:' . $palette[$index][1] . ';';
    }

    function dir_pills(array $items): string
    {
        $items = array_values(array_filter(array_map(static function ($item) {
            return trim((string) $item);
        }, $items), static function ($item) {
            return $item !== '';
        }));
        if (!$items) {
            return '<span class="dir-muted">—</span>';
        }
        $shown = array_slice($items, 0, 2);
        $html = '<span class="dir-pills">';
        foreach ($shown as $item) {
            $html .= '<span class="dir-pill">' . dir_h($item) . '</span>';
        }
        $extra = count($items) - count($shown);
        if ($extra > 0) {
            $html .= '<span class="dir-pill dir-pill--more" title="' . dir_h(implode(', ', $items)) . '">+' . $extra . '</span>';
        }
        $html .= '</span>';
        return $html;
    }

    function dir_render_footer(int $currentPage, int $totalPages, int $rowsPerPage, int $displayTotal, string $qs): void
    {
        $startEntry = $displayTotal > 0 ? (($currentPage - 1) * $rowsPerPage) + 1 : 0;
        $endEntry = $displayTotal > 0 ? min($startEntry + $rowsPerPage - 1, $displayTotal) : 0;
        $href = static function (int $page) use ($rowsPerPage, $qs): string {
            return '?page=' . $page . '&rowsPerPage=' . $rowsPerPage . $qs;
        };
        $choices = [10, 25, 50];
        if (!in_array($rowsPerPage, $choices, true)) {
            $choices[] = $rowsPerPage;
            sort($choices);
        }
        $pageRange = 5;
        $startPage = max(1, $currentPage - intdiv($pageRange, 2));
        $endPage = min($totalPages, $startPage + $pageRange - 1);
        if ($endPage - $startPage + 1 < $pageRange) {
            $startPage = max(1, $endPage - $pageRange + 1);
        }
        ?>
        <div class="dir-footer">
            <p class="dir-footer__count">
                <?php if ($displayTotal > 0): ?>
                    Showing <strong><?php echo (int) $startEntry; ?>–<?php echo (int) $endEntry; ?></strong> of <strong><?php echo (int) $displayTotal; ?></strong> results
                <?php else: ?>
                    Showing <strong>0</strong> results
                <?php endif; ?>
            </p>
            <label class="dir-rows">
                Rows per page
                <select id="dirRowsPerPage" aria-label="Rows per page">
                    <?php foreach ($choices as $choice): ?>
                        <option value="<?php echo (int) $choice; ?>"<?php echo $rowsPerPage === $choice ? ' selected' : ''; ?>><?php echo (int) $choice; ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <nav class="dir-pager" aria-label="Pagination">
                <?php if ($currentPage > 1): ?>
                    <a href="<?php echo dir_h($href($currentPage - 1)); ?>" aria-label="Previous page"><i class="ri-arrow-left-s-line"></i></a>
                <?php else: ?>
                    <span class="is-disabled" aria-hidden="true"><i class="ri-arrow-left-s-line"></i></span>
                <?php endif; ?>
                <?php if ($startPage > 1): ?>
                    <a href="<?php echo dir_h($href(1)); ?>">1</a>
                    <?php if ($startPage > 2): ?><span class="dir-pager__gap">…</span><?php endif; ?>
                <?php endif; ?>
                <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                    <a href="<?php echo dir_h($href($i)); ?>"<?php echo $i === $currentPage ? ' class="is-active" aria-current="page"' : ''; ?>><?php echo (int) $i; ?></a>
                <?php endfor; ?>
                <?php if ($endPage < $totalPages): ?>
                    <?php if ($endPage < $totalPages - 1): ?><span class="dir-pager__gap">…</span><?php endif; ?>
                    <a href="<?php echo dir_h($href($totalPages)); ?>"><?php echo (int) $totalPages; ?></a>
                <?php endif; ?>
                <?php if ($currentPage < $totalPages): ?>
                    <a href="<?php echo dir_h($href($currentPage + 1)); ?>" aria-label="Next page"><i class="ri-arrow-right-s-line"></i></a>
                <?php else: ?>
                    <span class="is-disabled" aria-hidden="true"><i class="ri-arrow-right-s-line"></i></span>
                <?php endif; ?>
            </nav>
        </div>
        <?php
    }
}
?>
<style>
    .dir-page .dir-add-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        height: 40px;
        padding: 0 16px;
        border: none;
        border-radius: 10px;
        background: #2563eb;
        color: #fff;
        font-size: 14px;
        font-weight: 600;
        cursor: pointer;
        box-shadow: 0 1px 2px rgba(37, 99, 235, 0.25);
    }

    .dir-page .dir-add-btn:hover {
        background: #1d4ed8;
    }

    .dir-page .dir-toolbar {
        display: flex;
        flex-direction: column;
        gap: 16px;
        padding: 16px 18px 18px;
        background: #fff;
        border: 1px solid #e8ecf1;
        border-radius: 12px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    }

    .dir-page .dir-toolbar .voucher-dashboard-header {
        margin: 0;
    }

    .dir-page .dir-filter-grid {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: 14px 16px;
        width: 100%;
    }

    .dir-page .dir-field {
        display: flex;
        flex-direction: column;
        gap: 6px;
        flex: 0 1 180px;
        min-width: 150px;
    }

    .dir-page .dir-field--search {
        flex: 1 1 260px;
        min-width: 220px;
        max-width: 360px;
    }

    .dir-page .dir-field > label {
        display: none;
    }

    .dir-page .dir-rows {
        font-size: 12px;
        font-weight: 600;
        color: #64748b;
    }

    .dir-page .dir-field input[type="text"],
    .dir-page .dir-field select,
    .dir-page .dir-rows select {
        width: 100%;
        height: 40px;
        box-sizing: border-box;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        background: #fff;
        color: #1f2937;
        font-size: 14px;
        padding: 0 12px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    }

    .dir-page .dir-field input[type="text"]:focus,
    .dir-page .dir-field select:focus,
    .dir-page .dir-rows select:focus {
        outline: none;
        border-color: #93c5fd;
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
    }

    .dir-page .dir-search {
        position: relative;
    }

    .dir-page .dir-search i {
        position: absolute;
        left: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        font-size: 16px;
        pointer-events: none;
    }

    .dir-page .dir-search input[type="text"] {
        padding-left: 36px;
    }

    .dir-page .dir-clear {
        height: 40px;
        display: inline-flex;
        align-items: center;
        padding: 0 4px;
        color: #2563eb;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
    }

    .dir-page .dir-clear:hover {
        color: #1d4ed8;
    }

    .dir-page .dir-sr-only {
        position: absolute;
        width: 1px;
        height: 1px;
        padding: 0;
        margin: -1px;
        overflow: hidden;
        clip: rect(0, 0, 0, 0);
        white-space: nowrap;
        border: 0;
    }

    .dir-page .voucher-card.dir-table-card {
        padding: 0;
        border: 1px solid #e8ecf1;
        border-radius: 12px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
        background: #fff;
        overflow: hidden;
    }

    .dir-page .voucher-card--table .content-wrapper.dir-table-scroll {
        max-height: calc(100vh - 16.5rem);
        overflow: auto;
        border-bottom: none;
        background: #fff;
    }

    .dir-page .util-premium-page .voucher-card--table .content-wrapper.dir-table-scroll,
    .dir-page.util-premium-page .voucher-card--table .content-wrapper.dir-table-scroll {
        max-height: none;
    }

    .dir-page table.dir-table {
        width: 100%;
        min-width: 920px;
        border-collapse: collapse;
        text-align: left;
        background: #fff;
    }

    .dir-page table.dir-table thead tr,
    .dir-page table.dir-table tbody tr {
        border-bottom: none;
        background: #fff;
    }

    .dir-page .voucher-card--table table.dir-table thead th {
        position: sticky;
        top: 0;
        z-index: 2;
        background: #fff;
        color: #64748b;
        font-size: 13px;
        font-weight: 600;
        letter-spacing: 0;
        text-transform: none;
        text-align: left;
        padding: 14px 16px;
        border-bottom: 1px solid #eef1f5;
        white-space: nowrap;
    }

    .dir-page .voucher-card--table table.dir-table tbody td {
        background: #fff;
        color: #334155;
        font-size: 14px;
        font-weight: 500;
        text-align: left;
        padding: 12px 16px;
        border-bottom: 1px solid #f1f4f8;
        vertical-align: middle;
    }

    .dir-page .voucher-card--table table.dir-table tbody tr:nth-of-type(even),
    .dir-page .voucher-card--table table.dir-table tbody tr:nth-of-type(even) td {
        background: #fff;
    }

    .dir-page .voucher-card--table table.dir-table tbody tr:hover td {
        background: #f8fafc;
    }

    .dir-page .voucher-card--table table.dir-table tbody tr:last-child td {
        border-bottom: none;
    }

    .dir-page .dir-person {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 190px;
    }

    .dir-page .dir-avatar {
        width: 36px;
        height: 36px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 12px;
        font-weight: 700;
        letter-spacing: 0.02em;
    }

    .dir-page .dir-person__text {
        display: flex;
        flex-direction: column;
        gap: 2px;
        min-width: 0;
    }

    .dir-page .dir-person__name {
        color: #0f172a;
        font-weight: 600;
        line-height: 1.25;
    }

    .dir-page .dir-person__meta {
        color: #94a3b8;
        font-size: 12px;
        font-weight: 500;
    }

    .dir-page .dir-pills {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }

    .dir-page .dir-pill {
        display: inline-flex;
        align-items: center;
        max-width: 180px;
        padding: 4px 10px;
        border-radius: 999px;
        border: 1px solid #e2e8f0;
        background: #f8fafc;
        color: #475569;
        font-size: 12px;
        font-weight: 600;
        line-height: 1.2;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .dir-page .dir-pill--more {
        color: #64748b;
        background: #fff;
    }

    .dir-page .dir-status {
        font-size: 13px;
        font-weight: 600;
        white-space: nowrap;
    }

    .dir-page .dir-status--active {
        color: #16a34a;
    }

    .dir-page .dir-status--blocked,
    .dir-page .dir-status--hidden {
        color: #dc2626;
    }

    .dir-page .dir-status--muted {
        color: #94a3b8;
    }

    .dir-page .dir-mono {
        font-variant-numeric: tabular-nums;
        color: #475569;
        white-space: nowrap;
    }

    .dir-page .dir-muted {
        color: #cbd5e1;
    }

    .dir-page .dir-actions {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 6px;
    }

    .dir-page button.dir-action,
    .dir-page a.dir-action {
        width: 32px;
        height: 32px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #e5e7eb;
        border-radius: 8px;
        background: #fff;
        color: #475569;
        text-decoration: none;
        cursor: pointer;
        padding: 0;
        line-height: 1;
        box-shadow: none;
    }

    .dir-page button.dir-action:hover,
    .dir-page a.dir-action:hover {
        background: #f8fafc;
        border-color: #cbd5e1;
        color: #0f172a;
    }

    .dir-page .dir-action--warn {
        color: #d97706;
    }

    .dir-page .dir-action--danger {
        color: #dc2626;
    }

    .dir-page .dir-action i {
        font-size: 16px;
        line-height: 1;
    }

    .dir-page .dir-empty td {
        text-align: center;
        color: #94a3b8;
        padding: 48px 16px;
        font-weight: 500;
    }

    .dir-page .dir-hidden {
        display: none !important;
    }

    .dir-page .dir-footer {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
        padding: 12px 16px;
        border-top: 1px solid #eef1f5;
        background: #fff;
    }

    .dir-page .dir-footer__count {
        margin: 0;
        color: #64748b;
        font-size: 13px;
    }

    .dir-page .dir-footer__count strong {
        color: #334155;
        font-weight: 600;
    }

    .dir-page .dir-rows {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        margin: 0;
    }

    .dir-page .dir-rows select {
        width: auto;
        height: 32px;
        border-radius: 8px;
        padding: 0 8px;
        color: #334155;
    }

    .dir-page .dir-pager {
        display: inline-flex;
        align-items: center;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        overflow: hidden;
        background: #fff;
    }

    .dir-page .dir-pager a,
    .dir-page .dir-pager span {
        min-width: 36px;
        height: 36px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 0 8px;
        border-left: 1px solid #eef1f5;
        color: #475569;
        background: #fff;
        text-decoration: none;
        font-size: 14px;
        font-weight: 600;
        box-sizing: border-box;
    }

    .dir-page .dir-pager a:first-child,
    .dir-page .dir-pager span:first-child {
        border-left: none;
    }

    .dir-page .dir-pager a:hover {
        background: #f8fafc;
        color: #0f172a;
    }

    .dir-page .dir-pager a.is-active {
        background: #f1f5f9;
        color: #0f172a;
    }

    .dir-page .dir-pager .is-disabled {
        color: #cbd5e1;
    }

    .dir-page .dir-pager__gap {
        min-width: 28px;
        color: #94a3b8;
        border-left: 1px solid #eef1f5;
    }

    .dir-page .voucher-pagination-footer {
        border-top: none;
        padding: 0;
        margin: 0;
        background: transparent;
    }

    .dir-page table.dir-table th.dir-col-actions,
    .dir-page table.dir-table td.dir-col-actions {
        text-align: right;
        width: 1%;
        white-space: nowrap;
    }
</style>
<script <?php echo function_exists('vtrams_csp_nonce_attr') ? vtrams_csp_nonce_attr() : ''; ?>>
    document.addEventListener('DOMContentLoaded', function() {
        var rows = document.getElementById('dirRowsPerPage');
        if (!rows) return;
        rows.addEventListener('change', function() {
            var url = new URL(window.location.href);
            url.searchParams.set('rowsPerPage', rows.value);
            url.searchParams.set('page', '1');
            window.location.href = url.toString();
        });
    });
</script>
