<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST]);
$pdo         = get_db();

$dateState     = resolve_date_filter($_GET, 'all');
$dateBasis     = ((string) ($_GET['date_basis'] ?? 'invoice')) === 'payment' ? 'payment' : 'invoice';
$search        = trim((string) ($_GET['q'] ?? ''));
$filterStatus  = trim((string) ($_GET['status'] ?? ''));
$filterMethod  = trim((string) ($_GET['method'] ?? ''));
$filterPatient = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;

$sortMap = [
    'invoice_number' => 'i.invoice_number',
    'patient'        => 'p.last_name',
    'total'          => 'i.total_amount',
    'paid'           => 'i.paid_amount',
    'status'         => 'i.payment_status',
    'created_at'     => 'i.created_at',
    'paid_at'        => 'i.paid_at',
];
$sort = (string) ($_GET['sort'] ?? 'created_at');
if (!isset($sortMap[$sort])) {
    $sort = 'created_at';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($search !== '') {
    $whereSql .= ' AND (i.invoice_number LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR p.phone LIKE ? OR i.upi_reference LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
}
if (in_array($filterStatus, ['unpaid', 'partial', 'paid', 'void'], true)) {
    $whereSql .= ' AND i.payment_status = ?';
    $params[]  = $filterStatus;
}
if ($filterPatient > 0) {
    $whereSql .= ' AND i.patient_id = ?';
    $params[]  = $filterPatient;
}

$validMethods = ['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'];
$hasMethod    = in_array($filterMethod, $validMethods, true);

if ($dateBasis === 'payment') {
    if (!empty($dateState['error'])) {
        $whereSql .= ' AND 1 = 0';
    } elseif ($dateState['active']) {
        $paySubSql = 'SELECT 1 FROM invoice_payments ipf WHERE ipf.invoice_id = i.id';
        date_filter_apply_sql('ipf.paid_at', $dateState, 'datetime', $paySubSql, $params);
        if ($hasMethod) {
            $paySubSql .= ' AND ipf.payment_method = ?';
            $params[]   = $filterMethod;
        }
        $whereSql .= " AND EXISTS ($paySubSql)";
    } elseif ($hasMethod) {
        $whereSql .= ' AND EXISTS (SELECT 1 FROM invoice_payments ipf WHERE ipf.invoice_id = i.id AND ipf.payment_method = ?)';
        $params[]  = $filterMethod;
    }
} else {
    date_filter_apply_sql('i.created_at', $dateState, 'datetime', $whereSql, $params);
    if ($hasMethod) {
        $whereSql .= ' AND i.payment_method = ?';
        $params[]  = $filterMethod;
    }
}

// Handle CSV Export before HTML output
if (isset($_GET['export']) && $_GET['export'] === 'csv' && empty($dateState['error'])) {
    $filename = 'medcore_invoices_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Invoice #', 'Invoice Date', 'Last Payment Date', 'Patient Code', 'Patient Name', 'Doctor', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Balance Due', 'Method', 'UPI Reference', 'Status']);

    $expSql = 'SELECT i.invoice_number, i.created_at, i.paid_at, p.patient_code,
                      CONCAT(p.first_name, " ", p.last_name) AS patient_name,
                      COALESCE(u.full_name, "General Clinic") AS doctor_name,
                      i.subtotal, i.discount_amount, i.tax_amount, i.total_amount, i.paid_amount,
                      i.payment_method, i.upi_reference, i.payment_status
               FROM invoices i
               INNER JOIN patients p ON p.id = i.patient_id
               LEFT JOIN doctors d ON d.id = i.doctor_id
               LEFT JOIN users u ON u.id = d.user_id'
        . $whereSql
        . sprintf(' ORDER BY %s %s, i.id DESC', $sortMap[$sort], strtoupper($dir));
    $expStmt = $pdo->prepare($expSql);
    $expStmt->execute($params);
    while ($row = $expStmt->fetch()) {
        $bal = $row['payment_status'] === 'void'
            ? 0.0
            : max(0.0, round((float) $row['total_amount'] - (float) $row['paid_amount'], 2));
        fputcsv($out, [
            csv_safe_cell($row['invoice_number']),
            csv_safe_cell($row['created_at']),
            csv_safe_cell($row['paid_at'] ?? ''),
            csv_safe_cell($row['patient_code']),
            csv_safe_cell($row['patient_name']),
            csv_safe_cell($row['doctor_name']),
            number_format((float) $row['subtotal'], 2, '.', ''),
            number_format((float) $row['discount_amount'], 2, '.', ''),
            number_format((float) $row['tax_amount'], 2, '.', ''),
            number_format((float) $row['total_amount'], 2, '.', ''),
            number_format((float) $row['paid_amount'], 2, '.', ''),
            number_format($bal, 2, '.', ''),
            csv_safe_cell(payment_method_label($row['payment_method'])),
            csv_safe_cell($row['upi_reference'] ?? ''),
            csv_safe_cell(ucfirst($row['payment_status'])),
        ]);
    }
    fclose($out);
    log_audit(
        (int) $currentUser['id'],
        'invoices_exported_csv',
        'invoice',
        null,
        sprintf('Exported invoices CSV (%s: %s)', $dateBasis, $dateState['summary_label'])
    );
    exit;
}

$summaryStmt = $pdo->prepare(
    "SELECT COUNT(*) AS cnt,
            COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.total_amount ELSE 0 END), 0) AS total_billed,
            COALESCE(SUM(CASE WHEN i.payment_status != 'void' THEN i.paid_amount ELSE 0 END), 0) AS total_collected,
            COALESCE(SUM(CASE WHEN i.payment_status IN ('unpaid','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_pending
     FROM invoices i
     INNER JOIN patients p ON p.id = i.patient_id" . $whereSql
);
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch() ?: ['cnt' => 0, 'total_billed' => 0, 'total_collected' => 0, 'total_pending' => 0];

$paymentsCollectedInRange = null;
if ($dateBasis === 'payment') {
    $payJoinSql = 'SELECT COALESCE(SUM(ip.amount), 0)
                   FROM invoice_payments ip
                   INNER JOIN invoices i ON i.id = ip.invoice_id
                   INNER JOIN patients p ON p.id = i.patient_id
                   WHERE 1=1';
    $payParams  = [];
    if ($search !== '') {
        $payJoinSql .= ' AND (i.invoice_number LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR p.phone LIKE ? OR i.upi_reference LIKE ?)';
        $like = '%' . $search . '%';
        array_push($payParams, $like, $like, $like, $like, $like, $like, $like);
    }
    if (in_array($filterStatus, ['unpaid', 'partial', 'paid', 'void'], true)) {
        $payJoinSql .= ' AND i.payment_status = ?';
        $payParams[] = $filterStatus;
    }
    if ($filterPatient > 0) {
        $payJoinSql .= ' AND i.patient_id = ?';
        $payParams[] = $filterPatient;
    }
    if ($hasMethod) {
        $payJoinSql .= ' AND ip.payment_method = ?';
        $payParams[] = $filterMethod;
    }
    date_filter_apply_sql('ip.paid_at', $dateState, 'datetime', $payJoinSql, $payParams);
    $paySumStmt = $pdo->prepare($payJoinSql);
    $paySumStmt->execute($payParams);
    $paymentsCollectedInRange = (float) $paySumStmt->fetchColumn();
}

$pagination = paginate_params((int) $summary['cnt'], 20);

$sql = 'SELECT i.id, i.invoice_number, i.patient_id, i.doctor_id, i.total_amount, i.paid_amount,
               i.payment_status, i.payment_method, i.upi_reference, i.paid_at, i.created_at,
               p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone,
               u.full_name AS doctor_name, a.appointment_number
        FROM invoices i
        INNER JOIN patients p ON p.id = i.patient_id
        LEFT JOIN doctors d ON d.id = i.doctor_id
        LEFT JOIN users u ON u.id = d.user_id
        LEFT JOIN appointments a ON a.id = i.appointment_id'
    . $whereSql
    . sprintf(' ORDER BY %s %s, i.id DESC LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$invoices = $stmt->fetchAll();

$patientChoices = $pdo->query(
    'SELECT DISTINCT p.id, p.patient_code, p.first_name, p.last_name
     FROM patients p
     INNER JOIN invoices i ON i.patient_id = p.id
     ORDER BY p.last_name ASC, p.first_name ASC'
)->fetchAll();

$queryState = array_merge(
    [
        'q'          => $search,
        'status'     => $filterStatus,
        'method'     => $filterMethod,
        'patient_id' => $filterPatient,
        'date_basis' => $dateBasis,
        'sort'       => $sort,
        'dir'        => $dir,
        'per_page'   => $pagination['per_page'],
    ],
    date_filter_query_params($dateState)
);

$exportQuery = array_filter($queryState, static fn($v): bool => $v !== '' && $v !== null && $v !== 0);
unset($exportQuery['per_page']);
$exportQuery['export'] = 'csv';

$pageTitle   = 'Billing & Invoices';
$activeMenu  = 'billing';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Billing & Invoices'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Billing &amp; Invoice Management</h2>
        <p class="text-muted small mb-0">Issue itemized invoices, filter by invoice or payment date, and print receipts.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/billing/payments.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-receipt-cutoff me-1"></i>Payment History &amp; Receipts
        </a>
        <?php if (has_role(ROLE_ADMIN)): ?>
            <a href="<?= e(url('modules/billing/reports.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-graph-up-arrow me-1"></i>Revenue Reports
            </a>
        <?php endif; ?>
        <a href="<?= e(url('modules/billing/index.php') . '?' . http_build_query($exportQuery)) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-download me-1"></i>Export CSV
        </a>
        <a href="<?= e(url('modules/billing/create.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-circle me-1"></i>Create Invoice
        </a>
    </div>
</div>

<!-- Summary KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Matching Invoices</div>
            <div class="fs-4 fw-bold mt-1"><?= e((string) $summary['cnt']) ?></div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Total Billed</div>
            <div class="fs-4 fw-bold mt-1 text-primary-sky"><?= e(format_money($summary['total_billed'])) ?></div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">
                <?= $paymentsCollectedInRange !== null ? 'Payments Collected (Date Range)' : 'Total Collected' ?>
            </div>
            <div class="fs-4 fw-bold mt-1 text-success">
                <?= e(format_money($paymentsCollectedInRange !== null ? $paymentsCollectedInRange : $summary['total_collected'])) ?>
            </div>
            <?php if ($paymentsCollectedInRange !== null): ?>
                <div class="text-muted" style="font-size: 0.72rem;">Invoice lifetime paid: <?= e(format_money($summary['total_collected'])) ?></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Pending Balance</div>
            <div class="fs-4 fw-bold mt-1 text-danger"><?= e(format_money($summary['total_pending'])) ?></div>
        </div>
    </div>
</div>

<div class="card-clean p-4">
    <form method="get" action="<?= e(url('modules/billing/index.php')) ?>" class="mb-3">
        <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
        <div class="row g-2">
            <div class="col-md-3">
                <label for="bill_q" class="form-label small fw-semibold mb-1">Search</label>
                <input type="text" class="form-control form-control-sm" id="bill_q" name="q" value="<?= e($search) ?>" placeholder="Invoice #, patient, UPI ref...">
            </div>
            <div class="col-6 col-md-2">
                <label for="bill_basis" class="form-label small fw-semibold mb-1">Date Field</label>
                <select class="form-select form-select-sm" id="bill_basis" name="date_basis">
                    <option value="invoice" <?= $dateBasis === 'invoice' ? 'selected' : '' ?>>Invoice Date</option>
                    <option value="payment" <?= $dateBasis === 'payment' ? 'selected' : '' ?>>Payment Date</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label for="bill_status" class="form-label small fw-semibold mb-1">Invoice Status</label>
                <select class="form-select form-select-sm" id="bill_status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (['unpaid' => 'Unpaid', 'partial' => 'Partial', 'paid' => 'Paid', 'void' => 'Void'] as $sVal => $sLbl): ?>
                        <option value="<?= e($sVal) ?>" <?= $filterStatus === $sVal ? 'selected' : '' ?>><?= e($sLbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label for="bill_method" class="form-label small fw-semibold mb-1">Payment Method</label>
                <select class="form-select form-select-sm" id="bill_method" name="method">
                    <option value="">All Methods</option>
                    <?php foreach ($validMethods as $m): ?>
                        <option value="<?= e($m) ?>" <?= $filterMethod === $m ? 'selected' : '' ?>><?= e(payment_method_label($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label for="bill_patient" class="form-label small fw-semibold mb-1">Patient</label>
                <select class="form-select form-select-sm" id="bill_patient" name="patient_id">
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
            'clear_href' => url('modules/billing/index.php'),
            'label'      => $dateBasis === 'payment' ? 'Payment Date Range' : 'Invoice Date Range',
        ]) ?>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle small mb-0">
            <thead>
                <tr>
                    <th><?= sort_link('modules/billing/index.php', 'invoice_number', 'Invoice #', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/index.php', 'patient', 'Patient', $sort, $dir, $queryState) ?></th>
                    <th>Doctor / Visit</th>
                    <th><?= sort_link('modules/billing/index.php', 'total', 'Total', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/index.php', 'paid', 'Paid / Due', $sort, $dir, $queryState) ?></th>
                    <th>Method</th>
                    <th><?= sort_link('modules/billing/index.php', 'status', 'Status', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/index.php', 'created_at', 'Invoice Date', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/billing/index.php', 'paid_at', 'Last Paid', $sort, $dir, $queryState) ?></th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invoices)): ?>
                    <tr>
                        <td colspan="10" class="text-center text-muted py-5">
                            <i class="bi bi-receipt fs-2 d-block mb-2 opacity-75"></i>
                            No invoices found matching your criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($invoices as $inv): ?>
                        <?php
                        $meta    = invoice_status_meta($inv['payment_status']);
                        $balance = max(0, round((float) $inv['total_amount'] - (float) $inv['paid_amount'], 2));
                        ?>
                        <tr>
                            <td class="font-monospace fw-semibold">
                                <a href="<?= e(url('modules/billing/view.php?id=' . (int) $inv['id'])) ?>" class="text-decoration-none">
                                    <?= e($inv['invoice_number']) ?>
                                </a>
                            </td>
                            <td>
                                <a href="<?= e(url('modules/patients/view.php?id=' . (int) $inv['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                    <?= e($inv['first_name'] . ' ' . $inv['last_name']) ?>
                                </a>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= e($inv['patient_code']) ?></div>
                            </td>
                            <td>
                                <div><?= e($inv['doctor_name'] ?: 'General Clinic') ?></div>
                                <?php if (!empty($inv['appointment_number'])): ?>
                                    <div class="text-muted font-monospace" style="font-size: 0.74rem;"><?= e($inv['appointment_number']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="fw-semibold"><?= e(format_money($inv['total_amount'])) ?></td>
                            <td>
                                <div class="text-success fw-semibold"><?= e(format_money($inv['paid_amount'])) ?></div>
                                <?php if ($balance > 0 && $inv['payment_status'] !== 'void'): ?>
                                    <div class="text-danger" style="font-size: 0.74rem;">Due: <?= e(format_money($balance)) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= e(payment_method_label($inv['payment_method'])) ?></div>
                                <?php if (!empty($inv['upi_reference'])): ?>
                                    <div class="text-muted font-monospace" style="font-size: 0.72rem;"><?= e($inv['upi_reference']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                            <td class="text-muted text-nowrap"><?= e(date('M j, Y', strtotime($inv['created_at']))) ?></td>
                            <td class="text-muted text-nowrap">
                                <?= !empty($inv['paid_at']) ? e(date('M j, Y', strtotime((string) $inv['paid_at']))) : '-' ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="<?= e(url('modules/billing/view.php?id=' . (int) $inv['id'])) ?>" class="btn btn-outline-primary btn-sm" title="View / Pay / Print">
                                    <i class="bi bi-eye me-1"></i>View
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= render_pagination('modules/billing/index.php', $pagination, $queryState) ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
