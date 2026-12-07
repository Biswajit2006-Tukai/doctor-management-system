<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_DOCTOR, ROLE_ADMIN]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$ownDoctorId  = 0;
if ($isDoctorUser) {
    $docProfile  = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
    $ownDoctorId = $docProfile ? (int) $docProfile['id'] : 0;
}

$consultationId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$stmt = $pdo->prepare(
    'SELECT c.*, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.blood_group, p.phone AS patient_phone, p.allergies, p.medical_history_notes,
            du.full_name AS doctor_name, d.specialization, d.qualification, d.license_number, d.room_number,
            a.appointment_number, a.appointment_date, a.appointment_time, a.token_code
     FROM consultations c
     INNER JOIN patients p ON p.id = c.patient_id
     INNER JOIN doctors d ON d.id = c.doctor_id
     INNER JOIN users du ON du.id = d.user_id
     LEFT JOIN appointments a ON a.id = c.appointment_id
     WHERE c.id = ?
     LIMIT 1'
);
$stmt->execute([$consultationId]);
$consultation = $stmt->fetch();

if (!$consultation) {
    set_flash('warning', 'Consultation record not found.');
    redirect('modules/consultations/index.php');
}

if ($isDoctorUser && (int) $consultation['doctor_id'] !== $ownDoctorId) {
    log_audit((int) $currentUser['id'], 'access_denied', 'consultation_view', $consultationId, 'Doctor attempted to view another doctor consultation');
    redirect('unauthorized.php');
}

$rxStmt = $pdo->prepare(
    'SELECT rx.*, (SELECT COUNT(*) FROM prescription_items pi WHERE pi.prescription_id = rx.id) AS item_count
     FROM prescriptions rx
     WHERE rx.consultation_id = ?
     ORDER BY rx.issued_at DESC, rx.id DESC'
);
$rxStmt->execute([$consultationId]);
$linkedPrescriptions = $rxStmt->fetchAll();

$editableRxId = null;
$hasLockedRx  = false;
foreach ($linkedPrescriptions as $lrx) {
    if (is_prescription_editable($lrx)) {
        $editableRxId = (int) $lrx['id'];
        break;
    }
    $hasLockedRx = true;
}

$statusMeta = consultation_status_meta($consultation['status']);
$age        = calculate_age($consultation['date_of_birth']);
$cNumber    = $consultation['consultation_number'] ?: ('CON-' . (int) $consultation['id']);

