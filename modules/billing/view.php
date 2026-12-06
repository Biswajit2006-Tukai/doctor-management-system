<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST]);
$pdo         = get_db();

$invoiceId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$errors    = [];

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'record_payment') {
        $res = record_invoice_payment($pdo, $invoiceId, $_POST, (int) $currentUser['id']);
        if ($res['ok']) {
            set_flash(
                'success',
                sprintf(
                    'Payment recorded (%s). Invoice status is now %s.',
                    $res['receipt_number'],
                    invoice_status_meta($res['payment_status'] ?? 'paid')['label']
                )
            );
            redirect('modules/billing/view.php?id=' . $invoiceId);
        }
        $errors[] = $res['error'] ?? 'Unable to record payment.';
    } elseif ($action === 'void_invoice') {
        if (!has_role(ROLE_ADMIN)) {
            log_audit((int) $currentUser['id'], 'access_denied', 'invoice_void', $invoiceId, 'Non-admin attempted invoice void');
            redirect('unauthorized.php');
        }
        $reason = trim((string) ($_POST['void_reason'] ?? ''));
        $res    = void_invoice($pdo, $invoiceId, (int) $currentUser['id'], $reason);
        if ($res['ok']) {
            set_flash('info', 'Invoice has been voided.');
            redirect('modules/billing/view.php?id=' . $invoiceId);
        }
        $errors[] = $res['error'] ?? 'Unable to void invoice.';
    }
}

$invStmt = $pdo->prepare(
    'SELECT i.*, p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone, p.email AS patient_email, p.address AS patient_address,
            u.full_name AS doctor_name, d.specialization, d.license_number,
            iu.full_name AS issued_by_name, a.appointment_number, a.appointment_date
     FROM invoices i
     INNER JOIN patients p ON p.id = i.patient_id
     LEFT JOIN doctors d ON d.id = i.doctor_id
     LEFT JOIN users u ON u.id = d.user_id
     LEFT JOIN users iu ON iu.id = i.issued_by
     LEFT JOIN appointments a ON a.id = i.appointment_id
     WHERE i.id = ?
     LIMIT 1'
);
$invStmt->execute([$invoiceId]);
$invoice = $invStmt->fetch();

if (!$invoice) {
    set_flash('warning', 'Invoice not found.');
    redirect('modules/billing/index.php');
}

$itemsStmt = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id ASC');
$itemsStmt->execute([$invoiceId]);
$items = $itemsStmt->fetchAll();

$payStmt = $pdo->prepare(
    'SELECT ip.*, u.full_name AS received_by_name
     FROM invoice_payments ip
     LEFT JOIN users u ON u.id = ip.received_by
     WHERE ip.invoice_id = ?
     ORDER BY ip.paid_at DESC, ip.id DESC'
);
$payStmt->execute([$invoiceId]);
$payments = $payStmt->fetchAll();

$balanceDue     = max(0, round((float) $invoice['total_amount'] - (float) $invoice['paid_amount'], 2));
$statusMeta     = invoice_status_meta($invoice['payment_status']);
$idempotencyKey = bin2hex(random_bytes(16));

