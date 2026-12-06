<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN]);
$pdo         = get_db();

$today      = date('Y-m-d');
$defaultFrom = date('Y-m-01');
$from       = trim((string) ($_GET['from'] ?? $defaultFrom));
$to         = trim((string) ($_GET['to'] ?? $today));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $from = $defaultFrom;
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $to = $today;
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

// Handle CSV Export before emitting HTML
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportType = (string) ($_GET['type'] ?? 'payments');
    if (!in_array($exportType, ['payments', 'invoices', 'doctors'], true)) {
        $exportType = 'payments';
    }

    $filename = sprintf('medcore_%s_%s_to_%s.csv', $exportType, $from, $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

    if ($exportType === 'payments') {
        fputcsv($out, ['Receipt #', 'Paid At', 'Invoice #', 'Patient Code', 'Patient Name', 'Doctor', 'Method', 'UPI Reference', 'Amount', 'Received By']);
        $stmt = $pdo->prepare(
            'SELECT ip.receipt_number, ip.paid_at, i.invoice_number, p.patient_code,
                    CONCAT(p.first_name, " ", p.last_name) AS patient_name,
                    COALESCE(du.full_name, "General Clinic") AS doctor_name,
                    ip.payment_method, ip.upi_reference, ip.amount,
                    COALESCE(ru.full_name, "-") AS received_by
             FROM invoice_payments ip
             INNER JOIN invoices i ON i.id = ip.invoice_id
             INNER JOIN patients p ON p.id = i.patient_id
             LEFT JOIN doctors d ON d.id = i.doctor_id
             LEFT JOIN users du ON du.id = d.user_id
             LEFT JOIN users ru ON ru.id = ip.received_by
             WHERE DATE(ip.paid_at) BETWEEN ? AND ?
             ORDER BY ip.paid_at DESC'
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll() as $row) {
            fputcsv($out, [
                csv_safe_cell($row['receipt_number']),
                csv_safe_cell($row['paid_at']),
                csv_safe_cell($row['invoice_number']),
                csv_safe_cell($row['patient_code']),
                csv_safe_cell($row['patient_name']),
                csv_safe_cell($row['doctor_name']),
                csv_safe_cell(payment_method_label($row['payment_method'])),
                csv_safe_cell($row['upi_reference'] ?? ''),
                number_format((float) $row['amount'], 2, '.', ''),
                csv_safe_cell($row['received_by']),
            ]);
        }
    } elseif ($exportType === 'invoices') {
        fputcsv($out, ['Invoice #', 'Created At', 'Patient Code', 'Patient Name', 'Doctor', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Balance Due', 'Status']);
        $stmt = $pdo->prepare(
            'SELECT i.invoice_number, i.created_at, p.patient_code,
                    CONCAT(p.first_name, " ", p.last_name) AS patient_name,
                    COALESCE(du.full_name, "General Clinic") AS doctor_name,
                    i.subtotal, i.discount_amount, i.tax_amount, i.total_amount, i.paid_amount, i.payment_status
             FROM invoices i
             INNER JOIN patients p ON p.id = i.patient_id
             LEFT JOIN doctors d ON d.id = i.doctor_id
             LEFT JOIN users du ON du.id = d.user_id
             WHERE DATE(i.created_at) BETWEEN ? AND ?
             ORDER BY i.created_at DESC'
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll() as $row) {
            $bal = max(0, round((float) $row['total_amount'] - (float) $row['paid_amount'], 2));
            fputcsv($out, [
                csv_safe_cell($row['invoice_number']),
                csv_safe_cell($row['created_at']),
                csv_safe_cell($row['patient_code']),
                csv_safe_cell($row['patient_name']),
                csv_safe_cell($row['doctor_name']),
                number_format((float) $row['subtotal'], 2, '.', ''),
                number_format((float) $row['discount_amount'], 2, '.', ''),
                number_format((float) $row['tax_amount'], 2, '.', ''),
                number_format((float) $row['total_amount'], 2, '.', ''),
                number_format((float) $row['paid_amount'], 2, '.', ''),
                number_format($bal, 2, '.', ''),
                csv_safe_cell(ucfirst($row['payment_status'])),
            ]);
        }
    } else {
        fputcsv($out, ['Doctor', 'Specialization', 'Invoices', 'Billed Total', 'Collected Total', 'Outstanding Balance']);
        $stmt = $pdo->prepare(
            "SELECT u.full_name AS doctor_name, d.specialization,
                    COUNT(CASE WHEN i.payment_status != 'void' THEN 1 END) AS invoice_count,
                    COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.total_amount ELSE 0 END), 0) AS billed_total,
                    COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.paid_amount ELSE 0 END), 0) AS collected_total,
                    COALESCE(SUM(CASE WHEN i.payment_status IN ('unpaid','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS pending_total
             FROM doctors d
             INNER JOIN users u ON u.id = d.user_id
             LEFT JOIN invoices i ON i.doctor_id = d.id AND DATE(i.created_at) BETWEEN ? AND ?
             GROUP BY d.id, u.full_name, d.specialization
             ORDER BY collected_total DESC, u.full_name ASC"
        );
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll() as $row) {
            fputcsv($out, [
                csv_safe_cell($row['doctor_name']),
                csv_safe_cell($row['specialization']),
                (int) $row['invoice_count'],
                number_format((float) $row['billed_total'], 2, '.', ''),
                number_format((float) $row['collected_total'], 2, '.', ''),
                number_format((float) $row['pending_total'], 2, '.', ''),
            ]);
        }
    }

    fclose($out);
    log_audit((int) $currentUser['id'], 'report_exported_csv', 'report', null, sprintf('Exported %s CSV (%s to %s)', $exportType, $from, $to));
    exit;
}

