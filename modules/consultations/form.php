<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser   = require_role([ROLE_DOCTOR]);
$pdo           = get_db();
$doctorProfile = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);

if (!$doctorProfile) {
    set_flash('warning', 'Your Doctor profile has not been linked yet. Contact the System Admin.');
    redirect('dashboards/doctor.php');
}

$ownDoctorId        = (int) $doctorProfile['id'];
$hasConsultIdParam  = array_key_exists('id', $_GET);
$hasApptIdParam     = array_key_exists('appointment_id', $_GET);
$hasPatientIdParam  = array_key_exists('patient_id', $_GET);
$consultationId     = $hasConsultIdParam ? (int) $_GET['id'] : 0;
$appointmentId      = $hasApptIdParam ? (int) $_GET['appointment_id'] : 0;
$patientId          = $hasPatientIdParam ? (int) $_GET['patient_id'] : 0;
$requestedPatientId = $patientId;

if (!is_post()) {
    if ($hasConsultIdParam && $consultationId <= 0) {
        set_flash('danger', 'Invalid consultation ID specified.');
        redirect('modules/consultations/index.php');
    }
    if ($hasApptIdParam && $appointmentId <= 0) {
        set_flash('danger', 'Invalid appointment ID specified.');
        redirect('modules/consultations/index.php');
    }
    if ($hasPatientIdParam && $patientId <= 0) {
        set_flash('danger', 'Invalid patient ID specified. Please choose a valid assigned patient.');
        redirect('modules/consultations/index.php');
    }
}

$consultation  = null;
$appointment   = null;
$patient       = null;
$errors        = [];
$resumedNotice = null;

// 1. Load existing consultation if editing
if ($consultationId > 0) {
    $cStmt = $pdo->prepare('SELECT * FROM consultations WHERE id = ? LIMIT 1');
    $cStmt->execute([$consultationId]);
    $consultation = $cStmt->fetch() ?: null;

    if (!$consultation) {
        set_flash('warning', 'Consultation record not found.');
        redirect('modules/consultations/index.php');
    }
    if ((int) $consultation['doctor_id'] !== $ownDoctorId) {
        log_audit((int) $currentUser['id'], 'access_denied', 'consultation', $consultationId, 'Doctor attempted to access another doctor consultation');
        redirect('unauthorized.php');
    }
    if ($requestedPatientId > 0 && (int) $consultation['patient_id'] !== $requestedPatientId) {
        set_flash('danger', 'Consultation does not belong to the requested patient.');
        redirect('modules/consultations/index.php');
    }

    $patientId     = (int) $consultation['patient_id'];
    $appointmentId = !empty($consultation['appointment_id']) ? (int) $consultation['appointment_id'] : 0;
}

// 2. If started from an appointment, verify ownership & check if consultation already exists
if ($appointmentId > 0) {
    $aStmt = $pdo->prepare('SELECT * FROM appointments WHERE id = ? LIMIT 1');
    $aStmt->execute([$appointmentId]);
    $appointment = $aStmt->fetch() ?: null;

    if (!$appointment) {
        set_flash('warning', 'Appointment record not found.');
        redirect('modules/consultations/index.php');
    }
    if ((int) $appointment['doctor_id'] !== $ownDoctorId) {
        log_audit((int) $currentUser['id'], 'access_denied', 'appointment_consultation', $appointmentId, 'Doctor attempted to start consultation for another doctor appointment');
        redirect('unauthorized.php');
    }
    if ($requestedPatientId > 0 && (int) $appointment['patient_id'] !== $requestedPatientId) {
        set_flash('danger', 'Selected appointment does not belong to the requested patient.');
        redirect('modules/consultations/index.php');
    }

    $patientId = (int) $appointment['patient_id'];

    if ($consultation === null) {
        $exStmt = $pdo->prepare('SELECT * FROM consultations WHERE appointment_id = ? LIMIT 1');
        $exStmt->execute([$appointmentId]);
        $existingForAppt = $exStmt->fetch() ?: null;
        if ($existingForAppt) {
            $consultation   = $existingForAppt;
            $consultationId = (int) $existingForAppt['id'];
        } elseif (in_array($appointment['status'], ['cancelled', 'no_show'], true)) {
            set_flash('warning', 'Cannot start a consultation for a ' . appointment_status_meta($appointment['status'])['label'] . ' appointment.');
            redirect('modules/consultations/index.php');
        }
    }
}

