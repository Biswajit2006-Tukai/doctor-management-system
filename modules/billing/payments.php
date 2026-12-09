<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST]);
$pdo         = get_db();

$dateState     = resolve_date_filter($_GET, 'all');
$search        = trim((string) ($_GET['q'] ?? ''));
$filterMethod  = trim((string) ($_GET['method'] ?? ''));
$filterStatus  = trim((string) ($_GET['status'] ?? ''));
$filterPatient = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;

$sortMap = [
    'receipt' => 'ip.receipt_number',
    'invoice' => 'i.invoice_number',
    'patient' => 'p.last_name',
    'method'  => 'ip.payment_method',
    'amount'  => 'ip.amount',
    'paid_at' => 'ip.paid_at',
];
$sort = (string) ($_GET['sort'] ?? 'paid_at');
if (!isset($sortMap[$sort])) {
    $sort = 'paid_at';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

// Strictly filter by Payment Date (ip.paid_at)
date_filter_apply_sql('ip.paid_at', $dateState, 'datetime', $whereSql, $params);

if ($search !== '') {
    $whereSql .= ' AND (ip.receipt_number LIKE ? OR i.invoice_number LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR ip.upi_reference LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
}
$validMethods = ['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'];
if (in_array($filterMethod, $validMethods, true)) {
    $whereSql .= ' AND ip.payment_method = ?';
    $params[]  = $filterMethod;
}
if (in_array($filterStatus, ['unpaid', 'partial', 'paid', 'void'], true)) {
    $whereSql .= ' AND i.payment_status = ?';
    $params[]  = $filterStatus;
}
if ($filterPatient > 0) {
    $whereSql .= ' AND i.patient_id = ?';
    $params[]  = $filterPatient;
}

if (isset($_GET['export']) && $_GET['export'] === 'csv' && empty($dateState['error'])) {
    $filename = 'medcore_payments_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Receipt #', 'Payment Date', 'Invoice #', 'Invoice Date', 'Invoice Status', 'Patient Code', 'Patient Name', 'Doctor', 'Method', 'UPI Reference', 'Amount Paid', 'Received By', 'Notes']);

    $expSql = 'SELECT ip.receipt_number, ip.paid_at, i.invoice_number, i.created_at AS invoice_date, i.payment_status,
                      p.patient_code, CONCAT(p.first_name, " ", p.last_name) AS patient_name,
                      COALESCE(du.full_name, "General Clinic") AS doctor_name,
                      ip.payment_method, ip.upi_reference, ip.amount,
                      COALESCE(ru.full_name, "-") AS received_by, ip.notes
               FROM invoice_payments ip
               INNER JOIN invoices i ON i.id = ip.invoice_id
               INNER JOIN patients p ON p.id = i.patient_id
               LEFT JOIN doctors d ON d.id = i.doctor_id
               LEFT JOIN users du ON du.id = d.user_id
               LEFT JOIN users ru ON ru.id = ip.received_by'
        . $whereSql
        . sprintf(' ORDER BY %s %s, ip.id DESC', $sortMap[$sort], strtoupper($dir));
    $expStmt = $pdo->prepare($expSql);
    $expStmt->execute($params);
    while ($row = $expStmt->fetch()) {
        fputcsv($out, [
            csv_safe_cell($row['receipt_number']),
            csv_safe_cell($row['paid_at']),
            csv_safe_cell($row['invoice_number']),
            csv_safe_cell($row['invoice_date']),
            csv_safe_cell(ucfirst($row['payment_status'])),
            csv_safe_cell($row['patient_code']),
            csv_safe_cell($row['patient_name']),
            csv_safe_cell($row['doctor_name']),
            csv_safe_cell(payment_method_label($row['payment_method'])),
            csv_safe_cell($row['upi_reference'] ?? ''),
            number_format((float) $row['amount'], 2, '.', ''),
            csv_safe_cell($row['received_by']),
            csv_safe_cell($row['notes'] ?? ''),
        ]);
    }
    fclose($out);
    log_audit(
        (int) $currentUser['id'],
        'payments_exported_csv',
        'invoice_payment',
        null,
        sprintf('Exported payment receipts CSV (%s)', $dateState['summary_label'])
    );
    exit;
}

