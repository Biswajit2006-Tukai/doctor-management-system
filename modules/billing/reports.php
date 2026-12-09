<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN]);
$pdo         = get_db();

$dateState     = resolve_date_filter($_GET, 'last_30');
$filterMethod  = trim((string) ($_GET['method'] ?? ''));
$filterStatus  = trim((string) ($_GET['status'] ?? ''));
$filterPatient = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;

$validMethods = ['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'];
$hasMethod    = in_array($filterMethod, $validMethods, true);
$validStatus  = ['unpaid', 'partial', 'paid', 'void'];
$hasStatus    = in_array($filterStatus, $validStatus, true);

// Build shared WHERE clauses cleanly separating Payment Date (ip.paid_at) and Invoice Date (i.created_at)
$payWhereSql = ' WHERE 1=1';
$payParams   = [];
date_filter_apply_sql('ip.paid_at', $dateState, 'datetime', $payWhereSql, $payParams);
if ($hasMethod) {
    $payWhereSql .= ' AND ip.payment_method = ?';
    $payParams[]  = $filterMethod;
}
if ($hasStatus) {
    $payWhereSql .= ' AND i.payment_status = ?';
    $payParams[]  = $filterStatus;
}
if ($filterPatient > 0) {
    $payWhereSql .= ' AND i.patient_id = ?';
    $payParams[]  = $filterPatient;
}

$invWhereSql = ' WHERE 1=1';
$invParams   = [];
date_filter_apply_sql('i.created_at', $dateState, 'datetime', $invWhereSql, $invParams);
if ($hasMethod) {
    $invWhereSql .= ' AND i.payment_method = ?';
    $invParams[]  = $filterMethod;
}
if ($hasStatus) {
    $invWhereSql .= ' AND i.payment_status = ?';
    $invParams[]  = $filterStatus;
}
if ($filterPatient > 0) {
    $invWhereSql .= ' AND i.patient_id = ?';
    $invParams[]  = $filterPatient;
}

