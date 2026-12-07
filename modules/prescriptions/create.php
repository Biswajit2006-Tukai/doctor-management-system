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

$ownDoctorId    = (int) $doctorProfile['id'];
$prescriptionId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$preConsultId   = isset($_GET['consultation_id']) ? (int) $_GET['consultation_id'] : 0;
$prePatientId   = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;

$prescription  = null;
$items         = [];
$errors        = [];
$sameDayNotice = null;

// Load existing prescription if editing (enforce same-day edit lock on GET)
if ($prescriptionId > 0) {
    $rxStmt = $pdo->prepare('SELECT * FROM prescriptions WHERE id = ? LIMIT 1');
    $rxStmt->execute([$prescriptionId]);
    $prescription = $rxStmt->fetch() ?: null;

    if (!$prescription) {
        set_flash('warning', 'Prescription record not found.');
        redirect('modules/prescriptions/index.php');
    }
    if ((int) $prescription['doctor_id'] !== $ownDoctorId) {
        log_audit((int) $currentUser['id'], 'access_denied', 'prescription_edit', $prescriptionId, 'Doctor attempted to edit another doctor prescription');
        redirect('unauthorized.php');
    }
    if (!is_prescription_editable($prescription)) {
        $createdDate = prescription_created_date($prescription) ?? 'an earlier date';
        log_audit(
            (int) $currentUser['id'],
            'prescription_edit_blocked',
            'prescription',
            $prescriptionId,
            sprintf('Blocked direct edit URL for locked prescription %s (created %s)', $prescription['prescription_number'], $createdDate)
        );
        set_flash(
            'warning',
            sprintf('Locked – View Only: Prescription %s was created on %s and cannot be edited.', $prescription['prescription_number'], $createdDate)
        );
        redirect('modules/prescriptions/view.php?id=' . $prescriptionId);
    }

    $itemStmt = $pdo->prepare('SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id ASC');
    $itemStmt->execute([$prescriptionId]);
    $items = $itemStmt->fetchAll();

    $prePatientId = (int) $prescription['patient_id'];
    $preConsultId = !empty($prescription['consultation_id']) ? (int) $prescription['consultation_id'] : 0;
}

// If started from a consultation, verify ownership, resolve same-day Rx, or block if locked Rx exists
$linkedConsultation = null;
if ($preConsultId > 0) {
    $cStmt = $pdo->prepare('SELECT * FROM consultations WHERE id = ? LIMIT 1');
    $cStmt->execute([$preConsultId]);
    $linkedConsultation = $cStmt->fetch() ?: null;

    if (!$linkedConsultation) {
        set_flash('warning', 'Linked consultation record not found.');
        redirect('modules/prescriptions/index.php');
    }
    if ((int) $linkedConsultation['doctor_id'] !== $ownDoctorId) {
        log_audit((int) $currentUser['id'], 'access_denied', 'consultation_prescription', $preConsultId, 'Doctor attempted prescription from another doctor consultation');
        redirect('unauthorized.php');
    }
    $prePatientId = (int) $linkedConsultation['patient_id'];

    if ($prescription === null) {
        $conRxStmt = $pdo->prepare(
            'SELECT * FROM prescriptions
             WHERE consultation_id = ? AND doctor_id = ?
             ORDER BY issued_at DESC, id DESC
             LIMIT 1'
        );
        $conRxStmt->execute([$preConsultId, $ownDoctorId]);
        $existingConRx = $conRxStmt->fetch() ?: null;
        if ($existingConRx) {
            if (is_prescription_editable($existingConRx)) {
                $prescription   = $existingConRx;
                $prescriptionId = (int) $existingConRx['id'];
                $itemStmt       = $pdo->prepare('SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id ASC');
                $itemStmt->execute([$prescriptionId]);
                $items         = $itemStmt->fetchAll();
                $sameDayNotice = sprintf(
                    'Loaded today\'s existing prescription %s for this consultation. Saving will update it without creating duplicates.',
                    $existingConRx['prescription_number']
                );
            } elseif (!is_post()) {
                $createdDate = prescription_created_date($existingConRx) ?? 'an earlier date';
                log_audit(
                    (int) $currentUser['id'],
                    'prescription_create_blocked',
                    'consultation',
                    $preConsultId,
                    sprintf('Blocked new prescription on consultation #%d with locked prescription %s (created %s)', $preConsultId, $existingConRx['prescription_number'], $createdDate)
                );
                set_flash(
                    'warning',
                    sprintf(
                        'Consultation %s already has a locked prescription (%s from %s). Please start a new consultation to issue a new prescription today.',
                        $linkedConsultation['consultation_number'] ?: ('#' . $preConsultId),
                        $existingConRx['prescription_number'],
                        $createdDate
                    )
                );
                redirect('modules/prescriptions/view.php?id=' . (int) $existingConRx['id']);
            }
        }
    }
}