$pageTitle   = 'Consultation ' . $cNumber;
$activeMenu  = 'consultations';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Consultations', 'href' => url('modules/consultations/index.php')],
    ['label' => $cNumber],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
    <div>
        <h2 class="h4 fw-bold mb-1">
            Consultation <span class="font-monospace"><?= e($cNumber) ?></span>
            <span class="badge bg-<?= e($statusMeta['badge']) ?> ms-2 fs-6"><?= e($statusMeta['label']) ?></span>
        </h2>
        <p class="text-muted small mb-0">
            Recorded <?= e(date('M j, Y h:i A', strtotime($consultation['created_at']))) ?>
            <?php if (!empty($consultation['completed_at'])): ?>
                &middot; Completed <?= e(date('M j, Y h:i A', strtotime($consultation['completed_at']))) ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?= e(url('modules/consultations/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to List
        </a>
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print Summary
        </button>
        <?php if ($isDoctorUser): ?>
            <a href="<?= e(url('modules/consultations/form.php?id=' . (int) $consultation['id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-pencil-square me-1"></i>Edit Consultation
            </a>
            <?php if ($editableRxId !== null): ?>
                <a href="<?= e(url('modules/prescriptions/create.php?id=' . $editableRxId)) ?>" class="btn btn-primary btn-sm">
                    <i class="bi bi-pencil-square me-1"></i>Edit Today's Rx
                </a>
            <?php elseif (!$hasLockedRx): ?>
                <a href="<?= e(url('modules/prescriptions/create.php?consultation_id=' . (int) $consultation['id'])) ?>" class="btn btn-primary btn-sm">
                    <i class="bi bi-capsule me-1"></i>Write Prescription
                </a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card-clean p-4 mb-4">
            <!-- Header Banner -->
            <div class="d-flex flex-wrap justify-content-between align-items-start border-bottom pb-3 mb-4 gap-2">
                <div>
                    <div class="text-uppercase text-muted small fw-bold">Patient</div>
                    <h3 class="h5 fw-bold mb-1">
                        <a href="<?= e(url('modules/patients/view.php?id=' . (int) $consultation['patient_id'])) ?>" class="text-decoration-none">
                            <?= e($consultation['first_name'] . ' ' . $consultation['last_name']) ?>
                        </a>
                        <span class="badge badge-neutral font-monospace ms-1"><?= e($consultation['patient_code']) ?></span>
                    </h3>
                    <div class="small text-muted">
                        <?= $age !== null ? e((string) $age . ' yrs') : '-' ?> &middot; <?= e(ucfirst($consultation['gender'])) ?>
                        &middot; Blood Group: <?= e($consultation['blood_group'] ?: '-') ?>
                        &middot; Phone: <?= e($consultation['patient_phone']) ?>
                    </div>
                </div>
                <div class="text-sm-end small">
                    <div class="fw-bold"><?= e($consultation['doctor_name']) ?></div>
                    <div class="text-muted"><?= e($consultation['specialization']) ?><?= !empty($consultation['qualification']) ? ' &middot; ' . e($consultation['qualification']) : '' ?></div>
                    <?php if (!empty($consultation['appointment_number'])): ?>
                        <div class="mt-1">Visit Ref: <code><?= e($consultation['appointment_number']) ?></code> <?= !empty($consultation['token_code']) ? '(' . e($consultation['token_code']) . ')' : '' ?></div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($consultation['allergies'])): ?>
                <div class="alert alert-danger py-2 px-3 small mb-4">
                    <i class="bi bi-exclamation-octagon-fill me-1"></i>
                    <strong>Known Allergies:</strong> <?= e($consultation['allergies']) ?>
                </div>
            <?php endif; ?>

            <!-- Vitals Strip -->
            <div class="row g-2 mb-4">
                <div class="col-6 col-sm-3">
                    <div class="border rounded p-2 text-center bg-light">
                        <div class="text-muted" style="font-size: 0.72rem;">Blood Pressure</div>
                        <div class="fw-bold small"><?= e($consultation['vitals_bp'] ?: '-') ?></div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="border rounded p-2 text-center bg-light">
                        <div class="text-muted" style="font-size: 0.72rem;">Temperature</div>
                        <div class="fw-bold small"><?= e($consultation['vitals_temp'] ?: '-') ?></div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="border rounded p-2 text-center bg-light">
                        <div class="text-muted" style="font-size: 0.72rem;">Pulse</div>
                        <div class="fw-bold small"><?= e($consultation['vitals_pulse'] ?: '-') ?></div>
                    </div>
                </div>
                <div class="col-6 col-sm-3">
                    <div class="border rounded p-2 text-center bg-light">
                        <div class="text-muted" style="font-size: 0.72rem;">Weight</div>
                        <div class="fw-bold small"><?= e($consultation['vitals_weight'] ?: '-') ?></div>
                    </div>
                </div>
            </div>

            <!-- Clinical Details -->
            <div class="mb-3">
                <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.74rem;">Chief Complaint</div>
                <div class="fw-semibold"><?= e($consultation['chief_complaint']) ?></div>
            </div>

            <?php if (!empty($consultation['symptoms'])): ?>
                <div class="mb-3">
                    <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.74rem;">Symptoms &amp; Present Illness</div>
                    <div class="small"><?= nl2br(e($consultation['symptoms'])) ?></div>
                </div>
            <?php endif; ?>

            <?php if (!empty($consultation['examination_notes'])): ?>
                <div class="mb-3">
                    <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.74rem;">Clinical Examination Notes</div>
                    <div class="small"><?= nl2br(e($consultation['examination_notes'])) ?></div>
                </div>
            <?php endif; ?>

            <div class="mb-3 p-3 rounded border bg-light">
                <div class="text-uppercase text-primary-teal fw-bold mb-1" style="font-size: 0.74rem;">Diagnosis</div>
                <div class="fw-semibold"><?= nl2br(e($consultation['diagnosis'] ?: 'Pending diagnosis')) ?></div>
            </div>

            <?php if (!empty($consultation['treatment_plan'])): ?>
                <div class="mb-3">
                    <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.74rem;">Treatment Plan</div>
                    <div class="small"><?= nl2br(e($consultation['treatment_plan'])) ?></div>
                </div>
            <?php endif; ?>

            <?php if (!empty($consultation['clinical_notes'])): ?>
                <div class="mb-3">
                    <div class="text-uppercase text-muted fw-bold mb-1" style="font-size: 0.74rem;">Additional Clinical Notes</div>
                    <div class="small text-muted"><?= nl2br(e($consultation['clinical_notes'])) ?></div>
                </div>
            <?php endif; ?>

            <?php if (!empty($consultation['follow_up_date'])): ?>
                <div class="mt-4 pt-3 border-top small">
                    <i class="bi bi-calendar-event text-primary-teal me-1"></i>
                    <strong>Follow-up Scheduled:</strong> <?= e(date('l, M j, Y', strtotime($consultation['follow_up_date']))) ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Right Column: Patient Medical History & Linked Prescriptions -->
    <div class="col-lg-4">
        <div class="card-clean p-4 mb-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-journal-text me-2 text-primary-teal"></i>Patient Medical History</h3>
            <div class="small">
                <?= nl2br(e($consultation['medical_history_notes'] ?: 'No chronic conditions or medical history recorded on patient profile.')) ?>
            </div>
        </div>

        <div class="card-clean p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-capsule me-2 text-primary-teal"></i>Linked Prescriptions</h3>
                <?php if ($isDoctorUser): ?>
                    <?php if ($editableRxId !== null): ?>
                        <a href="<?= e(url('modules/prescriptions/create.php?id=' . $editableRxId)) ?>" class="btn btn-outline-primary btn-sm no-print">
                            <i class="bi bi-pencil-square me-1"></i>Edit Today's Rx
                        </a>
                    <?php elseif (!$hasLockedRx): ?>
                        <a href="<?= e(url('modules/prescriptions/create.php?consultation_id=' . (int) $consultation['id'])) ?>" class="btn btn-outline-primary btn-sm no-print">
                            <i class="bi bi-plus-lg"></i> New Rx
                        </a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if (empty($linkedPrescriptions)): ?>
                <p class="text-muted small mb-0">No prescriptions linked to this consultation yet.</p>
            <?php else: ?>
                <div class="d-flex flex-column gap-2">
                    <?php foreach ($linkedPrescriptions as $rx): ?>
                        <?php $rxLockMeta = prescription_lock_meta($rx); ?>
                        <div class="border rounded p-3 small">
                            <div class="d-flex justify-content-between align-items-center mb-1 gap-2">
                                <a href="<?= e(url('modules/prescriptions/view.php?id=' . (int) $rx['id'])) ?>" class="fw-bold font-monospace text-decoration-none">
                                    <?= e($rx['prescription_number']) ?>
                                </a>
                                <span class="badge bg-teal-soft"><?= e((string) $rx['item_count']) ?> items</span>
                            </div>
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-2">
                                <span class="text-muted"><?= e(date('M j, Y h:i A', strtotime($rx['issued_at']))) ?></span>
                                <span class="badge bg-<?= e($rxLockMeta['badge']) ?>" style="font-size: 0.68rem;">
                                    <i class="bi <?= e($rxLockMeta['icon']) ?> me-1" aria-hidden="true"></i><?= e($rxLockMeta['label']) ?>
                                </span>
                            </div>
                            <div class="d-flex gap-2 no-print">
                                <a href="<?= e(url('modules/prescriptions/view.php?id=' . (int) $rx['id'])) ?>" class="btn btn-outline-secondary btn-sm flex-fill">View / Print</a>
                                <a href="<?= e(url('modules/prescriptions/pdf.php?id=' . (int) $rx['id'])) ?>" class="btn btn-outline-primary btn-sm flex-fill">PDF</a>
                                <?php if ($isDoctorUser && $rxLockMeta['editable']): ?>
                                    <a href="<?= e(url('modules/prescriptions/create.php?id=' . (int) $rx['id'])) ?>" class="btn btn-outline-success btn-sm flex-fill">Edit</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