// Handle CSV Export before emitting HTML (respecting all active filters)
if (isset($_GET['export']) && $_GET['export'] === 'csv' && empty($dateState['error'])) {
    $exportType = (string) ($_GET['type'] ?? 'payments');
    if (!in_array($exportType, ['payments', 'invoices', 'doctors'], true)) {
        $exportType = 'payments';
    }

    $rangeSlug = $dateState['active']
        ? (($dateState['from'] ?: 'start') . '_to_' . ($dateState['to'] ?: 'end'))
        : 'all_time';
    $filename = sprintf('medcore_%s_%s.csv', $exportType, $rangeSlug);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    if ($exportType === 'payments') {
        fputcsv($out, ['Receipt #', 'Paid At', 'Invoice #', 'Invoice Status', 'Patient Code', 'Patient Name', 'Doctor', 'Method', 'UPI Reference', 'Amount', 'Received By']);
        $stmt = $pdo->prepare(
            'SELECT ip.receipt_number, ip.paid_at, i.invoice_number, i.payment_status, p.patient_code,
                    CONCAT(p.first_name, " ", p.last_name) AS patient_name,
                    COALESCE(du.full_name, "General Clinic") AS doctor_name,
                    ip.payment_method, ip.upi_reference, ip.amount,
                    COALESCE(ru.full_name, "-") AS received_by
             FROM invoice_payments ip
             INNER JOIN invoices i ON i.id = ip.invoice_id
             INNER JOIN patients p ON p.id = i.patient_id
             LEFT JOIN doctors d ON d.id = i.doctor_id
             LEFT JOIN users du ON du.id = d.user_id
             LEFT JOIN users ru ON ru.id = ip.received_by'
            . $payWhereSql
            . ' ORDER BY ip.paid_at DESC, ip.id DESC'
        );
        $stmt->execute($payParams);
        while ($row = $stmt->fetch()) {
            fputcsv($out, [
                csv_safe_cell($row['receipt_number']),
                csv_safe_cell($row['paid_at']),
                csv_safe_cell($row['invoice_number']),
                csv_safe_cell(ucfirst($row['payment_status'])),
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
             LEFT JOIN users du ON du.id = d.user_id'
            . $invWhereSql
            . ' ORDER BY i.created_at DESC, i.id DESC'
        );
        $stmt->execute($invParams);
        while ($row = $stmt->fetch()) {
            $bal = $row['payment_status'] === 'void'
                ? 0.0
                : max(0.0, round((float) $row['total_amount'] - (float) $row['paid_amount'], 2));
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
        fputcsv($out, ['Doctor', 'Specialization', 'Invoices (By Invoice Date)', 'Billed Total', 'Collected (By Payment Date)', 'Outstanding Balance']);
        $docSql = "SELECT u.full_name AS doctor_name, d.specialization,
                          COALESCE(inv_agg.invoice_count, 0) AS invoice_count,
                          COALESCE(inv_agg.billed_total, 0) AS billed_total,
                          COALESCE(pay_agg.collected_total, 0) AS collected_total,
                          COALESCE(inv_agg.pending_total, 0) AS pending_total
                   FROM doctors d
                   INNER JOIN users u ON u.id = d.user_id
                   LEFT JOIN (
                       SELECT i.doctor_id,
                              COUNT(CASE WHEN i.payment_status != 'void' THEN 1 END) AS invoice_count,
                              COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.total_amount ELSE 0 END), 0) AS billed_total,
                              COALESCE(SUM(CASE WHEN i.payment_status IN ('unpaid','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS pending_total
                       FROM invoices i" . $invWhereSql . " AND i.doctor_id IS NOT NULL
                       GROUP BY i.doctor_id
                   ) inv_agg ON inv_agg.doctor_id = d.id
                   LEFT JOIN (
                       SELECT i.doctor_id,
                              COALESCE(SUM(ip.amount), 0) AS collected_total
                       FROM invoice_payments ip
                       INNER JOIN invoices i ON i.id = ip.invoice_id" . $payWhereSql . " AND i.doctor_id IS NOT NULL
                       GROUP BY i.doctor_id
                   ) pay_agg ON pay_agg.doctor_id = d.id
                   ORDER BY collected_total DESC, billed_total DESC, u.full_name ASC";
        $stmt = $pdo->prepare($docSql);
        $stmt->execute(array_merge($invParams, $payParams));
        while ($row = $stmt->fetch()) {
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
    log_audit(
        (int) $currentUser['id'],
        'report_exported_csv',
        'report',
        null,
        sprintf('Exported %s CSV (%s)', $exportType, $dateState['summary_label'])
    );
    exit;
}

// 1. Fixed Benchmarks in APP_TIMEZONE using half-open ranges (no DATE() wrapper)
$tz       = app_timezone();
$todayDt  = (new DateTimeImmutable('now', $tz))->setTime(0, 0, 0);
$todayStr = $todayDt->format('Y-m-d');
$tomStr   = $todayDt->add(new DateInterval('P1D'))->format('Y-m-d');
$wkStart  = $todayDt->sub(new DateInterval('P6D'))->format('Y-m-d');
$moStart  = $todayDt->format('Y-m-01');

$benchStmt = $pdo->prepare(
    'SELECT
        COALESCE(SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END), 0) AS today_rev,
        COALESCE(SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END), 0) AS weekly_rev,
        COALESCE(SUM(CASE WHEN paid_at >= ? AND paid_at < ? THEN amount ELSE 0 END), 0) AS monthly_rev
     FROM invoice_payments
     WHERE paid_at >= ? AND paid_at < ?'
);
$minBenchStart = min($wkStart, $moStart) . ' 00:00:00';
$benchStmt->execute([
    $todayStr . ' 00:00:00', $tomStr . ' 00:00:00',
    $wkStart . ' 00:00:00', $tomStr . ' 00:00:00',
    $moStart . ' 00:00:00', $tomStr . ' 00:00:00',
    $minBenchStart, $tomStr . ' 00:00:00',
]);
$bench      = $benchStmt->fetch() ?: ['today_rev' => 0, 'weekly_rev' => 0, 'monthly_rev' => 0];
$dailyToday = (float) $bench['today_rev'];
$weeklyRev  = (float) $bench['weekly_rev'];
$monthlyRev = (float) $bench['monthly_rev'];

// 2. Filtered Range Totals (Payments by paid_at; Billed/Pending by created_at)
$rangePayStmt = $pdo->prepare(
    'SELECT COALESCE(SUM(ip.amount), 0) AS collected, COUNT(*) AS tx_count
     FROM invoice_payments ip
     INNER JOIN invoices i ON i.id = ip.invoice_id' . $payWhereSql
);
$rangePayStmt->execute($payParams);
$rangePayRow    = $rangePayStmt->fetch() ?: ['collected' => 0, 'tx_count' => 0];
$rangeCollected = (float) $rangePayRow['collected'];

$rangeInvStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.total_amount ELSE 0 END), 0) AS billed_total,
            COALESCE(SUM(CASE WHEN i.payment_status IN ('unpaid','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS pending_bal
     FROM invoices i" . $invWhereSql
);
$rangeInvStmt->execute($invParams);
$rangeInvRow  = $rangeInvStmt->fetch() ?: ['billed_total' => 0, 'pending_bal' => 0];
$rangeBilled  = (float) $rangeInvRow['billed_total'];
$rangePending = (float) $rangeInvRow['pending_bal'];

// 3. Daily & Monthly Collection Breakdown (by ip.paid_at)
$dailyStmt = $pdo->prepare(
    'SELECT DATE(ip.paid_at) AS pay_date, COUNT(*) AS tx_count, COALESCE(SUM(ip.amount), 0) AS collected
     FROM invoice_payments ip
     INNER JOIN invoices i ON i.id = ip.invoice_id' . $payWhereSql . '
     GROUP BY DATE(ip.paid_at)
     ORDER BY pay_date ASC'
);
$dailyStmt->execute($payParams);
$dailyRows = $dailyStmt->fetchAll();

$monthlyStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(ip.paid_at, '%Y-%m') AS pay_month, COUNT(*) AS tx_count, COALESCE(SUM(ip.amount), 0) AS collected
     FROM invoice_payments ip
     INNER JOIN invoices i ON i.id = ip.invoice_id" . $payWhereSql . "
     GROUP BY DATE_FORMAT(ip.paid_at, '%Y-%m')
     ORDER BY pay_month DESC"
);
$monthlyStmt->execute($payParams);
$monthlyRows = $monthlyStmt->fetchAll();

// 4. Payment Method Breakdown (by ip.paid_at)
$methodStmt = $pdo->prepare(
    'SELECT ip.payment_method, COUNT(*) AS tx_count, COALESCE(SUM(ip.amount), 0) AS collected
     FROM invoice_payments ip
     INNER JOIN invoices i ON i.id = ip.invoice_id' . $payWhereSql . '
     GROUP BY ip.payment_method
     ORDER BY collected DESC'
);
$methodStmt->execute($payParams);
$methodRows = $methodStmt->fetchAll();

// 5. Doctor-Wise Revenue (Billed/Pending by Invoice Date; Collected by Payment Date)
$docSql = "SELECT u.full_name AS doctor_name, d.specialization,
                  COALESCE(inv_agg.invoice_count, 0) AS invoice_count,
                  COALESCE(inv_agg.billed_total, 0) AS billed_total,
                  COALESCE(pay_agg.collected_total, 0) AS collected_total,
                  COALESCE(inv_agg.pending_total, 0) AS pending_total
           FROM doctors d
           INNER JOIN users u ON u.id = d.user_id
           LEFT JOIN (
               SELECT i.doctor_id,
                      COUNT(CASE WHEN i.payment_status != 'void' THEN 1 END) AS invoice_count,
                      COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.total_amount ELSE 0 END), 0) AS billed_total,
                      COALESCE(SUM(CASE WHEN i.payment_status IN ('unpaid','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS pending_total
               FROM invoices i" . $invWhereSql . " AND i.doctor_id IS NOT NULL
               GROUP BY i.doctor_id
           ) inv_agg ON inv_agg.doctor_id = d.id
           LEFT JOIN (
               SELECT i.doctor_id,
                      COALESCE(SUM(ip.amount), 0) AS collected_total
               FROM invoice_payments ip
               INNER JOIN invoices i ON i.id = ip.invoice_id" . $payWhereSql . " AND i.doctor_id IS NOT NULL
               GROUP BY i.doctor_id
           ) pay_agg ON pay_agg.doctor_id = d.id
           ORDER BY collected_total DESC, billed_total DESC, u.full_name ASC";
$docStmt = $pdo->prepare($docSql);
$docStmt->execute(array_merge($invParams, $payParams));
$doctorRows = $docStmt->fetchAll();

// 6. Invoice Status Summary (by i.created_at)
$statusStmt = $pdo->prepare(
    'SELECT i.payment_status, COUNT(*) AS cnt,
            COALESCE(SUM(i.total_amount), 0) AS billed,
            COALESCE(SUM(i.paid_amount), 0) AS paid
     FROM invoices i' . $invWhereSql . '
     GROUP BY i.payment_status'
);
$statusStmt->execute($invParams);
$statusRows = $statusStmt->fetchAll();

$patientChoices = $pdo->query(
    'SELECT DISTINCT p.id, p.patient_code, p.first_name, p.last_name
     FROM patients p
     INNER JOIN invoices i ON i.patient_id = p.id
     ORDER BY p.last_name ASC, p.first_name ASC'
)->fetchAll();

$exportBaseParams = array_filter(
    array_merge(
        ['method' => $filterMethod, 'status' => $filterStatus, 'patient_id' => $filterPatient],
        date_filter_query_params($dateState)
    ),
    static fn($v): bool => $v !== '' && $v !== null && $v !== 0
);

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
        <p class="text-muted small mb-0">Live SQL revenue analytics separating Payment Date collections from Invoice Date billing.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/billing/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-receipt me-1"></i>Invoices
        </a>
        <a href="<?= e(url('modules/billing/payments.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-cash-stack me-1"></i>Payment History
        </a>
        <div class="dropdown">
            <button class="btn btn-outline-primary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <i class="bi bi-download me-1"></i>Export CSV
            </button>
            <ul class="dropdown-menu dropdown-menu-end small">
                <li><a class="dropdown-item" href="<?= e(url('modules/billing/reports.php') . '?' . http_build_query(array_merge($exportBaseParams, ['export' => 'csv', 'type' => 'payments']))) ?>">Payments Ledger CSV (by Payment Date)</a></li>
                <li><a class="dropdown-item" href="<?= e(url('modules/billing/reports.php') . '?' . http_build_query(array_merge($exportBaseParams, ['export' => 'csv', 'type' => 'invoices']))) ?>">Invoices Summary CSV (by Invoice Date)</a></li>
                <li><a class="dropdown-item" href="<?= e(url('modules/billing/reports.php') . '?' . http_build_query(array_merge($exportBaseParams, ['export' => 'csv', 'type' => 'doctors']))) ?>">Doctor-Wise Revenue CSV</a></li>
            </ul>
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print Report
        </button>
    </div>
</div>

<!-- Filters -->
<div class="card-clean p-3 p-md-4 mb-4 no-print">
    <form method="get" action="<?= e(url('modules/billing/reports.php')) ?>">
        <div class="row g-2">
            <div class="col-6 col-md-3">
                <label for="rep_method" class="form-label small fw-semibold mb-1">Payment Method</label>
                <select class="form-select form-select-sm" id="rep_method" name="method">
                    <option value="">All Methods</option>
                    <?php foreach ($validMethods as $m): ?>
                        <option value="<?= e($m) ?>" <?= $filterMethod === $m ? 'selected' : '' ?>><?= e(payment_method_label($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label for="rep_status" class="form-label small fw-semibold mb-1">Invoice Status</label>
                <select class="form-select form-select-sm" id="rep_status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (['unpaid' => 'Unpaid', 'partial' => 'Partial', 'paid' => 'Paid', 'void' => 'Void'] as $sVal => $sLbl): ?>
                        <option value="<?= e($sVal) ?>" <?= $filterStatus === $sVal ? 'selected' : '' ?>><?= e($sLbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="rep_patient" class="form-label small fw-semibold mb-1">Patient</label>
                <select class="form-select form-select-sm" id="rep_patient" name="patient_id">
                    <option value="0">All Patients</option>
                    <?php foreach ($patientChoices as $pc): ?>
                        <option value="<?= e((string) $pc['id']) ?>" <?= $filterPatient === (int) $pc['id'] ? 'selected' : '' ?>>
                            <?= e($pc['first_name'] . ' ' . $pc['last_name']) ?> (<?= e($pc['patient_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" name="date_preset" value="<?= e($dateState['preset']) ?>" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="bi bi-funnel me-1"></i>Filter
                </button>
            </div>
        </div>

        <?= render_date_filter_bar([
            'state'      => $dateState,
            'clear_href' => url('modules/billing/reports.php'),
            'label'      => 'Report Date Range',
        ]) ?>
    </form>
</div>

<!-- Benchmark KPIs -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="text-muted small fw-semibold">Today's Collections</div>
            <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($dailyToday)) ?></div>
            <div class="text-muted small mt-1"><?= e($todayStr) ?> (<?= e($tz->getName()) ?>)</div>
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
            <div class="text-muted small fw-semibold">This Month Collected</div>
            <div class="fs-4 fw-bold mt-1"><?= e(format_money($monthlyRev)) ?></div>
            <div class="text-muted small mt-1"><?= e($todayDt->format('F Y')) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="text-muted small fw-semibold">Filtered Collected / Pending</div>
            <div class="fs-5 fw-bold mt-1 text-success"><?= e(format_money($rangeCollected)) ?></div>
            <div class="text-muted small mt-1">Billed: <?= e(format_money($rangeBilled)) ?> &middot; <span class="text-danger">Due: <?= e(format_money($rangePending)) ?></span></div>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-8">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-bar-chart-line me-2 text-primary-sky"></i>Daily Collections by Payment Date (<?= e($dateState['summary_label']) ?>)</h3>
            <?php if (empty($dailyRows)): ?>
                <div class="text-center text-muted py-5 small">No payment receipts recorded matching these filters.</div>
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
                <div class="text-center text-muted py-5 small">No payments recorded matching these filters.</div>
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

<!-- Monthly Summary & Invoice Status -->
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-calendar3 me-2 text-primary-sky"></i>Monthly Revenue Summary (by Payment Date)</h3>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>Month</th>
                            <th class="text-center">Receipts</th>
                            <th class="text-end">Collected</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($monthlyRows)): ?>
                            <tr><td colspan="3" class="text-center text-muted py-4">No monthly payments matching filters.</td></tr>
                        <?php else: ?>
                            <?php foreach ($monthlyRows as $mr): ?>
                                <tr>
                                    <td class="fw-semibold"><?= e(date('F Y', strtotime($mr['pay_month'] . '-01'))) ?></td>
                                    <td class="text-center"><?= e((string) $mr['tx_count']) ?></td>
                                    <td class="text-end text-success fw-semibold"><?= e(format_money($mr['collected'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-card-checklist me-2 text-primary-sky"></i>Invoice Status Summary (by Invoice Date)</h3>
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
                            <tr><td colspan="4" class="text-center text-muted py-4">No invoices matching filters.</td></tr>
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

<!-- Doctor-wise Revenue -->
<div class="card-clean p-4">
    <h3 class="h6 fw-bold mb-1"><i class="bi bi-heart-pulse me-2 text-primary-sky"></i>Doctor-Wise Revenue (<?= e($dateState['summary_label']) ?>)</h3>
    <p class="text-muted small mb-3">Invoices, Billed, and Outstanding reflect Invoice Date; Collected reflects Payment Date receipts.</p>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle small mb-0">
            <thead>
                <tr>
                    <th>Doctor</th>
                    <th class="text-center">Invoices</th>
                    <th class="text-end">Billed</th>
                    <th class="text-end">Collected (Paid)</th>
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
