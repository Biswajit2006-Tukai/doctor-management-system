<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_DOCTOR]);
$pdo         = get_db();

$canManage     = in_array($currentUser['role_slug'], [ROLE_ADMIN, ROLE_RECEPTIONIST], true);
$isDoctorUser  = ($currentUser['role_slug'] === ROLE_DOCTOR);
$canClinical   = in_array($currentUser['role_slug'], [ROLE_DOCTOR, ROLE_ADMIN], true);
$ownDoctorId   = 0;

if ($isDoctorUser) {
    $docOwnRow   = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
    $ownDoctorId = $docOwnRow ? (int) $docOwnRow['id'] : 0;
}

$patientId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$stmt = $pdo->prepare('SELECT * FROM patients WHERE id = ? LIMIT 1');
$stmt->execute([$patientId]);
$patient = $stmt->fetch();

if (!$patient) {
    set_flash('warning', 'Patient record not found.');
    redirect('modules/patients/index.php');
}

if ($isDoctorUser && !doctor_owns_patient($pdo, $ownDoctorId, $patientId)) {
    log_audit((int) $currentUser['id'], 'access_denied', 'patient_view', $patientId, 'Doctor attempted to view unassigned patient record');
    redirect('unauthorized.php');
}

$apptSql = 'SELECT a.*, u.full_name AS doctor_name, d.specialization
            FROM appointments a
            INNER JOIN doctors d ON d.id = a.doctor_id
            INNER JOIN users u ON u.id = d.user_id
            WHERE a.patient_id = ?';
$apptParams = [$patientId];
if ($isDoctorUser) {
    $apptSql .= ' AND a.doctor_id = ?';
    $apptParams[] = $ownDoctorId;
}
$apptSql .= ' ORDER BY a.appointment_date DESC, a.appointment_time DESC';
$apptStmt = $pdo->prepare($apptSql);
$apptStmt->execute($apptParams);
$visits = $apptStmt->fetchAll();

$patientConsultations = [];
$patientPrescriptions = [];
if ($canClinical) {
    $clinicalHist = get_patient_clinical_history($pdo, $patientId, $isDoctorUser ? $ownDoctorId : null);
    $patientConsultations = $clinicalHist['consultations'];
    $patientPrescriptions = $clinicalHist['prescriptions'];
}

$patientInvoices = [];
if ($canManage) {
    $invStmt = $pdo->prepare(
        'SELECT i.*, u.full_name AS doctor_name
         FROM invoices i
         LEFT JOIN doctors d ON d.id = i.doctor_id
         LEFT JOIN users u ON u.id = d.user_id
         WHERE i.patient_id = ?
         ORDER BY i.created_at DESC'
    );
    $invStmt->execute([$patientId]);
    $patientInvoices = $invStmt->fetchAll();
}

$doctorConsultHref = 'modules/consultations/form.php?patient_id=' . (int) $patient['id'];
if ($isDoctorUser && $ownDoctorId > 0) {
    $consultCtx        = resolve_doctor_patient_consultation_context($pdo, $ownDoctorId, $patientId);
    $doctorConsultHref = $consultCtx['href'];
}