$pageTitle   = 'Invoice ' . $invoice['invoice_number'];
$activeMenu  = 'billing';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Billing & Invoices', 'href' => url('modules/billing/index.php')],
    ['label' => $invoice['invoice_number']],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
    <div>
        <h2 class="h4 fw-bold mb-1">
            Invoice <span class="font-monospace"><?= e($invoice['invoice_number']) ?></span>
            <span class="badge bg-<?= e($statusMeta['badge']) ?> ms-2 fs-6"><?= e($statusMeta['label']) ?></span>
        </h2>
        <p class="text-muted small mb-0">Issued <?= e(date('M j, Y h:i A', strtotime($invoice['created_at']))) ?> by <?= e($invoice['issued_by_name'] ?: 'System') ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print A4 Invoice
        </button>
        <a href="<?= e(url('modules/billing/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>All Invoices
        </a>
    </div>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small no-print"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <!-- Printable A4 Invoice Document -->
    <div class="<?= ($balanceDue > 0 && $invoice['payment_status'] !== 'void') ? 'col-lg-8' : 'col-12' ?>">
        <div class="card-clean p-4 p-md-5 mb-4">
            <!-- A4 Clinic Header -->
            <div class="d-flex flex-wrap justify-content-between align-items-start border-bottom pb-4 mb-4 gap-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="brand-mark"><i class="bi bi-hospital"></i></span>
                    <div>
                        <h3 class="h5 fw-bold mb-0"><?= e(APP_NAME) ?></h3>
                        <div class="text-muted small"><?= e(APP_SUBTITLE) ?></div>
                        <div class="text-muted small">Tax / Practice Invoice</div>
                    </div>
                </div>
                <div class="text-md-end">
                    <div class="text-uppercase small text-muted fw-bold">Invoice Number</div>
                    <div class="fs-5 fw-bold font-monospace"><?= e($invoice['invoice_number']) ?></div>
                    <div class="small text-muted">Date: <?= e(date('Y-m-d', strtotime($invoice['created_at']))) ?></div>
                    <div class="mt-1"><span class="badge bg-<?= e($statusMeta['badge']) ?>"><?= e(strtoupper($statusMeta['label'])) ?></span></div>
                </div>
            </div>

            <!-- Bill To & Visit Metadata -->
            <div class="row g-3 mb-4 small">
                <div class="col-sm-6">
                    <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.72rem;">Billed To</div>
                    <div class="fw-bold fs-6"><?= e($invoice['first_name'] . ' ' . $invoice['last_name']) ?></div>
                    <div>Patient ID: <code><?= e($invoice['patient_code']) ?></code></div>
                    <div>Phone: <?= e($invoice['patient_phone']) ?></div>
                    <?php if (!empty($invoice['patient_email'])): ?>
                        <div>Email: <?= e($invoice['patient_email']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($invoice['patient_address'])): ?>
                        <div>Address: <?= e($invoice['patient_address']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-sm-6 text-sm-end">
                    <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.72rem;">Clinical Reference</div>
                    <div>Doctor: <strong><?= e($invoice['doctor_name'] ?: 'General Clinic') ?></strong></div>
                    <?php if (!empty($invoice['specialization'])): ?>
                        <div class="text-muted"><?= e($invoice['specialization']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($invoice['appointment_number'])): ?>
                        <div>Appointment: <code><?= e($invoice['appointment_number']) ?></code> (<?= e($invoice['appointment_date']) ?>)</div>
                    <?php endif; ?>
                    <?php if (!empty($invoice['payment_method'])): ?>
                        <div>Latest Method: <strong><?= e(payment_method_label($invoice['payment_method'])) ?></strong></div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Line Items -->
            <div class="table-responsive mb-4">
                <table class="table table-bordered align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Service Type</th>
                            <th>Description</th>
                            <th class="text-center">Qty</th>
                            <th class="text-end">Unit Price</th>
                            <th class="text-end">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $idx => $item): ?>
                            <tr>
                                <td><?= e((string) ($idx + 1)) ?></td>
                                <td><?= e(invoice_item_type_label($item['item_type'])) ?></td>
                                <td class="fw-semibold"><?= e($item['description']) ?></td>
                                <td class="text-center"><?= e((string) $item['quantity']) ?></td>
                                <td class="text-end"><?= e(format_money($item['unit_price'])) ?></td>
                                <td class="text-end fw-semibold"><?= e(format_money($item['line_total'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Totals Summary -->
            <div class="row justify-content-end">
                <div class="col-sm-6 col-md-5">
                    <dl class="row small mb-0">
                        <dt class="col-6 text-muted">Subtotal</dt>
                        <dd class="col-6 text-end"><?= e(format_money($invoice['subtotal'])) ?></dd>
                        <dt class="col-6 text-muted">Discount</dt>
                        <dd class="col-6 text-end text-danger">-<?= e(format_money($invoice['discount_amount'])) ?></dd>
                        <dt class="col-6 text-muted">Tax</dt>
                        <dd class="col-6 text-end"><?= e(format_money($invoice['tax_amount'])) ?></dd>
                        <dt class="col-6 border-top pt-2 fw-bold fs-6">Total</dt>
                        <dd class="col-6 border-top pt-2 text-end fw-bold fs-6"><?= e(format_money($invoice['total_amount'])) ?></dd>
                        <dt class="col-6 text-success">Paid Amount</dt>
                        <dd class="col-6 text-end text-success fw-semibold"><?= e(format_money($invoice['paid_amount'])) ?></dd>
                        <dt class="col-6 border-top pt-2 fw-bold">Balance Due</dt>
                        <dd class="col-6 border-top pt-2 text-end fw-bold <?= $balanceDue > 0 ? 'text-danger' : 'text-success' ?>">
                            <?= e(format_money($balanceDue)) ?>
                        </dd>
                    </dl>
                </div>
            </div>

            <?php if (!empty($invoice['notes'])): ?>
                <div class="mt-4 pt-3 border-top small text-muted">
                    <strong>Notes:</strong> <?= nl2br(e($invoice['notes'])) ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Payment History -->
        <div class="card-clean p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-clock-history me-2 text-primary-sky"></i>Payment History</h3>
                <span class="badge badge-neutral"><?= e((string) count($payments)) ?> transactions</span>
            </div>

            <?php if (empty($payments)): ?>
                <p class="text-muted small mb-0">No payments recorded for this invoice yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle small mb-0">
                        <thead>
                            <tr>
                                <th>Receipt #</th>
                                <th>Paid At</th>
                                <th>Method</th>
                                <th>UPI Reference</th>
                                <th>Amount</th>
                                <th>Received By</th>
                                <th class="text-end no-print">Receipt</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($payments as $pay): ?>
                                <tr>
                                    <td class="font-monospace fw-semibold"><?= e($pay['receipt_number']) ?></td>
                                    <td class="text-nowrap"><?= e(date('M j, Y h:i A', strtotime($pay['paid_at']))) ?></td>
                                    <td><span class="badge bg-sky-soft"><?= e(payment_method_label($pay['payment_method'])) ?></span></td>
                                    <td>
                                        <?php if (!empty($pay['upi_reference'])): ?>
                                            <code><?= e($pay['upi_reference']) ?></code>
                                            <div class="text-muted" style="font-size: 0.7rem;">Manual entry</div>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-bold text-success"><?= e(format_money($pay['amount'])) ?></td>
                                    <td><?= e($pay['received_by_name'] ?: '-') ?></td>
                                    <td class="text-end no-print">
                                        <a href="<?= e(url('modules/billing/receipt.php?id=' . (int) $pay['id'])) ?>" class="btn btn-outline-primary btn-sm">
                                            <i class="bi bi-printer me-1"></i>Receipt
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Record Payment Sidebar -->
    <?php if ($balanceDue > 0 && $invoice['payment_status'] !== 'void'): ?>
        <div class="col-lg-4 no-print">
            <div class="card-clean p-4 mb-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-cash-coin me-2 text-primary-sky"></i>Record Payment</h3>

                <div class="alert alert-info small py-2 mb-3">
                    Remaining Balance: <strong><?= e(format_money($balanceDue)) ?></strong>
                </div>

                <form method="post" action="<?= e(url('modules/billing/view.php?id=' . $invoiceId)) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="record_payment">
                    <input type="hidden" name="idempotency_key" value="<?= e($idempotencyKey) ?>">

                    <div class="mb-3">
                        <label for="pay_amount" class="form-label small fw-semibold">Amount to Record (<?= e(APP_CURRENCY_SYMBOL) ?>) *</label>
                        <input
                            type="number"
                            step="0.01"
                            min="0.01"
                            max="<?= e(number_format($balanceDue, 2, '.', '')) ?>"
                            class="form-control form-control-sm"
                            id="pay_amount"
                            name="amount"
                            value="<?= e(number_format($balanceDue, 2, '.', '')) ?>"
                            required
                        >
                    </div>

                    <div class="mb-3">
                        <label for="pay_method" class="form-label small fw-semibold">Payment Method *</label>
                        <select class="form-select form-select-sm" id="pay_method" name="payment_method" required>
                            <option value="cash">Cash</option>
                            <option value="upi">UPI (Manual Reference)</option>
                            <option value="card">Card</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="insurance">Insurance</option>
                            <option value="other">Other</option>
                        </select>
                    </div>

                    <div class="mb-3 d-none" id="payUpiGroup">
                        <label for="pay_upi_ref" class="form-label small fw-semibold">UPI Reference / UTR *</label>
                        <input type="text" class="form-control form-control-sm" id="pay_upi_ref" name="upi_reference" placeholder="e.g. UTR9876543210">
                        <div class="form-text" style="font-size: 0.72rem;">
                            Stored as a manual reference for reconciliation; no automatic gateway verification is performed.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="pay_notes" class="form-label small fw-semibold">Notes (Optional)</label>
                        <input type="text" class="form-control form-control-sm" id="pay_notes" name="notes" placeholder="Counter payment note">
                    </div>

                    <button type="submit" class="btn btn-primary w-100 fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i>Record Payment
                    </button>
                </form>
            </div>

            <?php if (has_role(ROLE_ADMIN) && (float) $invoice['paid_amount'] == 0.0): ?>
                <div class="card-clean p-4 border-danger-subtle">
                    <h3 class="h6 fw-bold text-danger mb-2">Void Unpaid Invoice</h3>
                    <p class="small text-muted mb-3">Voiding cancels this unpaid invoice and frees any linked appointment from billing lock.</p>
                    <form
                        method="post"
                        action="<?= e(url('modules/billing/view.php?id=' . $invoiceId)) ?>"
                        data-confirm="Void unpaid invoice <?= e($invoice['invoice_number']) ?>? This cannot be undone."
                        data-confirm-variant="danger"
                    >
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="void_invoice">
                        <input type="hidden" name="void_reason" value="Voided by System Admin">
                        <button type="submit" class="btn btn-outline-danger btn-sm w-100">
                            <i class="bi bi-x-octagon me-1"></i>Void Invoice
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const methodSel = document.getElementById('pay_method');
    const upiGroup = document.getElementById('payUpiGroup');
    const upiInput = document.getElementById('pay_upi_ref');
    if (methodSel && upiGroup && upiInput) {
        const sync = () => {
            const isUpi = methodSel.value === 'upi';
            upiGroup.classList.toggle('d-none', !isUpi);
            upiInput.required = isUpi;
        };
        methodSel.addEventListener('change', sync);
        sync();
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
