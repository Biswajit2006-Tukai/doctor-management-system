<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST]);
$pdo         = get_db();

$paymentId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$stmt = $pdo->prepare(
    'SELECT ip.*, i.invoice_number, i.total_amount, i.paid_amount, i.payment_status,
            p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone,
            u.full_name AS received_by_name, du.full_name AS doctor_name
     FROM invoice_payments ip
     INNER JOIN invoices i ON i.id = ip.invoice_id
     INNER JOIN patients p ON p.id = i.patient_id
     LEFT JOIN doctors d ON d.id = i.doctor_id
     LEFT JOIN users du ON du.id = d.user_id
     LEFT JOIN users u ON u.id = ip.received_by
     WHERE ip.id = ?
     LIMIT 1'
);
$stmt->execute([$paymentId]);
$receipt = $stmt->fetch();

if (!$receipt) {
    set_flash('warning', 'Payment receipt not found.');
    redirect('modules/billing/index.php');
}

$balanceRemaining = max(0, round((float) $receipt['total_amount'] - (float) $receipt['paid_amount'], 2));

$pageTitle   = 'Receipt ' . $receipt['receipt_number'];
$activeMenu  = 'billing';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Billing & Invoices', 'href' => url('modules/billing/index.php')],
    ['label' => $receipt['invoice_number'], 'href' => url('modules/billing/view.php?id=' . (int) $receipt['invoice_id'])],
    ['label' => 'Receipt ' . $receipt['receipt_number']],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 no-print">
    <a href="<?= e(url('modules/billing/view.php?id=' . (int) $receipt['invoice_id'])) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Invoice
    </a>
    <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
        <i class="bi bi-printer me-1"></i>Print Payment Receipt
    </button>
</div>

<div class="card-clean p-4 p-md-5 mx-auto" style="max-width: 680px;">
    <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-4">
        <div class="d-flex align-items-center gap-3">
            <span class="brand-mark"><i class="bi bi-hospital"></i></span>
            <div>
                <h2 class="h5 fw-bold mb-0"><?= e(APP_NAME) ?></h2>
                <div class="text-muted small">Official Payment Receipt</div>
            </div>
        </div>
        <div class="text-end">
            <div class="small text-muted text-uppercase fw-bold">Receipt #</div>
            <div class="fw-bold font-monospace fs-5"><?= e($receipt['receipt_number']) ?></div>
            <div class="small text-muted"><?= e(date('M j, Y h:i A', strtotime($receipt['paid_at']))) ?></div>
        </div>
    </div>

    <dl class="row small mb-4">
        <dt class="col-5 text-muted">Patient Name</dt>
        <dd class="col-7 fw-semibold"><?= e($receipt['first_name'] . ' ' . $receipt['last_name']) ?> (<code><?= e($receipt['patient_code']) ?></code>)</dd>
        <dt class="col-5 text-muted">Phone</dt>
        <dd class="col-7"><?= e($receipt['patient_phone']) ?></dd>
        <dt class="col-5 text-muted">Invoice Number</dt>
        <dd class="col-7 font-monospace"><?= e($receipt['invoice_number']) ?></dd>
        <dt class="col-5 text-muted">Doctor</dt>
        <dd class="col-7"><?= e($receipt['doctor_name'] ?: 'General Clinic') ?></dd>
        <dt class="col-5 text-muted">Payment Method</dt>
        <dd class="col-7 fw-semibold"><?= e(payment_method_label($receipt['payment_method'])) ?></dd>
        <?php if (!empty($receipt['upi_reference'])): ?>
            <dt class="col-5 text-muted">UPI Reference</dt>
            <dd class="col-7"><code><?= e($receipt['upi_reference']) ?></code> <span class="text-muted">(Manually recorded)</span></dd>
        <?php endif; ?>
        <dt class="col-5 text-muted">Received By</dt>
        <dd class="col-7"><?= e($receipt['received_by_name'] ?: 'Staff') ?></dd>
    </dl>

    <div class="border rounded p-3 bg-light mb-3">
        <div class="d-flex justify-content-between align-items-center">
            <span class="fw-bold">Amount Paid (This Receipt)</span>
            <span class="fs-4 fw-bold text-success"><?= e(format_money($receipt['amount'])) ?></span>
        </div>
        <div class="d-flex justify-content-between small text-muted mt-2 pt-2 border-top">
            <span>Invoice Total: <?= e(format_money($receipt['total_amount'])) ?></span>
            <span>Remaining Balance: <strong><?= e(format_money($balanceRemaining)) ?></strong></span>
        </div>
    </div>

    <?php if (!empty($receipt['notes'])): ?>
        <div class="small text-muted mb-3"><strong>Note:</strong> <?= e($receipt['notes']) ?></div>
    <?php endif; ?>

    <div class="text-center text-muted small pt-3 border-top">
        Thank you for visiting <?= e(APP_NAME) ?>.
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
