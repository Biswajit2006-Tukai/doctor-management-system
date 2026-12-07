<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST]);
$pdo         = get_db();

$search        = trim((string) ($_GET['q'] ?? ''));
$filterStatus  = trim((string) ($_GET['status'] ?? ''));
$filterMethod  = trim((string) ($_GET['method'] ?? ''));
$filterPatient = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
$dateFrom      = trim((string) ($_GET['from'] ?? ''));
$dateTo        = trim((string) ($_GET['to'] ?? ''));

$sortMap = [
    'invoice_number' => 'i.invoice_number',
    'patient'        => 'p.last_name',
    'total'          => 'i.total_amount',
    'paid'           => 'i.paid_amount',
    'status'         => 'i.payment_status',
    'created_at'     => 'i.created_at',
];
$sort = (string) ($_GET['sort'] ?? 'created_at');
if (!isset($sortMap[$sort])) {
    $sort = 'created_at';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($search !== '') {
    $whereSql .= ' AND (i.invoice_number LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.phone LIKE ? OR i.upi_reference LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if (in_array($filterStatus, ['unpaid', 'partial', 'paid', 'void'], true)) {
    $whereSql .= ' AND i.payment_status = ?';
    $params[] = $filterStatus;
}
if (in_array($filterMethod, ['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'], true)) {
    $whereSql .= ' AND i.payment_method = ?';
    $params[] = $filterMethod;
}
if ($filterPatient > 0) {
    $whereSql .= ' AND i.patient_id = ?';
    $params[] = $filterPatient;
}
if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $whereSql .= ' AND DATE(i.created_at) >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $whereSql .= ' AND DATE(i.created_at) <= ?';
    $params[] = $dateTo;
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

$pagination = paginate_params((int) $summary['cnt'], 15);

$sql = 'SELECT i.*, p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone,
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

$queryState = [
    'q'          => $search,
    'status'     => $filterStatus,
    'method'     => $filterMethod,
    'patient_id' => $filterPatient,
    'from'       => $dateFrom,
    'to'         => $dateTo,
    'sort'       => $sort,
    'dir'        => $dir,
];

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
        <p class="text-muted small mb-0">Issue itemized invoices, record Cash &amp; UPI payments, and print receipts.</p>
    </div>
    <div class="d-flex gap-2">
        <?php if (has_role(ROLE_ADMIN)): ?>
            <a href="<?= e(url('modules/billing/reports.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-graph-up-arrow me-1"></i>Revenue Reports
            </a>
        <?php endif; ?>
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
            <div class="text-muted small fw-semibold">Total Collected</div>
            <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($summary['total_collected'])) ?></div>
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
    <form method="get" action="<?= e(url('modules/billing/index.php')) ?>" class="row g-2 mb-3">
        <?php if ($filterPatient > 0): ?>
            <input type="hidden" name="patient_id" value="<?= e((string) $filterPatient) ?>">
        <?php endif; ?>
        <div class="col-md-3">
            <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search invoice #, patient, UPI ref...">
        </div>
        <div class="col-md-2">
            <select class="form-select form-select-sm" name="status">
                <option value="">All Statuses</option>
                <?php foreach (['unpaid' => 'Unpaid', 'partial' => 'Partial', 'paid' => 'Paid', 'void' => 'Void'] as $sVal => $sLbl): ?>
                    <option value="<?= e($sVal) ?>" <?= $filterStatus === $sVal ? 'selected' : '' ?>><?= e($sLbl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <select class="form-select form-select-sm" name="method">
                <option value="">All Methods</option>
                <?php foreach (['cash', 'upi', 'card', 'bank_transfer', 'insurance', 'other'] as $m): ?>
                    <option value="<?= e($m) ?>" <?= $filterMethod === $m ? 'selected' : '' ?>><?= e(payment_method_label($m)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <input type="date" class="form-control form-control-sm" name="from" value="<?= e($dateFrom) ?>" title="From date">
        </div>
        <div class="col-md-2">
            <input type="date" class="form-control form-control-sm" name="to" value="<?= e($dateTo) ?>" title="To date">
        </div>
        <div class="col-md-1 d-grid">
            <button type="submit" class="btn btn-outline-secondary btn-sm" title="Filter"><i class="bi bi-search"></i></button>
        </div>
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
                    <th><?= sort_link('modules/billing/index.php', 'created_at', 'Date', $sort, $dir, $queryState) ?></th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($invoices)): ?>
                    <tr>
                        <td colspan="9" class="text-center text-muted py-5">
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