// 3. Handle POST submission
if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_consultation') {
        $submitAction = (string) ($_POST['submit_action'] ?? 'save');
        $postData     = $_POST;
        $postData['submit_mode'] = ($submitAction === 'complete') ? 'complete' : 'save';
        if ($submitAction === 'save_and_prescribe') {
            $postData['submit_mode'] = 'complete';
        }

        $res = save_consultation($pdo, $postData, $ownDoctorId, (int) $currentUser['id']);
        if ($res['ok']) {
            if ($submitAction === 'save_and_prescribe') {
                set_flash('success', 'Consultation ' . $res['consultation_number'] . ' saved. Continue creating the electronic prescription below.');
                redirect('modules/prescriptions/create.php?consultation_id=' . (int) $res['id']);
            }
            $msg = ($res['status'] === 'completed')
                ? 'Consultation ' . $res['consultation_number'] . ' saved and marked Completed.'
                : 'Consultation ' . $res['consultation_number'] . ' saved as In Progress.';
            set_flash('success', $msg);
            redirect('modules/consultations/view.php?id=' . (int) $res['id']);
        }

        $errors[]  = $res['error'] ?? 'Could not save consultation.';
        $patientId = (int) ($_POST['patient_id'] ?? $patientId);
        $appointmentId = !empty($_POST['appointment_id']) ? (int) $_POST['appointment_id'] : $appointmentId;

        $consultation = [
            'id'                => (int) ($_POST['consultation_id'] ?? $consultationId),
            'consultation_number' => $consultation['consultation_number'] ?? '',
            'patient_id'        => $patientId,
            'appointment_id'    => $appointmentId ?: null,
            'chief_complaint'   => trim((string) ($_POST['chief_complaint'] ?? '')),
            'symptoms'          => trim((string) ($_POST['symptoms'] ?? '')),
            'vitals_bp'         => trim((string) ($_POST['vitals_bp'] ?? '')),
            'vitals_temp'       => trim((string) ($_POST['vitals_temp'] ?? '')),
            'vitals_pulse'      => trim((string) ($_POST['vitals_pulse'] ?? '')),
            'vitals_weight'     => trim((string) ($_POST['vitals_weight'] ?? '')),
            'examination_notes' => trim((string) ($_POST['examination_notes'] ?? '')),
            'diagnosis'         => trim((string) ($_POST['diagnosis'] ?? '')),
            'treatment_plan'    => trim((string) ($_POST['treatment_plan'] ?? '')),
            'clinical_notes'    => trim((string) ($_POST['clinical_notes'] ?? '')),
            'follow_up_date'    => trim((string) ($_POST['follow_up_date'] ?? '')),
            'status'            => $consultation['status'] ?? 'in_progress',
        ];
    }
}

// 4. Load patient if selected & enforce doctor patient ownership
if ($patientId > 0) {
    $pStmt = $pdo->prepare('SELECT * FROM patients WHERE id = ? LIMIT 1');
    $pStmt->execute([$patientId]);
    $patient = $pStmt->fetch() ?: null;

    if (!$patient) {
        set_flash('danger', 'Patient record not found.');
        redirect('modules/consultations/index.php');
    }

    if ($appointment === null && $consultation === null && !doctor_owns_patient($pdo, $ownDoctorId, $patientId)) {
        log_audit((int) $currentUser['id'], 'access_denied', 'patient_consultation', $patientId, 'Doctor attempted consultation for unassigned patient');
        redirect('unauthorized.php');
    }

    // Resolve any existing in-progress consultation or open appointment when navigated via patient_id
    if (!is_post() && $consultation === null && $appointment === null) {
        $ctx = resolve_doctor_patient_consultation_context($pdo, $ownDoctorId, $patientId);
        if ($ctx['consultation_id'] !== null) {
            $resStmt = $pdo->prepare('SELECT * FROM consultations WHERE id = ? AND doctor_id = ? LIMIT 1');
            $resStmt->execute([$ctx['consultation_id'], $ownDoctorId]);
            $resumedCon = $resStmt->fetch() ?: null;
            if ($resumedCon) {
                $consultation   = $resumedCon;
                $consultationId = (int) $resumedCon['id'];
                $appointmentId  = !empty($resumedCon['appointment_id']) ? (int) $resumedCon['appointment_id'] : 0;
                if ($appointmentId > 0) {
                    $aStmt2 = $pdo->prepare('SELECT * FROM appointments WHERE id = ? AND doctor_id = ? LIMIT 1');
                    $aStmt2->execute([$appointmentId, $ownDoctorId]);
                    $appointment = $aStmt2->fetch() ?: null;
                }
                $resumedNotice = sprintf(
                    'Resumed your in-progress consultation %s for %s %s.',
                    $resumedCon['consultation_number'] ?: ('#' . $consultationId),
                    $patient['first_name'],
                    $patient['last_name']
                );
            }
        } elseif ($ctx['appointment_id'] !== null) {
            $aStmt2 = $pdo->prepare('SELECT * FROM appointments WHERE id = ? AND doctor_id = ? LIMIT 1');
            $aStmt2->execute([$ctx['appointment_id'], $ownDoctorId]);
            $linkedAppt = $aStmt2->fetch() ?: null;
            if ($linkedAppt) {
                $appointment   = $linkedAppt;
                $appointmentId = (int) $linkedAppt['id'];
            }
        }
    }
}