// 1. Fixed Benchmarks (Today / 7-Day Weekly / Current Month) + Date-Range Totals
$dailyToday = (float) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE DATE(paid_at) = CURDATE()")->fetchColumn();
$weeklyRev  = (float) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE DATE(paid_at) BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND CURDATE()")->fetchColumn();
$monthlyRev = (float) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE YEAR(paid_at) = YEAR(CURDATE()) AND MONTH(paid_at) = MONTH(CURDATE())")->fetchColumn();

$rangePayStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE DATE(paid_at) BETWEEN ? AND ?');
$rangePayStmt->execute([$from, $to]);
$rangeCollected = (float) $rangePayStmt->fetchColumn();

$rangeInvStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(CASE WHEN payment_status IN ('unpaid','partial') THEN (total_amount - paid_amount) ELSE 0 END), 0) AS pending_bal
     FROM invoices WHERE DATE(created_at) BETWEEN ? AND ?"
);
$rangeInvStmt->execute([$from, $to]);
$rangePending = (float) $rangeInvStmt->fetchColumn();

// 2. Daily Collection Breakdown within Selected Date Range
$dailyStmt = $pdo->prepare(
    'SELECT DATE(paid_at) AS pay_date, COUNT(*) AS tx_count, COALESCE(SUM(amount), 0) AS collected
     FROM invoice_payments
     WHERE DATE(paid_at) BETWEEN ? AND ?
     GROUP BY DATE(paid_at)
     ORDER BY pay_date ASC'
);
$dailyStmt->execute([$from, $to]);
$dailyRows = $dailyStmt->fetchAll();

// 3. Payment Method Breakdown within Range
$methodStmt = $pdo->prepare(
    'SELECT payment_method, COUNT(*) AS tx_count, COALESCE(SUM(amount), 0) AS collected
     FROM invoice_payments
     WHERE DATE(paid_at) BETWEEN ? AND ?
     GROUP BY payment_method
     ORDER BY collected DESC'
);
$methodStmt->execute([$from, $to]);
$methodRows = $methodStmt->fetchAll();

