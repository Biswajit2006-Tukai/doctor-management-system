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

$rxId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$stmt = $pdo->prepare(
    'SELECT rx.*, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.blood_group, p.phone AS patient_phone, p.address AS patient_address, p.allergies,
            du.full_name AS doctor_name, du.phone AS doctor_phone, du.email AS doctor_email,
            d.specialization, d.qualification, d.license_number, d.room_number,
            c.consultation_number, c.chief_complaint, c.diagnosis AS consultation_diagnosis
     FROM prescriptions rx
     INNER JOIN patients p ON p.id = rx.patient_id
     INNER JOIN doctors d ON d.id = rx.doctor_id
     INNER JOIN users du ON du.id = d.user_id
     LEFT JOIN consultations c ON c.id = rx.consultation_id
     WHERE rx.id = ?
     LIMIT 1'
);
$stmt->execute([$rxId]);
$rx = $stmt->fetch();

if (!$rx) {
    set_flash('warning', 'Prescription record not found.');
    redirect('modules/prescriptions/index.php');
}

if ($isDoctorUser && (int) $rx['doctor_id'] !== $ownDoctorId) {
    log_audit((int) $currentUser['id'], 'access_denied', 'prescription_view', $rxId, 'Doctor attempted to view another doctor prescription');
    redirect('unauthorized.php');
}

$itemStmt = $pdo->prepare('SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id ASC');
$itemStmt->execute([$rxId]);
$items = $itemStmt->fetchAll();

$age      = calculate_age($rx['date_of_birth']);
$lockMeta = prescription_lock_meta($rx);