$age         = calculate_age($patient['date_of_birth']);
$pageTitle   = 'Patient History: ' . $patient['first_name'] . ' ' . $patient['last_name'];
$activeMenu  = 'patients';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Patient Directory', 'href' => url('modules/patients/index.php')],
    ['label' => $patient['patient_code']],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">
            <?= e($patient['first_name'] . ' ' . $patient['last_name']) ?>
            <span class="badge badge-neutral font-monospace ms-2 fs-6"><?= e($patient['patient_code']) ?></span>
        </h2>
        <p class="text-muted small mb-0">Patient Demographics &amp; Visit History</p>
    </div>
    <div class="d-flex gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print History
        </button>
        <a href="<?= e(url('modules/patients/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to Directory
        </a>
        <?php if ($isDoctorUser && $ownDoctorId > 0): ?>
            <a href="<?= e(url($doctorConsultHref)) ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-clipboard2-pulse me-1"></i>Start Consultation
            </a>
            <a href="<?= e(url('modules/prescriptions/create.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-capsule me-1"></i>New Prescription
            </a>
        <?php endif; ?>
        <?php if ($canManage): ?>
            <a href="<?= e(url('modules/patients/index.php?edit=' . (int) $patient['id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-pencil me-1"></i>Edit Profile
            </a>
            <a href="<?= e(url('modules/appointments/index.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-calendar-plus me-1"></i>Book Appointment
            </a>
            <a href="<?= e(url('modules/billing/create.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-receipt me-1"></i>Create Invoice
            </a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card-clean p-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-vcard me-2 text-primary-teal"></i>Patient Profile</h3>
            <dl class="row small mb-0">
                <dt class="col-5 text-muted">Patient ID</dt>
                <dd class="col-7"><code><?= e($patient['patient_code']) ?></code></dd>
                <dt class="col-5 text-muted">Age / DOB</dt>
                <dd class="col-7"><?= $age !== null ? e((string) $age . ' yrs') : '-' ?> (<?= e($patient['date_of_birth'] ?: 'Not set') ?>)</dd>
                <dt class="col-5 text-muted">Gender</dt>
                <dd class="col-7"><?= e(ucfirst($patient['gender'])) ?></dd>
                <dt class="col-5 text-muted">Blood Group</dt>
                <dd class="col-7"><?= e($patient['blood_group'] ?: '-') ?></dd>
                <dt class="col-5 text-muted">Phone</dt>
                <dd class="col-7"><?= e($patient['phone']) ?></dd>
                <dt class="col-5 text-muted">Email</dt>
                <dd class="col-7"><?= e($patient['email'] ?: '-') ?></dd>
                <dt class="col-5 text-muted">Address</dt>
                <dd class="col-7"><?= e($patient['address'] ?: '-') ?></dd>
                <dt class="col-5 text-muted">Emergency</dt>
                <dd class="col-7">
                    <?= e($patient['emergency_contact_name'] ?: '-') ?>
                    <?= !empty($patient['emergency_contact_phone']) ? ' (' . e($patient['emergency_contact_phone']) . ')' : '' ?>
                </dd>
                <dt class="col-5 text-muted">Allergies</dt>
                <dd class="col-7 text-danger fw-semibold"><?= e($patient['allergies'] ?: 'None recorded') ?></dd>
                <dt class="col-5 text-muted">History Notes</dt>
                <dd class="col-7"><?= e($patient['medical_history_notes'] ?: 'None recorded') ?></dd>
            </dl>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card-clean p-4" id="visit-history">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-calendar2-week me-2 text-primary-teal"></i>Appointment &amp; Walk-In History</h3>
                <span class="badge badge-neutral"><?= e((string) count($visits)) ?> visits</span>
            </div>

            <?php if (empty($visits)): ?>
                <div class="text-center text-muted py-5 small">
                    <i class="bi bi-calendar-x fs-2 d-block mb-2"></i>
                    No appointments or walk-in visits recorded for this patient yet.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Ref / Token</th>
                                <th>Date &amp; Time</th>
                                <th>Doctor</th>
                                <th>Type</th>
                                <th>Status</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($visits as $v): ?>
                                <?php $meta = appointment_status_meta($v['status']); ?>
                                <tr>
                                    <td>
                                        <div class="font-monospace fw-semibold"><?= e($v['appointment_number']) ?></div>
                                        <?php if (!empty($v['token_code'])): ?>
                                            <span class="badge bg-teal-soft"><?= e($v['token_code']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><?= e($v['appointment_date']) ?></div>
                                        <div class="text-muted"><?= e(format_time_12h($v['appointment_time'])) ?></div>
                                    </td>
                                    <td>
                                        <div><?= e($v['doctor_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($v['specialization']) ?></div>
                                    </td>
                                    <td>
                                        <?= (int) $v['is_walk_in'] === 1 ? '<span class="badge badge-walkin">Walk-In</span>' : '<span class="badge badge-appointment">' . e(visit_type_label($v['visit_type'])) . '</span>' ?>
                                    </td>
                                    <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                                    <td class="text-muted"><?= e($v['reason'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($canManage): ?>
            <div class="card-clean p-4 mt-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-receipt me-2 text-primary-sky"></i>Patient Invoice History</h3>
                    <div class="d-flex gap-2 no-print">
                        <a href="<?= e(url('modules/billing/index.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-outline-secondary btn-sm">Filter in Billing</a>
                        <a href="<?= e(url('modules/billing/create.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-primary btn-sm">New Invoice</a>
                    </div>
                </div>
                <?php if (empty($patientInvoices)): ?>
                    <p class="text-muted small mb-0">No invoices issued for this patient yet.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle small mb-0">
                            <thead>
                                <tr>
                                    <th>Invoice #</th>
                                    <th>Date</th>
                                    <th>Doctor</th>
                                    <th>Total</th>
                                    <th>Paid</th>
                                    <th>Status</th>
                                    <th class="text-end no-print">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($patientInvoices as $pinv): ?>
                                    <?php $im = invoice_status_meta($pinv['payment_status']); ?>
                                    <tr>
                                        <td class="font-monospace fw-semibold"><?= e($pinv['invoice_number']) ?></td>
                                        <td><?= e(date('M j, Y', strtotime($pinv['created_at']))) ?></td>
                                        <td><?= e($pinv['doctor_name'] ?: 'General') ?></td>
                                        <td><?= e(format_money($pinv['total_amount'])) ?></td>
                                        <td class="text-success fw-semibold"><?= e(format_money($pinv['paid_amount'])) ?></td>
                                        <td><span class="badge bg-<?= e($im['badge']) ?>"><?= e($im['label']) ?></span></td>
                                        <td class="text-end no-print">
                                            <a href="<?= e(url('modules/billing/view.php?id=' . (int) $pinv['id'])) ?>" class="btn btn-outline-primary btn-sm">View</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($canClinical): ?>
            <div class="card-clean p-4 mt-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-clipboard2-pulse me-2 text-primary-teal"></i>Consultation History</h3>
                    <div class="d-flex gap-2 no-print">
                        <a href="<?= e(url('modules/consultations/index.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-outline-secondary btn-sm">Filter All</a>
                        <?php if ($isDoctorUser && $ownDoctorId > 0): ?>
                            <a href="<?= e(url($doctorConsultHref)) ?>" class="btn btn-primary btn-sm">Start Consultation</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (empty($patientConsultations)): ?>
                    <p class="text-muted small mb-0">No consultations recorded for this patient yet.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle small mb-0">
                            <thead>
                                <tr>
                                    <th>Consult #</th>
                                    <th>Date</th>
                                    <th>Doctor</th>
                                    <th>Chief Complaint &amp; Diagnosis</th>
                                    <th>Status</th>
                                    <th class="text-end no-print">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($patientConsultations as $pc): ?>
                                    <?php $cm = consultation_status_meta($pc['status']); ?>
                                    <tr>
                                        <td class="font-monospace fw-semibold"><?= e($pc['consultation_number'] ?: ('CON-' . (int) $pc['id'])) ?></td>
                                        <td><?= e(date('M j, Y', strtotime($pc['created_at']))) ?></td>
                                        <td><?= e($pc['doctor_name']) ?></td>
                                        <td>
                                            <div class="fw-semibold"><?= e($pc['chief_complaint']) ?></div>
                                            <div class="text-muted" style="font-size: 0.74rem;">Dx: <?= e($pc['diagnosis'] ?: 'Pending') ?></div>
                                        </td>
                                        <td><span class="badge bg-<?= e($cm['badge']) ?>"><?= e($cm['label']) ?></span></td>
                                        <td class="text-end no-print">
                                            <a href="<?= e(url('modules/consultations/view.php?id=' . (int) $pc['id'])) ?>" class="btn btn-outline-primary btn-sm">View</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card-clean p-4 mt-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-capsule me-2 text-primary-teal"></i>Electronic Prescriptions</h3>
                    <div class="d-flex gap-2 no-print">
                        <a href="<?= e(url('modules/prescriptions/index.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-outline-secondary btn-sm">Filter All</a>
                        <?php if ($isDoctorUser && $ownDoctorId > 0): ?>
                            <a href="<?= e(url('modules/prescriptions/create.php?patient_id=' . (int) $patient['id'])) ?>" class="btn btn-primary btn-sm">New Prescription</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (empty($patientPrescriptions)): ?>
                    <p class="text-muted small mb-0">No prescriptions issued for this patient yet.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle small mb-0">
                            <thead>
                                <tr>
                                    <th>Rx #</th>
                                    <th>Issued</th>
                                    <th>Doctor</th>
                                    <th>Consultation</th>
                                    <th>Items</th>
                                    <th>Status</th>
                                    <th class="text-end no-print">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($patientPrescriptions as $prx): ?>
                                    <?php $prxLock = prescription_lock_meta($prx); ?>
                                    <tr>
                                        <td class="font-monospace fw-semibold"><?= e($prx['prescription_number']) ?></td>
                                        <td><?= e(date('M j, Y', strtotime($prx['issued_at']))) ?></td>
                                        <td><?= e($prx['doctor_name']) ?></td>
                                        <td><?= e($prx['consultation_number'] ?: 'Direct Rx') ?></td>
                                        <td><span class="badge bg-teal-soft"><?= e((string) $prx['item_count']) ?> medicines</span></td>
                                        <td class="text-nowrap">
                                            <span class="badge bg-<?= e($prxLock['badge']) ?>">
                                                <i class="bi <?= e($prxLock['icon']) ?> me-1" aria-hidden="true"></i><?= e($prxLock['label']) ?>
                                            </span>
                                        </td>
                                        <td class="text-end text-nowrap no-print">
                                            <a href="<?= e(url('modules/prescriptions/view.php?id=' . (int) $prx['id'])) ?>" class="btn btn-outline-secondary btn-sm">View / Print</a>
                                            <a href="<?= e(url('modules/prescriptions/pdf.php?id=' . (int) $prx['id'])) ?>" class="btn btn-outline-danger btn-sm">PDF</a>
                                            <?php if ($isDoctorUser && $ownDoctorId > 0 && (int) $prx['doctor_id'] === $ownDoctorId && $prxLock['editable']): ?>
                                                <a href="<?= e(url('modules/prescriptions/create.php?id=' . (int) $prx['id'])) ?>" class="btn btn-outline-primary btn-sm">Edit</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
