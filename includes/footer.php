<?php
$workflowCardPages = [
    'production.php',
    'finishing_verification.php',
    'finishing.php',
    'stock_inspections.php',
    'deliveries.php',
    'production_requests.php',
    'requests.php',
    'failed_stock.php'
];
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
?>
<?php if (in_array($currentPage, $workflowCardPages, true)): ?>


<style>
/* Daftar pemeriksaan, persetujuan, dan verifikasi: kartu vertikal tanpa scroll horizontal */
.workflow-card-table,
.workflow-card-table tbody,
.workflow-card-table thead,
.workflow-card-table tr,
.workflow-card-table th,
.workflow-card-table td {
    box-sizing: border-box;
}
.workflow-card-table {
    display:block !important;
    width:100% !important;
    min-width:0 !important;
    border:0 !important;
    border-collapse:separate !important;
    border-spacing:0 14px !important;
    overflow:visible !important;
}
.workflow-card-table thead { display:none !important; }
.workflow-card-table tbody {
    display:flex !important;
    flex-direction:column !important;
    gap:14px !important;
    width:100% !important;
}
.workflow-card-table tbody tr {
    display:block !important;
    width:100% !important;
    min-width:0 !important;
    background:#fff !important;
    border:1px solid #dbe4ea !important;
    border-radius:13px !important;
    overflow:hidden !important;
    box-shadow:0 3px 12px rgba(15,45,65,.045) !important;
}
.workflow-card-table tbody td {
    display:grid !important;
    grid-template-columns:minmax(135px, 34%) minmax(0, 1fr) !important;
    align-items:start !important;
    gap:14px !important;
    width:100% !important;
    min-width:0 !important;
    padding:11px 15px !important;
    border:0 !important;
    border-bottom:1px solid #edf1f4 !important;
    white-space:normal !important;
    overflow-wrap:anywhere !important;
    text-align:left !important;
    vertical-align:top !important;
}
/* V11: legacy tables with TH in TBODY need a full-width header grid. */
.workflow-card-table tbody tr.mj-workflow-header {
    display:grid !important;
    grid-template-columns:repeat(var(--mj-header-columns, 1), minmax(0, 1fr));
    align-items:stretch;
    background:#f3f5f8 !important;
    box-shadow:none !important;
}
.workflow-card-table tbody tr.mj-workflow-header > th {
    display:flex !important;
    align-items:center;
    justify-content:center;
    min-width:0 !important;
    width:auto !important;
    padding:12px 8px !important;
    text-align:center !important;
    white-space:normal !important;
    overflow-wrap:break-word !important;
    border:0 !important;
}
@media (max-width:760px) {
    /* Each card already presents its own field labels on narrow screens. */
    .workflow-card-table tbody tr.mj-workflow-header { display:none !important; }
}
.workflow-card-table tbody td:last-child { border-bottom:0 !important; }
.workflow-card-table tbody td::before {
    content:attr(data-label);
    color:#718291;
    font-size:.86rem;
    font-weight:700;
    line-height:1.45;
}
.workflow-card-table tbody td[colspan] {
    display:block !important;
}
.workflow-card-table tbody td[colspan]::before { content:none; }
.workflow-card-table td form { margin:0; }
.workflow-card-table td .btn,
.workflow-card-table td button { max-width:100%; white-space:normal; }
.panel:has(> table),
.panel:has(.table-wrap),
.panel:has(.table-responsive) { overflow:visible !important; }
.workflow-table-wrap,
.table-wrap,
.table-responsive {
    max-width:100%;
    overflow-x:visible !important;
}
@media (max-width:650px) {
    .workflow-card-table tbody td {
        grid-template-columns:minmax(105px, 38%) minmax(0, 1fr) !important;
        gap:9px !important;
        padding:10px 12px !important;
        font-size:.92rem;
    }
    .workflow-card-table tbody td::before { font-size:.8rem; }
}
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('table').forEach(function (table) {
        if (table.closest('.no-card-layout, .print-area')) return;
        const headerRow = table.querySelector('thead tr') || table.querySelector('tr');
        if (!headerRow) return;
        const headers = Array.from(headerRow.querySelectorAll('th')).map(function (th) {
            return th.textContent.trim().replace(/\s+/g, ' ');
        });
        if (!headers.length) return;

        const bodyRows = table.querySelectorAll('tbody tr').length
            ? table.querySelectorAll('tbody tr')
            : Array.from(table.querySelectorAll('tr')).slice(1);
        bodyRows.forEach(function (row) {
            Array.from(row.children).forEach(function (cell, index) {
                if (cell.tagName !== 'TD' || cell.hasAttribute('colspan')) return;
                const label = headers[index] || ('Informasi ' + (index + 1));
                cell.setAttribute('data-label', label);
            });
        });
        if (headerRow.closest('tbody')) {
            headerRow.classList.add('mj-workflow-header');
            headerRow.style.setProperty('--mj-header-columns', String(headers.length));
        }
        table.classList.add('workflow-card-table');
        const wrapper = table.parentElement;
        if (wrapper && (wrapper.classList.contains('table-wrap') ||
            wrapper.classList.contains('table-responsive') ||
            wrapper.classList.contains('workflow-table-wrap'))) {
            wrapper.classList.add('workflow-table-wrap');
        }
    });
});
</script>
<?php else: ?>
<style>
/* Tabel daftar/master/riwayat: tetap sebaris, semua kolom muat tanpa scroll horizontal */
.panel { overflow:visible !important; }
.table-wrap, .table-responsive {
    width:100%;
    max-width:100%;
    overflow-x:visible !important;
}
.panel table, .table-wrap table, .table-responsive table {
    width:100% !important;
    min-width:0 !important;
    max-width:100% !important;
    table-layout:fixed !important;
    white-space:normal !important;
}
.panel table th, .panel table td,
.table-wrap table th, .table-wrap table td,
.table-responsive table th, .table-responsive table td {
    min-width:0 !important;
    padding:9px 8px !important;
    white-space:normal !important;
    overflow-wrap:anywhere !important;
    word-break:normal !important;
    font-size:12px !important;
    vertical-align:middle !important;
}
.panel table th { line-height:1.3; }
.panel table td form,
.panel table td .table-actions,
.panel table td .actions,
.panel table td .action-buttons {
    display:flex !important;
    flex-wrap:wrap !important;
    align-items:center !important;
    gap:5px !important;
}
.panel table td form { margin:0; }
.panel table td .btn,
.panel table td button {
    display:inline-flex !important;
    width:auto !important;
    max-width:100%;
    padding:6px 8px !important;
    margin:2px 2px 2px 0 !important;
    font-size:11px !important;
    line-height:1.25 !important;
    white-space:normal !important;
}
@media (max-width:850px) {
    .panel table th, .panel table td,
    .table-wrap table th, .table-wrap table td,
    .table-responsive table th, .table-responsive table td {
        padding:7px 5px !important;
        font-size:11px !important;
    }
}
</style>
<?php endif; ?>
</main></body></html>