$summaryStmt = $pdo->prepare(
    "SELECT COUNT(*) AS cnt,
            COALESCE(SUM(ip.amount), 0) AS total_collected,
            COALESCE(SUM(CASE WHEN ip.payment_method = 'cash' THEN ip.amount ELSE 0 END), 0) AS cash_total,
            COALESCE(SUM(CASE WHEN ip.payment_method != 'cash' THEN ip.amount ELSE 0 END), 0) AS digital_total
     FROM invoice_payments ip
     INNER JOIN invoices i ON i.id = ip.invoice_id
     INNER JOIN patients p ON p.id = i.patient_id" . $whereSql
);
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch() ?: ['cnt' => 0, 'total_collected' => 0, 'cash_total' => 0, 'digital_total' => 0];

$pagination = paginate_params((int) $summary['cnt'], 20);

$sql = 'SELECT ip.id, ip.invoice_id, ip.receipt_number, ip.amount, ip.payment_method, ip.upi_reference, ip.paid_at, ip.notes,
               i.invoice_number, i.payment_status, i.created_at AS invoice_date, i.patient_id,
               p.patient_code, p.first_name, p.last_name,
               COALESCE(ru.full_name, "-") AS received_by_name
        FROM invoice_payments ip
        INNER JOIN invoices i ON i.id = ip.invoice_id
        INNER JOIN patients p ON p.id = i.patient_id
        LEFT JOIN users ru ON ru.id = ip.received_by'
    . $whereSql
    . sprintf(' ORDER BY %s %s, ip.id DESC LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$payments = $stmt->fetchAll();

$patientChoices = $pdo->query(
    'SELECT DISTINCT p.id, p.patient_code, p.first_name, p.last_name
     FROM patients p
     INNER JOIN invoices i ON i.patient_id = p.id
     INNER JOIN invoice_payments ip ON ip.invoice_id = i.id
     ORDER BY p.last_name ASC, p.first_name ASC'
)->fetchAll();

$queryState = array_merge(
    [
        'q'          => $search,
        'method'     => $filterMethod,
        'status'     => $filterStatus,
        'patient_id' => $filterPatient,
        'sort'       => $sort,
        'dir'        => $dir,
        'per_page'   => $pagination['per_page'],
    ],
    date_filter_query_params($dateState)
);

$exportQuery = array_filter($queryState, static fn($v): bool => $v !== '' && $v !== null && $v !== 0);
unset($exportQuery['per_page']);
$exportQuery['export'] = 'csv';

$pageTitle   = 'Payment History & Receipts';
$activeMenu  = 'payments';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Billing & Invoices', 'href' => url('modules/billing/index.php')],
    ['label' => 'Payment History & Receipts'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Payment History &amp; Receipts</h2>
        <p class="text-muted small mb-0">Filter recorded Cash, UPI, and card receipts strictly by payment date.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/billing/index.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-receipt me-1"></i>Invoices
        </a>
        <?php if (has_role(ROLE_ADMIN)): ?>
            <a href="<?= e(url('modules/billing/reports.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-graph-up-arrow me-1"></i>Revenue Reports
            </a>
        <?php endif; ?>
        <a href="<?= e(url('modules/billing/payments.php') . '?' . http_build_query($exportQuery)) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-download me-1"></i>Export CSV
        </a>
    </div>
</div>

<!-- Summary KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Matching Receipts</div>
            <div class="fs-4 fw-bold mt-1"><?= e((string) $summary['cnt']) ?></div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Total Collected</div>
            <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($summary['total_collected'])) ?></div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Cash Receipts</div>
            <div class="fs-4 fw-bold mt-1 text-primary-sky"><?= e(format_money($summary['cash_total'])) ?></div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">UPI / Card / Other</div>
            <div class="fs-4 fw-bold mt-1 text-primary-teal"><?= e(format_money($summary['digital_total'])) ?></div>
        </div>
    </div>
</div>

<div class="card-clean p-4">
    <form method="get" action="<?= e(url('modules/billing/payments.php')) ?>" class="mb-3">
        <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
        <div class="row g-2">
            <div class="col-md-4">
                <label for="pay_q" class="form-label small fw-semibold mb-1">Search Receipt / Invoice / UPI</label>
                <input type="text" class="form-control form-control-sm" id="pay_q" name="q" value="<?= e($search) ?>" placeholder="Receipt #, Invoice #, patient, UPI ref...">
            </div>
            <div class="col-6 col-md-2">
                <label for="pay_method" class="form-label small fw-semibold mb-1">Payment Method</label>
                <select class="form-select form-select-sm" id="pay_method" name="method">
                    <option value="">All Methods</option>
                    <?php foreach ($validMethods as $m): ?>
                        <option value="<?= e($m) ?>" <?= $filterMethod === $m ? 'selected' : '' ?>><?= e(payment_method_label($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label for="pay_status" class="form-label small fw-semibold mb-1">Invoice Status</label>
                <select class="form-select form-select-sm" id="pay_status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (['paid' => 'Paid', 'partial' => 'Partial', 'unpaid' => 'Unpaid', 'void' => 'Void'] as $sVal => $sLbl): ?>
                        <option value="<?= e($sVal) ?>" <?= $filterStatus === $sVal ? 'selected' : '' ?>><?= e($sLbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="pay_patient" class="form-label small fw-semibold mb-1">Patient</label>
                <select class="form-select form-select-sm" id="pay_patient" name="patient_id">
                    <option value="0">All Patients</option>
                    <?php foreach ($patientChoices as $pc): ?>
                        <option value="<?= e((string) $pc['id']) ?>" <?= $filterPatient === (int) $pc['id'] ? 'selected' : '' ?>>
                            <?= e($pc['first_name'] . ' ' . $pc['last_name']) ?> (<?= e($pc['patient_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button type="submit" name="date_preset" value="<?= e($dateState['preset']) ?>" class="btn btn-outline-secondary btn-sm w-100" title="Filter">
                    <i class="bi bi-search"></i>
                </button>
            </div>
        </div>

        <?= render_date_filter_bar([
            'state'      => $dateState,
            'clear_href' => url('modules/billing/payments.php'),
            'label'      => 'Payment Date Range',
        ]) ?>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle small mb-0">
            <thead>
                <tr>
                    <th><?= sort_link('modules/billing/payments.php', 'receipt', 'Receipt #', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/payments.php', 'paid_at', 'Payment Date', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/payments.php', 'invoice', 'Invoice #', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/payments.php', 'patient', 'Patient', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/payments.php', 'method', 'Method', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/payments.php', 'amount', 'Amount', $sort, $dir, $queryState) ?></th>
                    <th>Received By</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($payments)): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-5">
                            <i class="bi bi-cash-stack fs-2 d-block mb-2 opacity-75"></i>
                            No payment receipts matched your criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($payments as $p): ?>
                        <?php $invMeta = invoice_status_meta($p['payment_status']); ?>
                        <tr>
                            <td class="font-monospace fw-semibold">
                                <a href="<?= e(url('modules/billing/receipt.php?id=' . (int) $p['id'])) ?>" class="text-decoration-none">
                                    <?= e($p['receipt_number']) ?>
                                </a>
                            </td>
                            <td class="text-nowrap">
                                <div><?= e(date('M j, Y', strtotime($p['paid_at']))) ?></div>
                                <div class="text-muted" style="font-size: 0.72rem;"><?= e(date('h:i A', strtotime($p['paid_at']))) ?></div>
                            </td>
                            <td>
                                <a href="<?= e(url('modules/billing/view.php?id=' . (int) $p['invoice_id'])) ?>" class="font-monospace text-decoration-none">
                                    <?= e($p['invoice_number']) ?>
                                </a>
                                <div><span class="badge bg-<?= e($invMeta['badge']) ?>" style="font-size: 0.65rem;"><?= e($invMeta['label']) ?></span></div>
                            </td>
                            <td>
                                <a href="<?= e(url('modules/patients/view.php?id=' . (int) $p['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                    <?= e($p['first_name'] . ' ' . $p['last_name']) ?>
                                </a>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= e($p['patient_code']) ?></div>
                            </td>
                            <td>
                                <div><?= e(payment_method_label($p['payment_method'])) ?></div>
                                <?php if (!empty($p['upi_reference'])): ?>
                                    <div class="text-muted font-monospace" style="font-size: 0.72rem;"><?= e($p['upi_reference']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="fw-bold text-success"><?= e(format_money($p['amount'])) ?></td>
                            <td><?= e($p['received_by_name']) ?></td>
                            <td class="text-end text-nowrap">
                                <a href="<?= e(url('modules/billing/receipt.php?id=' . (int) $p['id'])) ?>" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-printer me-1"></i>Receipt
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= render_pagination('modules/billing/payments.php', $pagination, $queryState) ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