$pageTitle   = 'Prescription ' . $rx['prescription_number'];
$activeMenu  = 'prescriptions';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Prescriptions', 'href' => url('modules/prescriptions/index.php')],
    ['label' => $rx['prescription_number']],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
    <div>
        <h2 class="h4 fw-bold mb-1">
            Electronic Prescription <span class="font-monospace"><?= e($rx['prescription_number']) ?></span>
            <span class="badge bg-<?= e($lockMeta['badge']) ?> ms-2 fs-6">
                <i class="bi <?= e($lockMeta['icon']) ?> me-1" aria-hidden="true"></i><?= e($lockMeta['label']) ?>
            </span>
        </h2>
        <p class="text-muted small mb-0">Issued <?= e(date('M j, Y h:i A', strtotime($rx['issued_at']))) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?= e(url('modules/prescriptions/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>All Prescriptions
        </a>
        <?php if ($isDoctorUser && $lockMeta['editable']): ?>
            <a href="<?= e(url('modules/prescriptions/create.php?id=' . (int) $rx['id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-pencil-square me-1"></i>Edit Prescription
            </a>
        <?php endif; ?>
        <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print Prescription
        </button>
        <a href="<?= e(url('modules/prescriptions/pdf.php?id=' . (int) $rx['id'])) ?>" class="btn btn-danger btn-sm">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </a>
    </div>
</div>

<?php if (!$lockMeta['editable']): ?>
    <div class="alert alert-secondary small mb-4 no-print d-flex align-items-center gap-2">
        <i class="bi bi-lock-fill text-muted"></i>
        <span>
            <strong>Locked – View Only:</strong> This prescription was issued on <?= e(date('M j, Y', strtotime($rx['issued_at']))) ?> and is permanently locked to preserve clinical history. Viewing, printing, and PDF download remain available.
        </span>
    </div>
<?php endif; ?>

<!-- Printable Professional A4 Prescription Sheet -->
<div class="card-clean p-4 p-md-5 mx-auto" style="max-width: 880px;">
    <!-- Clinic & Doctor Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-start border-bottom pb-4 mb-4 gap-3">
        <div class="d-flex align-items-center gap-3">
            <span class="brand-mark"><i class="bi bi-hospital"></i></span>
            <div>
                <h3 class="h5 fw-bold mb-0"><?= e(APP_NAME) ?></h3>
                <div class="text-muted small"><?= e(APP_SUBTITLE) ?></div>
                <div class="font-monospace small fw-semibold text-primary-teal mt-1">
                    Rx #: <?= e($rx['prescription_number']) ?>
                </div>
            </div>
        </div>
        <div class="text-md-end small">
            <div class="fw-bold fs-6"><?= e($rx['doctor_name']) ?></div>
            <div class="text-muted">
                <?= e($rx['specialization']) ?>
                <?= !empty($rx['qualification']) ? ' &middot; ' . e($rx['qualification']) : '' ?>
            </div>
            <div>Reg / License: <code><?= e($rx['license_number']) ?></code></div>
            <?php if (!empty($rx['room_number'])): ?>
                <div class="text-muted"><?= e($rx['room_number']) ?></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Patient & Visit Metadata -->
    <div class="border rounded p-3 bg-light mb-4 small">
        <div class="row g-2">
            <div class="col-md-7">
                <div class="text-uppercase text-muted fw-bold" style="font-size: 0.7rem;">Patient Details</div>
                <div class="fw-bold fs-6">
                    <?= e($rx['first_name'] . ' ' . $rx['last_name']) ?>
                    <span class="badge badge-neutral font-monospace ms-1"><?= e($rx['patient_code']) ?></span>
                </div>
                <div class="text-muted">
                    Age/Gender: <?= $age !== null ? e((string) $age . ' yrs') : '-' ?> / <?= e(ucfirst($rx['gender'])) ?>
                    &middot; Blood: <?= e($rx['blood_group'] ?: '-') ?>
                    &middot; Phone: <?= e($rx['patient_phone']) ?>
                </div>
                <?php if (!empty($rx['patient_address'])): ?>
                    <div class="text-muted">Address: <?= e($rx['patient_address']) ?></div>
                <?php endif; ?>
            </div>
            <div class="col-md-5 text-md-end">
                <div class="text-uppercase text-muted fw-bold" style="font-size: 0.7rem;">Clinical Reference</div>
                <div>Date: <strong><?= e(date('M j, Y h:i A', strtotime($rx['issued_at']))) ?></strong></div>
                <?php if (!empty($rx['consultation_number'])): ?>
                    <div>
                        Consultation:
                        <a href="<?= e(url('modules/consultations/view.php?id=' . (int) $rx['consultation_id'])) ?>" class="font-monospace text-decoration-none">
                            <?= e($rx['consultation_number']) ?>
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (!empty($rx['diagnosis_summary'])): ?>
                    <div>Dx: <strong><?= e($rx['diagnosis_summary']) ?></strong></div>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!empty($rx['allergies'])): ?>
            <div class="alert alert-danger py-1 px-2 mt-2 mb-0 small">
                <i class="bi bi-exclamation-octagon-fill me-1"></i>
                <strong>Allergies Alert:</strong> <?= e($rx['allergies']) ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Rx Symbol & Medicines Table -->
    <div class="d-flex align-items-center gap-2 mb-3">
        <span class="fs-3 fw-bold text-primary-teal" style="font-family: Georgia, serif;">&#8478;</span>
        <h4 class="h6 fw-bold text-uppercase mb-0">Prescribed Medications</h4>
    </div>

    <div class="table-responsive mb-4">
        <table class="table table-bordered align-middle small mb-0">
            <thead>
                <tr>
                    <th style="width: 36px;">#</th>
                    <th>Medicine Name</th>
                    <th>Dosage</th>
                    <th>Frequency</th>
                    <th>Duration</th>
                    <th>Qty</th>
                    <th>Food Timing &amp; Instructions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-3">No medicine items listed.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $idx => $item): ?>
                        <tr>
                            <td class="fw-bold text-center"><?= e((string) ($idx + 1)) ?></td>
                            <td class="fw-semibold">
                                <?= e($item['medication_name']) ?>
                                <?php if (!empty($item['strength'])): ?>
                                    <span class="text-muted fw-normal">(<?= e($item['strength']) ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($item['dosage']) ?></td>
                            <td><?= e($item['frequency']) ?></td>
                            <td><?= e($item['duration']) ?></td>
                            <td><?= e($item['quantity'] ?: '-') ?></td>
                            <td>
                                <span class="badge bg-teal-soft"><?= e(food_instruction_label($item['food_instruction'] ?? 'after_food')) ?></span>
                                <?php if (!empty($item['instructions'])): ?>
                                    <div class="text-muted mt-1"><?= e($item['instructions']) ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Additional Advice & Follow-Up -->
    <?php if (!empty($rx['notes']) || !empty($rx['follow_up_date'])): ?>
        <div class="border rounded p-3 bg-light mb-4 small">
            <?php if (!empty($rx['notes'])): ?>
                <div class="fw-bold text-uppercase text-muted mb-1" style="font-size: 0.72rem;">Additional Advice &amp; Instructions</div>
                <div class="mb-2"><?= nl2br(e($rx['notes'])) ?></div>
            <?php endif; ?>
            <?php if (!empty($rx['follow_up_date'])): ?>
                <div class="text-primary-teal fw-semibold">
                    <i class="bi bi-calendar-event me-1"></i>Follow-up Visit: <?= e(date('l, M j, Y', strtotime($rx['follow_up_date']))) ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Signature & Stamp -->
    <div class="row align-items-end pt-4 mt-4 border-top">
        <div class="col-sm-7 small text-muted">
            <div>Electronically issued via <?= e(APP_NAME) ?>.</div>
            <div>Please carry this prescription on your follow-up visit.</div>
        </div>
        <div class="col-sm-5 text-sm-end mt-3 mt-sm-0">
            <div class="fs-5 fst-italic fw-semibold text-primary-teal" style="font-family: Georgia, serif;">
                <?= e($rx['doctor_signature'] ?: $rx['doctor_name']) ?>
            </div>
            <div class="border-top pt-1 mt-1 small">
                <div class="fw-bold"><?= e($rx['doctor_name']) ?></div>
                <div class="text-muted" style="font-size: 0.75rem;">
                    <?= e($rx['specialization']) ?> &middot; Reg: <?= e($rx['license_number']) ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