// 4. Doctor-wise Revenue within Range
$docStmt = $pdo->prepare(
    "SELECT u.full_name AS doctor_name, d.specialization,
            COUNT(CASE WHEN i.payment_status != 'void' THEN 1 END) AS invoice_count,
            COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.total_amount ELSE 0 END), 0) AS billed_total,
            COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.paid_amount ELSE 0 END), 0) AS collected_total,
            COALESCE(SUM(CASE WHEN i.payment_status IN ('unpaid','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS pending_total
     FROM doctors d
     INNER JOIN users u ON u.id = d.user_id
     LEFT JOIN invoices i ON i.doctor_id = d.id AND DATE(i.created_at) BETWEEN ? AND ?
     GROUP BY d.id, u.full_name, d.specialization
     ORDER BY collected_total DESC, u.full_name ASC"
);
$docStmt->execute([$from, $to]);
$doctorRows = $docStmt->fetchAll();

// 5. Paid / Partial / Unpaid / Void Invoice Summary within Range
$statusStmt = $pdo->prepare(
    'SELECT payment_status, COUNT(*) AS cnt,
            COALESCE(SUM(total_amount), 0) AS billed,
            COALESCE(SUM(paid_amount), 0) AS paid
     FROM invoices
     WHERE DATE(created_at) BETWEEN ? AND ?
     GROUP BY payment_status'
);
$statusStmt->execute([$from, $to]);
$statusRows = $statusStmt->fetchAll();

$pageTitle   = 'Financial & Billing Reports';
$activeMenu  = 'reports';
$needsCharts = true;
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/admin.php')],
    ['label' => 'Billing & Invoices', 'href' => url('modules/billing/index.php')],
    ['label' => 'Reports'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Financial &amp; Collection Reports</h2>
        <p class="text-muted small mb-0">Live SQL revenue analytics across daily collections, doctors, and Cash/UPI payment channels.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="bi bi-download me-1"></i>Export CSV
            </button>
            <ul class="dropdown-menu dropdown-menu-end small">
                <li><a class="dropdown-item" href="<?= e(url('modules/billing/reports.php?export=csv&type=payments&from=' . $from . '&to=' . $to)) ?>">Payments Ledger CSV</a></li>
                <li><a class="dropdown-item" href="<?= e(url('modules/billing/reports.php?export=csv&type=invoices&from=' . $from . '&to=' . $to)) ?>">Invoices Summary CSV</a></li>
                <li><a class="dropdown-item" href="<?= e(url('modules/billing/reports.php?export=csv&type=doctors&from=' . $from . '&to=' . $to)) ?>">Doctor-Wise Revenue CSV</a></li>
            </ul>
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print Report
        </button>
    </div>
</div>

<!-- Date Range Filter -->
<div class="card-clean p-3 mb-4 no-print">
    <form method="get" action="<?= e(url('modules/billing/reports.php')) ?>" class="row g-2 align-items-end">
        <div class="col-sm-4 col-md-3">
            <label for="from" class="form-label small fw-semibold mb-1">From Date</label>
            <input type="date" class="form-control form-control-sm" id="from" name="from" value="<?= e($from) ?>">
        </div>
        <div class="col-sm-4 col-md-3">
            <label for="to" class="form-label small fw-semibold mb-1">To Date</label>
            <input type="date" class="form-control form-control-sm" id="to" name="to" value="<?= e($to) ?>">
        </div>
        <div class="col-sm-4 col-md-2 d-grid">
            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-funnel me-1"></i>Apply Range</button>
        </div>
        <div class="col-md-4 d-flex flex-wrap gap-1 justify-content-md-end">
            <a href="<?= e(url('modules/billing/reports.php?from=' . $today . '&to=' . $today)) ?>" class="btn btn-outline-secondary btn-sm">Today</a>
            <a href="<?= e(url('modules/billing/reports.php?from=' . date('Y-m-d', strtotime('-6 days')) . '&to=' . $today)) ?>" class="btn btn-outline-secondary btn-sm">7 Days</a>
            <a href="<?= e(url('modules/billing/reports.php?from=' . date('Y-m-01') . '&to=' . $today)) ?>" class="btn btn-outline-secondary btn-sm">This Month</a>
        </div>
    </form>
</div>

<!-- Benchmark KPIs -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="text-muted small fw-semibold">Today's Collections</div>
            <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($dailyToday)) ?></div>
            <div class="text-muted small mt-1"><?= e(date('M j, Y')) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="text-muted small fw-semibold">Weekly Revenue (7d)</div>
            <div class="fs-4 fw-bold mt-1 text-primary-sky"><?= e(format_money($weeklyRev)) ?></div>
            <div class="text-muted small mt-1">Rolling 7-day receipts</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="text-muted small fw-semibold">Monthly Revenue</div>
            <div class="fs-4 fw-bold mt-1"><?= e(format_money($monthlyRev)) ?></div>
            <div class="text-muted small mt-1"><?= e(date('F Y')) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="text-muted small fw-semibold">Range Collected / Pending</div>
            <div class="fs-5 fw-bold mt-1 text-success"><?= e(format_money($rangeCollected)) ?></div>
            <div class="text-danger small mt-1">Pending: <?= e(format_money($rangePending)) ?></div>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-8">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-bar-chart-line me-2 text-primary-sky"></i>Daily Collections (<?= e($from) ?> to <?= e($to) ?>)</h3>
            <?php if (empty($dailyRows)): ?>
                <div class="text-center text-muted py-5 small">No payment receipts recorded in this date range.</div>
            <?php else: ?>
                <div class="chart-container">
                    <canvas id="dailyCollectionsChart" aria-label="Daily Collections Chart" role="img"></canvas>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-pie-chart me-2 text-primary-sky"></i>Payment Method Breakdown</h3>
            <?php if (empty($methodRows)): ?>
                <div class="text-center text-muted py-5 small">No payments recorded in this date range.</div>
            <?php else: ?>
                <div class="chart-container" style="height: 185px;">
                    <canvas id="paymentMethodChart" aria-label="Payment Method Breakdown Chart" role="img"></canvas>
                </div>
                <ul class="list-unstyled small mt-3 mb-0 d-grid gap-1">
                    <?php foreach ($methodRows as $mr): ?>
                        <li class="d-flex justify-content-between">
                            <span><?= e(payment_method_label($mr['payment_method'])) ?> (<?= e((string) $mr['tx_count']) ?>)</span>
                            <strong><?= e(format_money($mr['collected'])) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Doctor-wise Revenue -->
    <div class="col-lg-7">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-heart-pulse me-2 text-primary-sky"></i>Doctor-Wise Revenue (<?= e($from) ?> to <?= e($to) ?>)</h3>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>Doctor</th>
                            <th class="text-center">Invoices</th>
                            <th class="text-end">Billed</th>
                            <th class="text-end">Collected</th>
                            <th class="text-end">Outstanding</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($doctorRows)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No doctor profiles found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($doctorRows as $dr): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= e($dr['doctor_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.74rem;"><?= e($dr['specialization']) ?></div>
                                    </td>
                                    <td class="text-center"><?= e((string) $dr['invoice_count']) ?></td>
                                    <td class="text-end"><?= e(format_money($dr['billed_total'])) ?></td>
                                    <td class="text-end text-success fw-semibold"><?= e(format_money($dr['collected_total'])) ?></td>
                                    <td class="text-end text-danger"><?= e(format_money($dr['pending_total'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Paid / Partial / Unpaid Summary -->
    <div class="col-lg-5">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-card-checklist me-2 text-primary-sky"></i>Invoice Status Summary (<?= e($from) ?> to <?= e($to) ?>)</h3>
            <div class="table-responsive">
                <table class="table table-sm align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th class="text-center">Count</th>
                            <th class="text-end">Billed</th>
                            <th class="text-end">Paid</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($statusRows)): ?>
                            <tr><td colspan="4" class="text-center text-muted py-4">No invoices created in this date range.</td></tr>
                        <?php else: ?>
                            <?php foreach ($statusRows as $sr): ?>
                                <?php $meta = invoice_status_meta($sr['payment_status']); ?>
                                <tr>
                                    <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                                    <td class="text-center fw-semibold"><?= e((string) $sr['cnt']) ?></td>
                                    <td class="text-end"><?= e(format_money($sr['billed'])) ?></td>
                                    <td class="text-end text-success fw-semibold"><?= e(format_money($sr['paid'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    if (typeof Chart === 'undefined') return;
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    const textCol = isDark ? '#cbd5e1' : '#475569';
    const gridCol = isDark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 76, 129, 0.08)';

    <?php if (!empty($dailyRows)): ?>
    const dailyCanvas = document.getElementById('dailyCollectionsChart');
    if (dailyCanvas) {
        new Chart(dailyCanvas, {
            type: 'bar',
            data: {
                labels: <?= json_encode(array_column($dailyRows, 'pay_date'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                datasets: [{
                    label: 'Collected (<?= e(APP_CURRENCY_SYMBOL) ?>)',
                    data: <?= json_encode(array_map('floatval', array_column($dailyRows, 'collected')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    backgroundColor: '#38bdf8',
                    borderColor: '#0284c7',
                    borderWidth: 1,
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: textCol } } },
                scales: {
                    x: { ticks: { color: textCol }, grid: { display: false } },
                    y: { beginAtZero: true, ticks: { color: textCol }, grid: { color: gridCol } }
                }
            }
        });
    }
    <?php endif; ?>

    <?php if (!empty($methodRows)): ?>
    const methodCanvas = document.getElementById('paymentMethodChart');
    if (methodCanvas) {
        new Chart(methodCanvas, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_map(static fn(array $r): string => payment_method_label($r['payment_method']), $methodRows), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                datasets: [{
                    data: <?= json_encode(array_map('floatval', array_column($methodRows, 'collected')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    backgroundColor: ['#0f4c81', '#38bdf8', '#0284c7', '#10b981', '#f59e0b', '#64748b'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } }
            }
        });
    }
    <?php endif; ?>
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