// Verify patient ownership if preselected
if ($prePatientId > 0 && !doctor_owns_patient($pdo, $ownDoctorId, $prePatientId)) {
    log_audit((int) $currentUser['id'], 'access_denied', 'patient_prescription', $prePatientId, 'Doctor attempted prescription for unassigned patient');
    redirect('unauthorized.php');
}

$defaultSignature = $doctorProfile['signature_text']
    ?: ($doctorProfile['full_name'] . (!empty($doctorProfile['qualification']) ? ', ' . $doctorProfile['qualification'] : ''));

$formState = [
    'prescription_id'   => $prescriptionId,
    'patient_id'        => $prePatientId,
    'consultation_id'   => $preConsultId,
    'diagnosis_summary' => (string) ($prescription['diagnosis_summary'] ?? ($linkedConsultation['diagnosis'] ?? '')),
    'follow_up_date'    => (string) ($prescription['follow_up_date'] ?? ($linkedConsultation['follow_up_date'] ?? '')),
    'notes'             => (string) ($prescription['notes'] ?? ($linkedConsultation['treatment_plan'] ?? '')),
    'doctor_signature'  => (string) ($prescription['doctor_signature'] ?? $defaultSignature),
];

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action !== 'save_prescription') {
        log_audit((int) $currentUser['id'], 'prescription_invalid_action', 'prescription', $prescriptionId ?: null, 'Unsupported POST action: ' . $action);
        set_flash('danger', 'Unsupported or unauthorized prescription action.');
        redirect('modules/prescriptions/index.php');
    }

    $submitMode = (string) ($_POST['submit_mode'] ?? 'save');
    $res        = save_prescription($pdo, $_POST, $ownDoctorId, (int) $currentUser['id']);

    if ($res['ok']) {
        if ($submitMode === 'save_and_pdf') {
            redirect('modules/prescriptions/pdf.php?id=' . (int) $res['id']);
        }
        $verb = !empty($res['updated']) ? 'updated' : 'saved';
        set_flash('success', 'Prescription ' . $res['prescription_number'] . ' ' . $verb . ' successfully.');
        redirect('modules/prescriptions/view.php?id=' . (int) $res['id']);
    }

    if (!empty($res['locked'])) {
        set_flash('danger', $res['error'] ?? 'This prescription is locked and cannot be modified.');
        $postedRxId = (int) ($_POST['prescription_id'] ?? $prescriptionId);
        if ($postedRxId > 0) {
            redirect('modules/prescriptions/view.php?id=' . $postedRxId);
        }
        redirect('modules/prescriptions/index.php');
    }

    $errors[] = $res['error'] ?? 'Unable to save prescription.';
    $formState = [
        'prescription_id'   => (int) ($_POST['prescription_id'] ?? $prescriptionId),
        'patient_id'        => (int) ($_POST['patient_id'] ?? 0),
        'consultation_id'   => (int) ($_POST['consultation_id'] ?? 0),
        'diagnosis_summary' => trim((string) ($_POST['diagnosis_summary'] ?? '')),
        'follow_up_date'    => trim((string) ($_POST['follow_up_date'] ?? '')),
        'notes'             => trim((string) ($_POST['notes'] ?? '')),
        'doctor_signature'  => trim((string) ($_POST['doctor_signature'] ?? '')),
    ];
    $items = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
}

if (empty($items)) {
    $items = [[
        'medication_name'  => '',
        'dosage'           => '',
        'frequency'        => '',
        'duration'         => '',
        'quantity'         => '',
        'food_instruction' => 'after_food',
        'instructions'     => '',
    ]];
}

$doctorPatients = get_doctor_patients_list($pdo, $ownDoctorId);

// Fetch this doctor's consultations for client-side patient->consultation linking
$conListStmt = $pdo->prepare(
    'SELECT c.id, c.patient_id, c.consultation_number, c.chief_complaint, c.diagnosis, c.follow_up_date, c.created_at,
            (SELECT rx.issued_at FROM prescriptions rx WHERE rx.consultation_id = c.id ORDER BY rx.issued_at DESC, rx.id DESC LIMIT 1) AS latest_rx_issued_at
     FROM consultations c
     WHERE c.doctor_id = ?
     ORDER BY c.created_at DESC, c.id DESC
     LIMIT 200'
);
$conListStmt->execute([$ownDoctorId]);
$doctorConsultations = $conListStmt->fetchAll();

