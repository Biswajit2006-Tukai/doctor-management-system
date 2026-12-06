<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST]);
$pdo         = get_db();

$prePatientId     = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
$preAppointmentId = isset($_GET['appointment_id']) ? (int) $_GET['appointment_id'] : 0;
$preDoctorId      = 0;
$errors           = [];

if ($preAppointmentId > 0) {
    $aStmt = $pdo->prepare('SELECT patient_id, doctor_id, visit_type FROM appointments WHERE id = ? LIMIT 1');
    $aStmt->execute([$preAppointmentId]);
    if ($aRow = $aStmt->fetch()) {
        $prePatientId = (int) $aRow['patient_id'];
        $preDoctorId  = (int) $aRow['doctor_id'];
    }
}

if (is_post()) {
    require_valid_csrf();

    $res = create_invoice($pdo, $_POST, (int) $currentUser['id']);
    if ($res['ok']) {
        $msg = 'Invoice ' . $res['invoice_number'] . ' created successfully.';
        if (!empty($res['receipt_number'])) {
            $msg .= ' Receipt ' . $res['receipt_number'] . ' recorded.';
        }
        set_flash('success', $msg);
        redirect('modules/billing/view.php?id=' . (int) $res['id']);
    }

    $errors[]         = $res['error'] ?? 'Could not create invoice.';
    $prePatientId     = (int) ($_POST['patient_id'] ?? 0);
    $preAppointmentId = (int) ($_POST['appointment_id'] ?? 0);
    $preDoctorId      = (int) ($_POST['doctor_id'] ?? 0);
}

$patients = $pdo->query('SELECT id, patient_code, first_name, last_name, phone FROM patients ORDER BY id DESC LIMIT 250')->fetchAll();
$doctors  = get_doctors_list($pdo, false);

// Recent appointments without an active non-void invoice
$openAppointments = $pdo->query(
    "SELECT a.id, a.appointment_number, a.appointment_date, a.appointment_time, a.visit_type, a.patient_id, a.doctor_id,
            p.patient_code, p.first_name, p.last_name, u.full_name AS doctor_name
     FROM appointments a
     INNER JOIN patients p ON p.id = a.patient_id
     INNER JOIN doctors d ON d.id = a.doctor_id
     INNER JOIN users u ON u.id = d.user_id
     LEFT JOIN invoices i ON i.appointment_id = a.id AND i.payment_status != 'void'
     WHERE i.id IS NULL AND a.status != 'cancelled'
     ORDER BY a.appointment_date DESC, a.id DESC
     LIMIT 120"
)->fetchAll();

$doctorFeeMap = [];
foreach ($doctors as $d) {
    $consultFee  = (float) $d['consultation_fee'];
    $followUpFee = $d['follow_up_fee'] !== null ? (float) $d['follow_up_fee'] : round($consultFee * 0.5, 2);
    $doctorFeeMap[(int) $d['id']] = [
        'name'             => $d['full_name'],
        'specialization'   => $d['specialization'],
        'consultation_fee' => $consultFee,
        'follow_up_fee'    => $followUpFee,
    ];
}

$idempotencyKey = bin2hex(random_bytes(16));