$doctorPatients  = get_doctor_patients_list($pdo, $ownDoctorId);
$clinicalHistory = $patient ? get_patient_clinical_history($pdo, (int) $patient['id'], $ownDoctorId) : ['appointments' => [], 'consultations' => [], 'prescriptions' => []];

// Pre-fill chief complaint from appointment reason when starting fresh
$formValues = [
    'id'                => (int) ($consultation['id'] ?? 0),
    'patient_id'        => $patientId,
    'appointment_id'    => $appointmentId > 0 ? $appointmentId : (!empty($consultation['appointment_id']) ? (int) $consultation['appointment_id'] : 0),
    'chief_complaint'   => (string) ($consultation['chief_complaint'] ?? ($appointment['reason'] ?? '')),
    'symptoms'          => (string) ($consultation['symptoms'] ?? ''),
    'vitals_bp'         => (string) ($consultation['vitals_bp'] ?? ''),
    'vitals_temp'       => (string) ($consultation['vitals_temp'] ?? ''),
    'vitals_pulse'      => (string) ($consultation['vitals_pulse'] ?? ''),
    'vitals_weight'     => (string) ($consultation['vitals_weight'] ?? ''),
    'examination_notes' => (string) ($consultation['examination_notes'] ?? ''),
    'diagnosis'         => (string) ($consultation['diagnosis'] ?? ''),
    'treatment_plan'    => (string) ($consultation['treatment_plan'] ?? ''),
    'clinical_notes'    => (string) ($consultation['clinical_notes'] ?? ''),
    'follow_up_date'    => (string) ($consultation['follow_up_date'] ?? ''),
    'status'            => (string) ($consultation['status'] ?? 'in_progress'),
];

$pageTitle   = $formValues['id'] > 0
    ? 'Consultation ' . ($consultation['consultation_number'] ?: ('#' . $formValues['id']))
    : 'Start Consultation';