$consultationsByPatient = [];
foreach ($doctorConsultations as $cRow) {
    // Skip consultations that already have a locked prescription from an earlier date
    if (!empty($cRow['latest_rx_issued_at']) && !is_prescription_editable(['issued_at' => $cRow['latest_rx_issued_at']])) {
        continue;
    }
    $pidKey = (string) $cRow['patient_id'];
    $consultationsByPatient[$pidKey][] = [
        'id'        => (int) $cRow['id'],
        'label'     => ($cRow['consultation_number'] ?: ('CON-' . (int) $cRow['id'])) . ' (' . date('M j, Y', strtotime($cRow['created_at'])) . ') - ' . mb_substr((string) $cRow['chief_complaint'], 0, 45),
        'diagnosis' => (string) ($cRow['diagnosis'] ?? ''),
        'follow_up' => (string) ($cRow['follow_up_date'] ?? ''),
    ];
}

$foodOptions = food_instruction_options();

$pageTitle   = $prescriptionId > 0
    ? 'Edit Prescription ' . ($prescription['prescription_number'] ?? '')
    : 'Create Electronic Prescription';
$activeMenu  = 'prescriptions';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/doctor.php')],
    ['label' => 'Prescriptions', 'href' => url('modules/prescriptions/index.php')],
    ['label' => $prescriptionId > 0 ? 'Edit Prescription' : 'Create Prescription'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
    <div>
        <h2 class="h4 fw-bold mb-1">
            <?= e($pageTitle) ?>
            <?php if ($prescriptionId > 0): ?>
                <span class="badge bg-status-editable ms-2 fs-6">
                    <i class="bi bi-pencil-square me-1"></i>Editable Today
                </span>
            <?php else: ?>
                <span class="badge bg-status-editable ms-2 fs-6">
                    <i class="bi bi-calendar-check me-1"></i>Editable Today (<?= e(prescription_today_date()) ?>)
                </span>
            <?php endif; ?>
        </h2>
        <p class="text-muted small mb-0">
            Select your patient, optionally link a consultation, and add prescribed medicines. Prescriptions can only be edited on their creation date (<?= e(app_timezone()->getName()) ?>).
        </p>
    </div>
    <a href="<?= e(url('modules/prescriptions/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>All Prescriptions
    </a>
</div>

<?php if ($sameDayNotice !== null): ?>
    <div class="alert alert-info small"><i class="bi bi-info-circle-fill me-2"></i><?= e($sameDayNotice) ?></div>
<?php endif; ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (empty($doctorPatients)): ?>
    <div class="card-clean p-4">
        <div class="text-muted small">
            You do not have any assigned patients yet. Once an appointment or walk-in is assigned to you, you can issue electronic prescriptions here.
        </div>
    </div>
<?php else: ?>
    <form method="post" action="<?= e(url('modules/prescriptions/create.php' . ($prescriptionId > 0 ? '?id=' . $prescriptionId : ''))) ?>" class="needs-validation" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_prescription">
        <input type="hidden" name="prescription_id" value="<?= e((string) $formState['prescription_id']) ?>">

        <div class="row g-4">
            <div class="col-lg-8">
                <!-- Patient & Consultation Link Card -->
                <div class="card-clean p-4 mb-4">
                    <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-check me-2 text-primary-teal"></i>Patient &amp; Consultation Link</h3>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="rx_patient_id" class="form-label small fw-semibold">Patient *</label>
                            <select class="form-select form-select-sm" id="rx_patient_id" name="patient_id" required>
                                <option value="">Select Patient...</option>
                                <?php foreach ($doctorPatients as $dp): ?>
                                    <option
                                        value="<?= e((string) $dp['id']) ?>"
                                        data-allergies="<?= e((string) ($dp['allergies'] ?? '')) ?>"
                                        <?= (int) $formState['patient_id'] === (int) $dp['id'] ? 'selected' : '' ?>
                                    >
                                        <?= e($dp['first_name'] . ' ' . $dp['last_name']) ?> (<?= e($dp['patient_code']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div id="patientAllergyBanner" class="alert alert-danger py-1 px-2 small mt-2 mb-0 d-none"></div>
                        </div>

                        <div class="col-md-6">
                            <label for="rx_consultation_id" class="form-label small fw-semibold">Link Consultation <span class="text-muted fw-normal">(Optional)</span></label>
                            <select class="form-select form-select-sm" id="rx_consultation_id" name="consultation_id">
                                <option value="">No consultation linked (Direct Rx)</option>
                            </select>
                        </div>

                        <div class="col-md-8">
                            <label for="diagnosis_summary" class="form-label small fw-semibold">Diagnosis Summary</label>
                            <input type="text" class="form-control form-control-sm" id="diagnosis_summary" name="diagnosis_summary" maxlength="255" value="<?= e($formState['diagnosis_summary']) ?>" placeholder="Primary diagnosis (auto-filled when linking consultation)">
                        </div>

                        <div class="col-md-4">
                            <label for="rx_follow_up_date" class="form-label small fw-semibold">Follow-up Date</label>
                            <input type="date" class="form-control form-control-sm" id="rx_follow_up_date" name="follow_up_date" value="<?= e($formState['follow_up_date']) ?>">
                        </div>
                    </div>
                </div>

                <!-- Medicines Builder -->
                <div class="card-clean p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h3 class="h6 fw-bold mb-0"><i class="bi bi-capsule me-2 text-primary-teal"></i>Prescribed Medicines</h3>
                        <button type="button" class="btn btn-outline-primary btn-sm" id="btnAddMedicine">
                            <i class="bi bi-plus-circle me-1"></i>Add Medicine
                        </button>
                    </div>

                    <datalist id="frequencyPresets">
                        <option value="1-0-1 (Twice daily)">
                        <option value="1-0-0 (Once morning)">
                        <option value="0-0-1 (Once night)">
                        <option value="1-1-1 (Three times daily)">
                        <option value="1-1-1-1 (Four times daily)">
                        <option value="SOS (As needed)">
                    </datalist>

                    <div id="medicineRowsContainer" class="d-flex flex-column gap-3">
                        <?php foreach ($items as $idx => $item): ?>
                            <div class="rx-item-row border rounded p-3 bg-light position-relative">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="badge bg-teal-soft rx-row-badge">Medicine #<?= e((string) ($idx + 1)) ?></span>
                                    <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2 btn-remove-med" title="Remove Medicine">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                                <div class="row g-2">
                                    <div class="col-md-5">
                                        <label class="form-label small fw-semibold mb-1">Medicine Name *</label>
                                        <input type="text" class="form-control form-control-sm" name="items[<?= e((string) $idx) ?>][medication_name]" value="<?= e((string) ($item['medication_name'] ?? '')) ?>" placeholder="e.g. Tab. Amoxicillin" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold mb-1">Dosage *</label>
                                        <input type="text" class="form-control form-control-sm" name="items[<?= e((string) $idx) ?>][dosage]" value="<?= e((string) ($item['dosage'] ?? '')) ?>" placeholder="e.g. 500 mg" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label small fw-semibold mb-1">Frequency *</label>
                                        <input type="text" class="form-control form-control-sm" list="frequencyPresets" name="items[<?= e((string) $idx) ?>][frequency]" value="<?= e((string) ($item['frequency'] ?? '')) ?>" placeholder="e.g. 1-0-1 (Twice daily)" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold mb-1">Duration *</label>
                                        <input type="text" class="form-control form-control-sm" name="items[<?= e((string) $idx) ?>][duration]" value="<?= e((string) ($item['duration'] ?? '')) ?>" placeholder="e.g. 5 days" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold mb-1">Quantity</label>
                                        <input type="text" class="form-control form-control-sm" name="items[<?= e((string) $idx) ?>][quantity]" value="<?= e((string) ($item['quantity'] ?? '')) ?>" placeholder="e.g. 10 tabs">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold mb-1">Food Instruction</label>
                                        <select class="form-select form-select-sm" name="items[<?= e((string) $idx) ?>][food_instruction]">
                                            <?php foreach ($foodOptions as $fCode => $fLbl): ?>
                                                <option value="<?= e($fCode) ?>" <?= (($item['food_instruction'] ?? 'after_food') === $fCode) ? 'selected' : '' ?>>
                                                    <?= e($fLbl) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small fw-semibold mb-1">Special Instructions</label>
                                        <input type="text" class="form-control form-control-sm" name="items[<?= e((string) $idx) ?>][instructions]" value="<?= e((string) ($item['instructions'] ?? '')) ?>" placeholder="e.g. With warm water">
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Additional Advice -->
                <div class="card-clean p-4">
                    <h3 class="h6 fw-bold mb-3"><i class="bi bi-chat-square-text me-2 text-primary-teal"></i>Additional Advice</h3>
                    <textarea class="form-control form-control-sm" id="notes" name="notes" rows="3" placeholder="Dietary precautions, hydration, warning signs, lab tests, or lifestyle instructions..."><?= e($formState['notes']) ?></textarea>
                </div>
            </div>

            <!-- Right Column: Doctor Signature, Details & Submit -->
            <div class="col-lg-4">
                <div class="card-clean p-4 mb-4">
                    <h3 class="h6 fw-bold mb-3"><i class="bi bi-pen me-2 text-primary-teal"></i>Doctor Signature &amp; Details</h3>
                    <dl class="row small mb-3">
                        <dt class="col-5 text-muted">Doctor</dt>
                        <dd class="col-7 fw-semibold"><?= e($doctorProfile['full_name']) ?></dd>
                        <dt class="col-5 text-muted">Qualification</dt>
                        <dd class="col-7"><?= e($doctorProfile['qualification'] ?: '-') ?></dd>
                        <dt class="col-5 text-muted">Specialization</dt>
                        <dd class="col-7"><?= e($doctorProfile['specialization']) ?></dd>
                        <dt class="col-5 text-muted">License No.</dt>
                        <dd class="col-7"><code><?= e($doctorProfile['license_number']) ?></code></dd>
                        <dt class="col-5 text-muted">Room / Suite</dt>
                        <dd class="col-7"><?= e($doctorProfile['room_number'] ?: '-') ?></dd>
                    </dl>

                    <div class="mb-3">
                        <label for="doctor_signature" class="form-label small fw-semibold">Digital Signature Name *</label>
                        <input type="text" class="form-control form-control-sm" id="doctor_signature" name="doctor_signature" maxlength="150" value="<?= e($formState['doctor_signature']) ?>" required>
                    </div>

                    <div class="border rounded p-3 text-center bg-light mb-4">
                        <div class="text-muted text-uppercase mb-1" style="font-size: 0.68rem;">Signature Preview</div>
                        <div id="signaturePreviewText" class="fs-5 fst-italic fw-semibold text-primary-teal" style="font-family: Georgia, serif;">
                            <?= e($formState['doctor_signature']) ?>
                        </div>
                        <div class="border-top mt-2 pt-1 text-muted" style="font-size: 0.72rem;">
                            <?= e($doctorProfile['full_name']) ?> &middot; Reg: <?= e($doctorProfile['license_number']) ?>
                        </div>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" name="submit_mode" value="save" class="btn btn-primary btn-sm fw-semibold">
                            <i class="bi bi-check2-circle me-1"></i>Save Prescription
                        </button>
                        <button type="submit" name="submit_mode" value="save_and_pdf" class="btn btn-outline-danger btn-sm fw-semibold">
                            <i class="bi bi-file-earmark-pdf me-1"></i>Save &amp; Download PDF
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const consultationsByPatient = <?= json_encode($consultationsByPatient, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const initialConsultId = <?= json_encode((int) $formState['consultation_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const foodOptions = <?= json_encode($foodOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const defaultDoctorName = <?= json_encode((string) $doctorProfile['full_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        const patientSelect = document.getElementById('rx_patient_id');
        const consultSelect = document.getElementById('rx_consultation_id');
        const allergyBanner = document.getElementById('patientAllergyBanner');
        const diagInput = document.getElementById('diagnosis_summary');
        const followInput = document.getElementById('rx_follow_up_date');
        const sigInput = document.getElementById('doctor_signature');
        const sigPreview = document.getElementById('signaturePreviewText');

        const syncAllergyBanner = () => {
            if (!patientSelect || !allergyBanner) return;
            const opt = patientSelect.options[patientSelect.selectedIndex];
            const allergy = opt ? (opt.getAttribute('data-allergies') || '') : '';
            if (allergy.trim() !== '') {
                allergyBanner.textContent = 'Allergy Alert: ' + allergy;
                allergyBanner.classList.remove('d-none');
            } else {
                allergyBanner.classList.add('d-none');
            }
        };

        const populateConsultations = (selectedId = 0) => {
            if (!patientSelect || !consultSelect) return;
            const pid = patientSelect.value;
            consultSelect.innerHTML = '<option value="">No consultation linked (Direct Rx)</option>';
            const list = consultationsByPatient[pid] || [];
            list.forEach((c) => {
                const opt = document.createElement('option');
                opt.value = String(c.id);
                opt.textContent = c.label;
                opt.setAttribute('data-diagnosis', c.diagnosis || '');
                opt.setAttribute('data-followup', c.follow_up || '');
                if (selectedId > 0 && c.id === selectedId) {
                    opt.selected = true;
                }
                consultSelect.appendChild(opt);
            });
        };

        if (patientSelect) {
            syncAllergyBanner();
            populateConsultations(initialConsultId);
            patientSelect.addEventListener('change', () => {
                syncAllergyBanner();
                populateConsultations(0);
            });
        }

        if (consultSelect) {
            consultSelect.addEventListener('change', () => {
                const opt = consultSelect.options[consultSelect.selectedIndex];
                if (!opt || !opt.value) return;
                const d = opt.getAttribute('data-diagnosis') || '';
                const f = opt.getAttribute('data-followup') || '';
                if (diagInput && diagInput.value.trim() === '' && d !== '') {
                    diagInput.value = d.slice(0, 255);
                }
                if (followInput && followInput.value.trim() === '' && f !== '') {
                    followInput.value = f;
                }
            });
        }

        if (sigInput && sigPreview) {
            sigInput.addEventListener('input', () => {
                sigPreview.textContent = sigInput.value.trim() || defaultDoctorName;
            });
        }

        const container = document.getElementById('medicineRowsContainer');
        const addBtn = document.getElementById('btnAddMedicine');

        const reindexRows = () => {
            if (!container) return;
            const rows = container.querySelectorAll('.rx-item-row');
            rows.forEach((row, idx) => {
                const badge = row.querySelector('.rx-row-badge');
                if (badge) badge.textContent = `Medicine #${idx + 1}`;
                row.querySelectorAll('input, select').forEach((el) => {
                    const name = el.getAttribute('name');
                    if (name) {
                        el.setAttribute('name', name.replace(/items\[\d+\]/, `items[${idx}]`));
                    }
                });
                const remBtn = row.querySelector('.btn-remove-med');
                if (remBtn) {
                    remBtn.disabled = rows.length <= 1;
                }
            });
        };

        if (container) {
            container.addEventListener('click', (e) => {
                const btn = e.target.closest('.btn-remove-med');
                if (!btn) return;
                const rows = container.querySelectorAll('.rx-item-row');
                if (rows.length <= 1) return;
                const row = btn.closest('.rx-item-row');
                if (row) {
                    row.remove();
                    reindexRows();
                }
            });
            reindexRows();
        }

        if (addBtn && container) {
            addBtn.addEventListener('click', () => {
                const idx = container.querySelectorAll('.rx-item-row').length;
                const foodOptsHtml = Object.entries(foodOptions)
                    .map(([k, v]) => `<option value="${k}" ${k === 'after_food' ? 'selected' : ''}>${v}</option>`)
                    .join('');

                const div = document.createElement('div');
                div.className = 'rx-item-row border rounded p-3 bg-light position-relative';
                div.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="badge bg-teal-soft rx-row-badge">Medicine #${idx + 1}</span>
                        <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2 btn-remove-med" title="Remove Medicine">
                            <i class="bi bi-trash"></i>
                        </button>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-5">
                            <label class="form-label small fw-semibold mb-1">Medicine Name *</label>
                            <input type="text" class="form-control form-control-sm" name="items[${idx}][medication_name]" placeholder="e.g. Tab. Paracetamol" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Dosage *</label>
                            <input type="text" class="form-control form-control-sm" name="items[${idx}][dosage]" placeholder="e.g. 500 mg" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold mb-1">Frequency *</label>
                            <input type="text" class="form-control form-control-sm" list="frequencyPresets" name="items[${idx}][frequency]" placeholder="e.g. 1-0-1 (Twice daily)" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Duration *</label>
                            <input type="text" class="form-control form-control-sm" name="items[${idx}][duration]" placeholder="e.g. 5 days" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Quantity</label>
                            <input type="text" class="form-control form-control-sm" name="items[${idx}][quantity]" placeholder="e.g. 10 tabs">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Food Instruction</label>
                            <select class="form-select form-select-sm" name="items[${idx}][food_instruction]">${foodOptsHtml}</select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Special Instructions</label>
                            <input type="text" class="form-control form-control-sm" name="items[${idx}][instructions]" placeholder="e.g. With warm water">
                        </div>
                    </div>
                `;
                container.appendChild(div);
                reindexRows();
            });
        }
    });
    </script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