$pageTitle   = 'Create Invoice';
$activeMenu  = 'billing';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Billing & Invoices', 'href' => url('modules/billing/index.php')],
    ['label' => 'Create Invoice'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Create Patient Invoice</h2>
        <p class="text-muted small mb-0">Build itemized invoices, apply consultation/follow-up fees, and optionally record Cash or UPI payments.</p>
    </div>
    <a href="<?= e(url('modules/billing/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Invoices
    </a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (empty($patients)): ?>
    <div class="alert alert-warning">
        No registered patients found. Please <a href="<?= e(url('modules/patients/index.php')) ?>">register a patient</a> first.
    </div>
<?php else: ?>
<form method="post" action="<?= e(url('modules/billing/create.php')) ?>" id="invoiceCreateForm" class="needs-validation" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="idempotency_key" value="<?= e($idempotencyKey) ?>">

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card-clean p-4 mb-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-vcard me-2 text-primary-sky"></i>1. Patient &amp; Visit Link</h3>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label for="inv_patient_id" class="form-label small fw-semibold">Patient *</label>
                        <select class="form-select form-select-sm" id="inv_patient_id" name="patient_id" required>
                            <option value="">Select Registered Patient...</option>
                            <?php foreach ($patients as $p): ?>
                                <option value="<?= e((string) $p['id']) ?>" <?= $prePatientId === (int) $p['id'] ? 'selected' : '' ?>>
                                    <?= e($p['first_name'] . ' ' . $p['last_name']) ?> (<?= e($p['patient_code']) ?> &middot; <?= e($p['phone']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="inv_doctor_id" class="form-label small fw-semibold">Doctor (for Fee Lookup &amp; Reporting)</label>
                        <select class="form-select form-select-sm" id="inv_doctor_id" name="doctor_id">
                            <option value="">None / General Clinic</option>
                            <?php foreach ($doctors as $d): ?>
                                <option value="<?= e((string) $d['id']) ?>" <?= $preDoctorId === (int) $d['id'] ? 'selected' : '' ?>>
                                    <?= e($d['full_name']) ?> (<?= e(format_money($d['consultation_fee'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="inv_appointment_id" class="form-label small fw-semibold">Link Appointment / Walk-In (Optional)</label>
                        <select class="form-select form-select-sm" id="inv_appointment_id" name="appointment_id">
                            <option value="">Standalone Invoice (Not linked to an appointment)</option>
                            <?php foreach ($openAppointments as $a): ?>
                                <option
                                    value="<?= e((string) $a['id']) ?>"
                                    data-patient="<?= e((string) $a['patient_id']) ?>"
                                    data-doctor="<?= e((string) $a['doctor_id']) ?>"
                                    data-visit-type="<?= e($a['visit_type']) ?>"
                                    <?= $preAppointmentId === (int) $a['id'] ? 'selected' : '' ?>
                                >
                                    <?= e($a['appointment_number']) ?> &mdash; <?= e($a['first_name'] . ' ' . $a['last_name']) ?> with <?= e($a['doctor_name']) ?> (<?= e($a['appointment_date']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <div class="card-clean p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-list-ul me-2 text-primary-sky"></i>2. Invoice Line Items</h3>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-primary btn-sm" id="btnAddConsultFee">
                            <i class="bi bi-plus-circle me-1"></i>Consultation Fee
                        </button>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="btnAddFollowupFee">
                            <i class="bi bi-plus-circle me-1"></i>Follow-up Fee
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="btnAddCustomItem">
                            <i class="bi bi-plus me-1"></i>Add Item
                        </button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="invoiceItemsTable">
                        <thead>
                            <tr>
                                <th style="width: 24%;">Type</th>
                                <th style="width: 38%;">Description *</th>
                                <th style="width: 12%;">Qty *</th>
                                <th style="width: 16%;">Unit Price (<?= e(APP_CURRENCY_SYMBOL) ?>) *</th>
                                <th style="width: 10%;" class="text-end">Total</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="invoiceItemsBody">
                            <!-- Initial row populated via JS or fallback -->
                        </tbody>
                    </table>
                </div>

                <div class="mt-3">
                    <label for="notes" class="form-label small fw-semibold">Invoice Notes</label>
                    <textarea class="form-control form-control-sm" id="notes" name="notes" rows="2" placeholder="Optional remarks printed on the invoice..."><?= e($_POST['notes'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card-clean p-4 mb-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-calculator me-2 text-primary-sky"></i>3. Totals &amp; Discount</h3>

                <div class="d-flex justify-content-between small mb-2">
                    <span class="text-muted">Subtotal</span>
                    <strong id="previewSubtotal"><?= e(APP_CURRENCY_SYMBOL) ?>0.00</strong>
                </div>

                <div class="mb-2">
                    <label for="discount_amount" class="form-label small fw-semibold mb-1">Discount (<?= e(APP_CURRENCY_SYMBOL) ?>)</label>
                    <input type="number" min="0" step="0.01" class="form-control form-control-sm" id="discount_amount" name="discount_amount" value="<?= e((string) ($_POST['discount_amount'] ?? '0.00')) ?>">
                </div>

                <div class="mb-3">
                    <label for="tax_amount" class="form-label small fw-semibold mb-1">Tax (<?= e(APP_CURRENCY_SYMBOL) ?>)</label>
                    <input type="number" min="0" step="0.01" class="form-control form-control-sm" id="tax_amount" name="tax_amount" value="<?= e((string) ($_POST['tax_amount'] ?? '0.00')) ?>">
                </div>

                <hr>
                <div class="d-flex justify-content-between align-items-center mb-0">
                    <span class="fw-bold">Grand Total</span>
                    <span class="fs-4 fw-bold text-primary-sky" id="previewTotal"><?= e(APP_CURRENCY_SYMBOL) ?>0.00</span>
                </div>
            </div>

            <div class="card-clean p-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-wallet2 me-2 text-primary-sky"></i>4. Initial Payment (Optional)</h3>
                <p class="text-muted small">Leave amount as <code>0</code> to save as <strong>Unpaid</strong>, or enter partial/full payment below.</p>

                <div class="mb-3">
                    <label for="initial_payment_amount" class="form-label small fw-semibold">Payment Received Now (<?= e(APP_CURRENCY_SYMBOL) ?>)</label>
                    <div class="input-group input-group-sm">
                        <input type="number" min="0" step="0.01" class="form-control" id="initial_payment_amount" name="initial_payment_amount" value="<?= e((string) ($_POST['initial_payment_amount'] ?? '0.00')) ?>">
                        <button type="button" class="btn btn-outline-primary" id="btnPayFull">Full</button>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="payment_method" class="form-label small fw-semibold">Payment Method</label>
                    <select class="form-select form-select-sm" id="payment_method" name="payment_method">
                        <option value="cash">Cash</option>
                        <option value="upi">UPI (Manual Reference)</option>
                        <option value="card">Card</option>
                        <option value="bank_transfer">Bank Transfer</option>
                        <option value="insurance">Insurance</option>
                        <option value="other">Other</option>
                    </select>
                </div>

                <div class="mb-3 d-none" id="upiReferenceGroup">
                    <label for="upi_reference" class="form-label small fw-semibold">UPI Reference / UTR Number *</label>
                    <input type="text" class="form-control form-control-sm" id="upi_reference" name="upi_reference" value="<?= e($_POST['upi_reference'] ?? '') ?>" placeholder="e.g. UPI432198765432">
                    <div class="form-text" style="font-size: 0.72rem;">
                        Manual reference recorded for reconciliation only (no automatic gateway verification).
                    </div>
                </div>

                <button type="submit" class="btn btn-primary w-100 fw-semibold">
                    <i class="bi bi-receipt-cutoff me-2"></i>Create &amp; Issue Invoice
                </button>
            </div>
        </div>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const currency = <?= json_encode(APP_CURRENCY_SYMBOL, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const doctorFees = <?= json_encode($doctorFeeMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const itemsBody = document.getElementById('invoiceItemsBody');
    const patientSel = document.getElementById('inv_patient_id');
    const doctorSel = document.getElementById('inv_doctor_id');
    const apptSel = document.getElementById('inv_appointment_id');
    const discountInp = document.getElementById('discount_amount');
    const taxInp = document.getElementById('tax_amount');
    const previewSub = document.getElementById('previewSubtotal');
    const previewTot = document.getElementById('previewTotal');
    const payAmtInp = document.getElementById('initial_payment_amount');
    const payMethodSel = document.getElementById('payment_method');
    const upiGroup = document.getElementById('upiReferenceGroup');
    const upiInp = document.getElementById('upi_reference');

    let rowIdx = 0;

    const recalcTotals = () => {
        let subtotal = 0;
        itemsBody.querySelectorAll('tr').forEach((tr) => {
            const qty = parseFloat(tr.querySelector('.item-qty')?.value || '0') || 0;
            const price = parseFloat(tr.querySelector('.item-price')?.value || '0') || 0;
            const line = Math.max(0, qty * price);
            subtotal += line;
            const totalCell = tr.querySelector('.item-line-total');
            if (totalCell) totalCell.textContent = currency + line.toFixed(2);
        });
        const discount = Math.max(0, parseFloat(discountInp.value || '0') || 0);
        const tax = Math.max(0, parseFloat(taxInp.value || '0') || 0);
        const grand = Math.max(0, subtotal - discount + tax);
        previewSub.textContent = currency + subtotal.toFixed(2);
        previewTot.textContent = currency + grand.toFixed(2);
        return grand;
    };

    const addItemRow = (type = 'consultation', desc = '', qty = 1, price = 0) => {
        const idx = rowIdx++;
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td>
                <select name="items[${idx}][item_type]" class="form-select form-select-sm">
                    <option value="consultation">Consultation</option>
                    <option value="follow_up">Follow-up</option>
                    <option value="procedure">Procedure</option>
                    <option value="lab">Lab / Test</option>
                    <option value="medication">Medication</option>
                    <option value="other">Other</option>
                </select>
            </td>
            <td><input type="text" name="items[${idx}][description]" class="form-control form-control-sm item-desc" required></td>
            <td><input type="number" name="items[${idx}][quantity]" class="form-control form-control-sm item-qty" min="1" max="1000" value="${qty}" required></td>
            <td><input type="number" name="items[${idx}][unit_price]" class="form-control form-control-sm item-price" min="0" step="0.01" value="${Number(price).toFixed(2)}" required></td>
            <td class="text-end fw-semibold item-line-total">${currency}0.00</td>
            <td class="text-end"><button type="button" class="btn btn-outline-danger btn-sm btn-remove-item" title="Remove"><i class="bi bi-x"></i></button></td>
        `;
        tr.querySelector('select').value = type;
        tr.querySelector('.item-desc').value = desc;
        tr.querySelectorAll('.item-qty, .item-price').forEach((el) => el.addEventListener('input', recalcTotals));
        tr.querySelector('.btn-remove-item').addEventListener('click', () => {
            if (itemsBody.querySelectorAll('tr').length > 1) {
                tr.remove();
                recalcTotals();
            }
        });
        itemsBody.appendChild(tr);
        recalcTotals();
    };

    document.getElementById('btnAddConsultFee')?.addEventListener('click', () => {
        const doc = doctorFees[doctorSel.value];
        const fee = doc ? doc.consultation_fee : 0;
        const label = doc ? `Consultation Fee — ${doc.name}` : 'Doctor Consultation Fee';
        addItemRow('consultation', label, 1, fee);
    });

    document.getElementById('btnAddFollowupFee')?.addEventListener('click', () => {
        const doc = doctorFees[doctorSel.value];
        const fee = doc ? doc.follow_up_fee : 0;
        const label = doc ? `Follow-up Consultation — ${doc.name}` : 'Follow-up Consultation Fee';
        addItemRow('follow_up', label, 1, fee);
    });

    document.getElementById('btnAddCustomItem')?.addEventListener('click', () => {
        addItemRow('other', '', 1, 0);
    });

    apptSel?.addEventListener('change', () => {
        const opt = apptSel.options[apptSel.selectedIndex];
        if (!opt || !opt.value) return;
        const pid = opt.getAttribute('data-patient');
        const did = opt.getAttribute('data-doctor');
        const vType = opt.getAttribute('data-visit-type');
        if (pid) patientSel.value = pid;
        if (did) doctorSel.value = did;
        const doc = doctorFees[did];
        if (doc && itemsBody.querySelectorAll('tr').length === 1) {
            const firstDesc = itemsBody.querySelector('.item-desc')?.value.trim();
            if (!firstDesc) {
                itemsBody.innerHTML = '';
                if (vType === 'follow_up') {
                    addItemRow('follow_up', `Follow-up Consultation — ${doc.name}`, 1, doc.follow_up_fee);
                } else {
                    addItemRow('consultation', `Consultation Fee — ${doc.name}`, 1, doc.consultation_fee);
                }
            }
        }
    });

    const toggleUpi = () => {
        const payVal = parseFloat(payAmtInp.value || '0') || 0;
        const isUpi = payMethodSel.value === 'upi' && payVal > 0;
        upiGroup.classList.toggle('d-none', payMethodSel.value !== 'upi');
        upiInp.required = isUpi;
    };

    payMethodSel.addEventListener('change', toggleUpi);
    payAmtInp.addEventListener('input', toggleUpi);
    discountInp.addEventListener('input', recalcTotals);
    taxInp.addEventListener('input', recalcTotals);
    document.getElementById('btnPayFull')?.addEventListener('click', () => {
        payAmtInp.value = recalcTotals().toFixed(2);
        toggleUpi();
    });

    // Seed initial default line item
    const initDoc = doctorFees[doctorSel.value];
    if (initDoc) {
        addItemRow('consultation', `Consultation Fee — ${initDoc.name}`, 1, initDoc.consultation_fee);
    } else {
        addItemRow('consultation', 'Consultation Fee', 1, 0);
    }
    toggleUpi();
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