$activeMenu  = 'consultations';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/doctor.php')],
    ['label' => 'Consultations', 'href' => url('modules/consultations/index.php')],
    ['label' => $pageTitle],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
    <div>
        <h2 class="h4 fw-bold mb-1">
            <?= e($pageTitle) ?>
            <?php if ($formValues['id'] > 0): ?>
                <?php $cm = consultation_status_meta($formValues['status']); ?>
                <span class="badge bg-<?= e($cm['badge']) ?> ms-2 fs-6"><?= e($cm['label']) ?></span>
            <?php endif; ?>
        </h2>
        <p class="text-muted small mb-0">
            Attending: <?= e($doctorProfile['full_name']) ?> &middot; <?= e($doctorProfile['specialization']) ?>
            <?php if ($appointment): ?>
                &middot; Linked Visit: <code><?= e($appointment['appointment_number']) ?></code>
                <?= !empty($appointment['token_code']) ? '(' . e($appointment['token_code']) . ')' : '' ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('modules/consultations/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>All Consultations
        </a>
        <?php if ($formValues['id'] > 0): ?>
            <a href="<?= e(url('modules/prescriptions/create.php?consultation_id=' . $formValues['id'])) ?>" class="btn btn-outline-success btn-sm">
                <i class="bi bi-capsule me-1"></i>Write Prescription
            </a>
        <?php endif; ?>
    </div>
</div>

<?php if ($resumedNotice !== null): ?>
    <div class="alert alert-info small"><i class="bi bi-info-circle-fill me-2"></i><?= e($resumedNotice) ?></div>
<?php endif; ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($patient === null): ?>
    <div class="card-clean p-4">
        <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-check me-2 text-primary-teal"></i>Select Your Patient to Start Consultation</h3>
        <?php if (empty($doctorPatients)): ?>
            <div class="text-muted small py-3">
                You do not have any assigned patients yet. Once front desk books an appointment or walk-in token with you, patients will appear here.
            </div>
        <?php else: ?>
            <form method="get" action="<?= e(url('modules/consultations/form.php')) ?>" class="row g-2 align-items-end">
                <div class="col-md-8">
                    <label for="select_patient_id" class="form-label small fw-semibold">Assigned Patient *</label>
                    <select class="form-select form-select-sm" id="select_patient_id" name="patient_id" required>
                        <option value="">Choose patient from your panel...</option>
                        <?php foreach ($doctorPatients as $dp): ?>
                            <option value="<?= e((string) $dp['id']) ?>">
                                <?= e($dp['first_name'] . ' ' . $dp['last_name']) ?> (<?= e($dp['patient_code']) ?> &middot; <?= e($dp['phone']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <button type="submit" class="btn btn-primary btn-sm w-100">
                        <i class="bi bi-arrow-right-circle me-1"></i>Open Clinical Workspace
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
<?php else: ?>
    <?php $age = calculate_age($patient['date_of_birth']); ?>
    <div class="row g-4">
        <!-- Left Column: Patient Demographics & Clinical History -->
        <div class="col-lg-4">
            <div class="card-clean p-4 mb-4">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <h3 class="h6 fw-bold mb-0"><?= e($patient['first_name'] . ' ' . $patient['last_name']) ?></h3>
                        <div class="font-monospace small text-muted"><?= e($patient['patient_code']) ?></div>
                    </div>
                    <a href="<?= e(url('modules/patients/view.php?id=' . (int) $patient['id'])) ?>" class="btn btn-outline-info btn-sm" title="Full Patient Profile">
                        <i class="bi bi-person-vcard"></i>
                    </a>
                </div>

                <?php if (!empty($patient['allergies'])): ?>
                    <div class="alert alert-danger py-2 px-3 small mb-3">
                        <i class="bi bi-exclamation-octagon-fill me-1"></i>
                        <strong>Allergies:</strong> <?= e($patient['allergies']) ?>
                    </div>
                <?php endif; ?>

                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Age / Gender</dt>
                    <dd class="col-7"><?= $age !== null ? e((string) $age . ' yrs') : '-' ?> / <?= e(ucfirst($patient['gender'])) ?></dd>
                    <dt class="col-5 text-muted">Blood Group</dt>
                    <dd class="col-7"><?= e($patient['blood_group'] ?: '-') ?></dd>
                    <dt class="col-5 text-muted">Phone</dt>
                    <dd class="col-7"><?= e($patient['phone']) ?></dd>
                    <dt class="col-5 text-muted">Medical History</dt>
                    <dd class="col-7"><?= nl2br(e($patient['medical_history_notes'] ?: 'None recorded')) ?></dd>
                </dl>
            </div>

            <!-- Past Consultations History -->
            <div class="card-clean p-4 mb-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-clock-history me-2 text-primary-teal"></i>Previous Consultations</h3>
                <?php
                $pastConsults = array_filter(
                    $clinicalHistory['consultations'],
                    static fn(array $row): bool => (int) $row['id'] !== $formValues['id']
                );
                ?>
                <?php if (empty($pastConsults)): ?>
                    <p class="text-muted small mb-0">No prior consultations recorded for this patient.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-2" style="max-height: 290px; overflow-y: auto;">
                        <?php foreach ($pastConsults as $pc): ?>
                            <div class="border rounded p-2 small">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <a href="<?= e(url('modules/consultations/view.php?id=' . (int) $pc['id'])) ?>" class="fw-semibold font-monospace text-decoration-none">
                                        <?= e($pc['consultation_number'] ?: ('CON-' . (int) $pc['id'])) ?>
                                    </a>
                                    <span class="text-muted"><?= e(date('M j, Y', strtotime($pc['created_at']))) ?></span>
                                </div>
                                <div class="fw-semibold"><?= e($pc['chief_complaint']) ?></div>
                                <div class="text-muted">Dx: <?= e($pc['diagnosis'] ?: '-') ?></div>
                                <?php if (!empty($pc['treatment_plan'])): ?>
                                    <div class="text-muted text-truncate">Plan: <?= e($pc['treatment_plan']) ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Recent Prescriptions History -->
            <div class="card-clean p-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-capsule me-2 text-primary-teal"></i>Previous Prescriptions</h3>
                <?php if (empty($clinicalHistory['prescriptions'])): ?>
                    <p class="text-muted small mb-0">No prior prescriptions for this patient.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-2" style="max-height: 220px; overflow-y: auto;">
                        <?php foreach ($clinicalHistory['prescriptions'] as $prx): ?>
                            <?php $prxLock = prescription_lock_meta($prx); ?>
                            <div class="border rounded p-2 small d-flex justify-content-between align-items-center gap-2">
                                <div class="min-width-0">
                                    <div class="d-flex flex-wrap align-items-center gap-1">
                                        <a href="<?= e(url('modules/prescriptions/view.php?id=' . (int) $prx['id'])) ?>" class="fw-semibold font-monospace text-decoration-none">
                                            <?= e($prx['prescription_number']) ?>
                                        </a>
                                        <span class="badge bg-<?= e($prxLock['badge']) ?>" style="font-size: 0.65rem;">
                                            <i class="bi <?= e($prxLock['icon']) ?> me-1" aria-hidden="true"></i><?= e($prxLock['label']) ?>
                                        </span>
                                    </div>
                                    <div class="text-muted" style="font-size: 0.74rem;">
                                        <?= e(date('M j, Y', strtotime($prx['issued_at']))) ?> &middot; <?= e((string) $prx['item_count']) ?> medicines
                                    </div>
                                </div>
                                <div class="d-flex gap-1 flex-shrink-0">
                                    <?php if ($prxLock['editable']): ?>
                                        <a href="<?= e(url('modules/prescriptions/create.php?id=' . (int) $prx['id'])) ?>" class="btn btn-outline-primary btn-sm" title="Edit Today's Prescription">
                                            <i class="bi bi-pencil-square"></i>
                                        </a>
                                    <?php endif; ?>
                                    <a href="<?= e(url('modules/prescriptions/pdf.php?id=' . (int) $prx['id'])) ?>" class="btn btn-outline-secondary btn-sm" title="Download PDF">
                                        <i class="bi bi-file-earmark-pdf"></i>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Right Column: Consultation Clinical Entry Form -->
        <div class="col-lg-8">
            <div class="card-clean p-4">
                <form method="post" action="<?= e(url('modules/consultations/form.php' . ($formValues['id'] > 0 ? '?id=' . $formValues['id'] : ($formValues['appointment_id'] > 0 ? '?appointment_id=' . $formValues['appointment_id'] : '?patient_id=' . $patientId)))) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_consultation">
                    <input type="hidden" name="consultation_id" value="<?= e((string) $formValues['id']) ?>">
                    <input type="hidden" name="patient_id" value="<?= e((string) $patient['id']) ?>">
                    <input type="hidden" name="appointment_id" value="<?= e((string) $formValues['appointment_id']) ?>">

                    <h3 class="h6 fw-bold mb-3"><i class="bi bi-heart-pulse me-2 text-primary-teal"></i>Vitals</h3>
                    <div class="row g-2 mb-4">
                        <div class="col-6 col-md-3">
                            <label for="vitals_bp" class="form-label small fw-semibold">Blood Pressure</label>
                            <input type="text" class="form-control form-control-sm" id="vitals_bp" name="vitals_bp" maxlength="20" value="<?= e($formValues['vitals_bp']) ?>" placeholder="e.g. 120/80 mmHg">
                        </div>
                        <div class="col-6 col-md-3">
                            <label for="vitals_temp" class="form-label small fw-semibold">Temperature</label>
                            <input type="text" class="form-control form-control-sm" id="vitals_temp" name="vitals_temp" maxlength="20" value="<?= e($formValues['vitals_temp']) ?>" placeholder="e.g. 98.6 F">
                        </div>
                        <div class="col-6 col-md-3">
                            <label for="vitals_pulse" class="form-label small fw-semibold">Pulse</label>
                            <input type="text" class="form-control form-control-sm" id="vitals_pulse" name="vitals_pulse" maxlength="20" value="<?= e($formValues['vitals_pulse']) ?>" placeholder="e.g. 76 bpm">
                        </div>
                        <div class="col-6 col-md-3">
                            <label for="vitals_weight" class="form-label small fw-semibold">Weight</label>
                            <input type="text" class="form-control form-control-sm" id="vitals_weight" name="vitals_weight" maxlength="20" value="<?= e($formValues['vitals_weight']) ?>" placeholder="e.g. 68 kg">
                        </div>
                    </div>

                    <h3 class="h6 fw-bold mb-3"><i class="bi bi-clipboard2-pulse me-2 text-primary-teal"></i>Clinical Assessment</h3>

                    <div class="mb-3">
                        <label for="chief_complaint" class="form-label small fw-semibold">Chief Complaint *</label>
                        <input type="text" class="form-control form-control-sm" id="chief_complaint" name="chief_complaint" maxlength="255" value="<?= e($formValues['chief_complaint']) ?>" placeholder="Primary reason for visit (e.g. Persistent fever & sore throat for 3 days)" required>
                    </div>

                    <div class="mb-3">
                        <label for="symptoms" class="form-label small fw-semibold">Symptoms &amp; History of Present Illness</label>
                        <textarea class="form-control form-control-sm" id="symptoms" name="symptoms" rows="2" placeholder="Duration, severity, associated symptoms..."><?= e($formValues['symptoms']) ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label for="examination_notes" class="form-label small fw-semibold">Clinical Examination Notes</label>
                        <textarea class="form-control form-control-sm" id="examination_notes" name="examination_notes" rows="3" placeholder="Physical examination findings, systemic exam, auscultation, local findings..."><?= e($formValues['examination_notes']) ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label for="diagnosis" class="form-label small fw-semibold">Diagnosis <span class="text-muted fw-normal">(Required to complete)</span></label>
                        <textarea class="form-control form-control-sm" id="diagnosis" name="diagnosis" rows="2" placeholder="Provisional or confirmed clinical diagnosis..."><?= e($formValues['diagnosis']) ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label for="treatment_plan" class="form-label small fw-semibold">Treatment Plan</label>
                        <textarea class="form-control form-control-sm" id="treatment_plan" name="treatment_plan" rows="3" placeholder="Recommended treatment, investigations/labs ordered, lifestyle guidance..."><?= e($formValues['treatment_plan']) ?></textarea>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label for="follow_up_date" class="form-label small fw-semibold">Follow-up Date</label>
                            <input type="date" class="form-control form-control-sm" id="follow_up_date" name="follow_up_date" value="<?= e($formValues['follow_up_date']) ?>">
                        </div>
                        <div class="col-md-8">
                            <label for="clinical_notes" class="form-label small fw-semibold">Additional Clinical Notes</label>
                            <input type="text" class="form-control form-control-sm" id="clinical_notes" name="clinical_notes" value="<?= e($formValues['clinical_notes']) ?>" placeholder="Private clinical observations or special remarks">
                        </div>
                    </div>

                    <!-- Optional Update of Patient Baseline Allergies / Medical History -->
                    <div class="border rounded p-3 bg-light mb-4">
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" id="update_patient_history" name="update_patient_history" value="1">
                            <label class="form-check-label small fw-semibold" for="update_patient_history">
                                Also update patient's baseline Allergies &amp; Medical History record
                            </label>
                        </div>
                        <div class="row g-2" id="patientBaselineFields">
                            <div class="col-md-6">
                                <label for="patient_allergies" class="form-label small text-muted mb-1">Known Allergies</label>
                                <input type="text" class="form-control form-control-sm" id="patient_allergies" name="patient_allergies" value="<?= e($patient['allergies'] ?? '') ?>" placeholder="e.g. Penicillin, Sulfa">
                            </div>
                            <div class="col-md-6">
                                <label for="patient_medical_history" class="form-label small text-muted mb-1">Medical History Summary</label>
                                <input type="text" class="form-control form-control-sm" id="patient_medical_history" name="patient_medical_history" value="<?= e($patient['medical_history_notes'] ?? '') ?>" placeholder="Chronic conditions, past surgeries...">
                            </div>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <button type="submit" name="submit_action" value="save" class="btn btn-outline-primary btn-sm px-3 fw-semibold">
                            <i class="bi bi-save me-1"></i>Save Draft (In Progress)
                        </button>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" name="submit_action" value="complete" class="btn btn-primary btn-sm px-3 fw-semibold">
                                <i class="bi bi-check2-circle me-1"></i>Save &amp; Complete Consultation
                            </button>
                            <button type="submit" name="submit_action" value="save_and_prescribe" class="btn btn-success btn-sm px-3 fw-semibold">
                                <i class="bi bi-capsule me-1"></i>Complete &amp; Write Prescription
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
