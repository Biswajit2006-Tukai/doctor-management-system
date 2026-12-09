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
        $verb = !empty($res['updated']) ? 'updated' : 'saved';
        if ($submitMode === 'save_and_pdf') {
            redirect('modules/prescriptions/pdf.php?id=' . (int) $res['id']);
        }
        $msg = 'Prescription ' . $res['prescription_number'] . ' ' . $verb . ' successfully.';
        if (!empty($res['library_saved_count'])) {
            $cnt  = (int) $res['library_saved_count'];
            $msg .= sprintf(' Saved %d new medicine template%s to your library.', $cnt, $cnt === 1 ? '' : 's');
        }
        set_flash('success', $msg);
        if (!empty($res['library_skipped_duplicates'])) {
            set_flash(
                'info',
                'Already in your medicine library (no duplicate created): ' . implode(', ', $res['library_skipped_duplicates']) . '.'
            );
        }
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
        'strength'         => '',
        'dosage'           => '',
        'frequency'        => '',
        'duration'         => '',
        'quantity'         => '',
        'food_instruction' => 'after_food',
        'instructions'     => '',
        'save_to_library'  => false,
    ]];
}

$doctorPatients        = get_doctor_patients_list($pdo, $ownDoctorId);
$medicineLibraryCount  = count_doctor_medicine_library($pdo, $ownDoctorId);
$doctorMedicineLibrary = get_doctor_medicine_library($pdo, $ownDoctorId, '', 200, 0);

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

$foodOptions       = food_instruction_options();
$durationUnits     = duration_unit_options();
$quantityPresets   = quantity_quick_presets();
$quantityUnits     = quantity_unit_options();
$todayAppDate      = prescription_today_date();
$appTzName         = app_timezone()->getName();
$followupPresets   = followup_quick_presets();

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
    <div class="d-flex flex-wrap gap-2">
        <a href="<?= e(url('modules/prescriptions/library.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-journal-medical me-1"></i>My Medicine Library
            <span class="badge bg-teal-soft ms-1" id="headerLibraryCount"><?= e((string) $medicineLibraryCount) ?></span>
        </a>
        <a href="<?= e(url('modules/prescriptions/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>All Prescriptions
        </a>
    </div>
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

                        <div class="col-12 col-md-6">
                            <label for="diagnosis_summary" class="form-label small fw-semibold">Diagnosis Summary</label>
                            <input type="text" class="form-control form-control-sm" id="diagnosis_summary" name="diagnosis_summary" maxlength="255" value="<?= e($formState['diagnosis_summary']) ?>" placeholder="Primary diagnosis (auto-filled when linking consultation)">
                        </div>

                        <div class="col-12 col-md-6">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
                                <label for="rx_follow_up_date" class="form-label small fw-semibold mb-0">
                                    Follow-up Date
                                    <span class="badge badge-neutral ms-1" style="font-size: 0.66rem;"><?= e($appTzName) ?></span>
                                </label>
                                <span id="followupDatePreview" class="small text-primary-teal fw-semibold"></span>
                            </div>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-calendar-event"></i></span>
                                <input
                                    type="date"
                                    class="form-control"
                                    id="rx_follow_up_date"
                                    name="follow_up_date"
                                    min="<?= e($todayAppDate) ?>"
                                    value="<?= e($formState['follow_up_date']) ?>"
                                >
                                <button type="button" class="btn btn-outline-secondary d-none" id="btnClearFollowup" title="Clear follow-up date" aria-label="Clear follow-up date">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </div>
                            <div id="followupDateFeedback" class="invalid-feedback d-block small mt-1 d-none"></div>
                            <div class="rx-quick-chips mt-2" role="group" aria-label="Quick follow-up date options">
                                <?php foreach ($followupPresets as $fp): ?>
                                    <button
                                        type="button"
                                        class="btn btn-sm rx-quick-chip btn-followup-preset<?= $formState['follow_up_date'] === $fp['date'] ? ' is-selected' : '' ?>"
                                        data-followup-key="<?= e($fp['key']) ?>"
                                        data-followup-date="<?= e($fp['date']) ?>"
                                        title="<?= e($fp['date']) ?>"
                                    >
                                        +<?= e($fp['label']) ?>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Medicines Builder -->
                <div class="card-clean p-4 mb-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h3 class="h6 fw-bold mb-0"><i class="bi bi-capsule me-2 text-primary-teal"></i>Prescribed Medicines</h3>
                            <p class="text-muted small mb-0 mt-1">
                                Search your personal Medicine Library to auto-fill saved details, or enter a new medicine. Review and confirm every field before saving.
                            </p>
                        </div>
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

                    <div id="medicineRowsContainer" class="d-flex flex-column gap-3 mt-3">
                        <?php foreach ($items as $idx => $item): ?>
                            <?php
                            $durParts = parse_duration_parts((string) ($item['duration'] ?? ''));
                            $durVal   = array_key_exists('duration_value', $item)
                                ? trim((string) $item['duration_value'])
                                : ($durParts['value'] !== null ? (string) $durParts['value'] : '');
                            $durUnit  = array_key_exists('duration_unit', $item)
                                ? normalize_duration_unit((string) $item['duration_unit'])
                                : $durParts['unit'];
                            $durLegacy = ($durVal === '' && $durParts['is_custom_text']) ? $durParts['text'] : '';
                            $durCanon  = ($durVal !== '' && ctype_digit($durVal) && (int) $durVal > 0)
                                ? format_duration_value((int) $durVal, $durUnit)
                                : $durLegacy;
                            $durEqDays = ($durVal !== '' && ctype_digit($durVal) && (int) $durVal > 0)
                                ? duration_equivalent_days((int) $durVal, $durUnit)
                                : null;

                            $qtyParts = parse_quantity_parts((string) ($item['quantity'] ?? ''));
                            $qtyVal   = array_key_exists('quantity_value', $item)
                                ? trim((string) $item['quantity_value'])
                                : ($qtyParts['value'] !== null ? (string) $qtyParts['value'] : '');
                            $qtyUnit  = array_key_exists('quantity_unit', $item)
                                ? normalize_quantity_unit((string) $item['quantity_unit'])
                                : $qtyParts['unit'];
                            $qtyLegacy = ($qtyVal === '' && $qtyParts['is_custom_text']) ? $qtyParts['text'] : '';
                            $qtyCanon  = ($qtyVal !== '' && is_numeric($qtyVal) && (float) $qtyVal > 0)
                                ? format_quantity_value($qtyVal, $qtyUnit)
                                : $qtyLegacy;
                            ?>
                            <div class="rx-item-row border rounded p-3 position-relative" data-row-index="<?= e((string) $idx) ?>" data-template-id="">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="badge bg-teal-soft rx-row-badge">Medicine #<?= e((string) ($idx + 1)) ?></span>
                                        <span class="badge badge-neutral rx-template-pill d-none">
                                            <i class="bi bi-journal-check me-1"></i><span class="rx-template-pill-text">From Library</span>
                                        </span>
                                    </div>
                                    <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2 btn-remove-med" title="Remove Medicine">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                                <div class="row g-2">
                                    <div class="col-12 col-md-5">
                                        <label class="form-label small fw-semibold mb-1" for="medName_<?= e((string) $idx) ?>">Medicine Name *</label>
                                        <div class="rx-med-autocomplete position-relative">
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                                <input
                                                    type="text"
                                                    class="form-control rx-med-name-input"
                                                    id="medName_<?= e((string) $idx) ?>"
                                                    name="items[<?= e((string) $idx) ?>][medication_name]"
                                                    value="<?= e((string) ($item['medication_name'] ?? '')) ?>"
                                                    maxlength="150"
                                                    placeholder="Search library or enter medicine..."
                                                    autocomplete="off"
                                                    role="combobox"
                                                    aria-autocomplete="list"
                                                    aria-expanded="false"
                                                    aria-controls="rxSuggestList_<?= e((string) $idx) ?>"
                                                    required
                                                >
                                                <button type="button" class="btn btn-outline-secondary rx-med-browse-btn" title="Browse saved medicines" aria-label="Browse saved medicines">
                                                    <i class="bi bi-chevron-down"></i>
                                                </button>
                                            </div>
                                            <div class="rx-autocomplete-menu d-none" id="rxSuggestList_<?= e((string) $idx) ?>" role="listbox" aria-label="Saved medicine templates"></div>
                                        </div>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="form-label small fw-semibold mb-1" for="medStrength_<?= e((string) $idx) ?>">Strength</label>
                                        <input type="text" class="form-control form-control-sm rx-med-strength" id="medStrength_<?= e((string) $idx) ?>" name="items[<?= e((string) $idx) ?>][strength]" value="<?= e((string) ($item['strength'] ?? '')) ?>" maxlength="60" placeholder="e.g. 500 mg">
                                    </div>
                                    <div class="col-6 col-md-4">
                                        <label class="form-label small fw-semibold mb-1" for="medDosage_<?= e((string) $idx) ?>">Dosage *</label>
                                        <input type="text" class="form-control form-control-sm rx-med-dosage" id="medDosage_<?= e((string) $idx) ?>" name="items[<?= e((string) $idx) ?>][dosage]" value="<?= e((string) ($item['dosage'] ?? '')) ?>" maxlength="80" placeholder="e.g. 1 tablet" required>
                                    </div>
                                    <div class="col-12 col-md-5">
                                        <label class="form-label small fw-semibold mb-1" for="medFrequency_<?= e((string) $idx) ?>">Frequency *</label>
                                        <input type="text" class="form-control form-control-sm rx-med-frequency" id="medFrequency_<?= e((string) $idx) ?>" list="frequencyPresets" name="items[<?= e((string) $idx) ?>][frequency]" value="<?= e((string) ($item['frequency'] ?? '')) ?>" maxlength="80" placeholder="e.g. 1-0-1 (Twice daily)" required>
                                    </div>
                                    <div class="col-12 col-md-3">
                                        <label class="form-label small fw-semibold mb-1" for="medFood_<?= e((string) $idx) ?>">Food Instruction</label>
                                        <select class="form-select form-select-sm rx-med-food" id="medFood_<?= e((string) $idx) ?>" name="items[<?= e((string) $idx) ?>][food_instruction]">
                                            <?php foreach ($foodOptions as $fCode => $fLbl): ?>
                                                <option value="<?= e($fCode) ?>" <?= (($item['food_instruction'] ?? 'after_food') === $fCode) ? 'selected' : '' ?>>
                                                    <?= e($fLbl) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-12 col-md-4">
                                        <label class="form-label small fw-semibold mb-1" for="medInst_<?= e((string) $idx) ?>">Special Instructions</label>
                                        <input type="text" class="form-control form-control-sm rx-med-instructions" id="medInst_<?= e((string) $idx) ?>" name="items[<?= e((string) $idx) ?>][instructions]" value="<?= e((string) ($item['instructions'] ?? '')) ?>" maxlength="255" placeholder="e.g. With warm water">
                                    </div>

                                    <!-- Smart Duration Block -->
                                    <div class="col-12 col-md-6">
                                        <div class="rx-smart-box border rounded p-2">
                                            <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                                <label class="form-label small fw-semibold mb-0" for="medDurVal_<?= e((string) $idx) ?>">Duration *</label>
                                                <span class="badge badge-neutral rx-duration-preview<?= ($durEqDays !== null && $durUnit !== 'days') ? '' : ' d-none' ?>" style="font-size: 0.68rem;">
                                                    <?= ($durEqDays !== null && $durUnit !== 'days') ? e(($durUnit === 'weeks' ? '= ' : '≈ ') . $durEqDays . ' days') : '' ?>
                                                </span>
                                            </div>
                                            <input type="hidden" class="rx-med-duration" name="items[<?= e((string) $idx) ?>][duration]" value="<?= e($durCanon) ?>">
                                            <div class="rx-duration-numeric-group<?= $durLegacy !== '' ? ' d-none' : '' ?>">
                                                <div class="input-group input-group-sm">
                                                    <input
                                                        type="number"
                                                        class="form-control rx-med-duration-val"
                                                        id="medDurVal_<?= e((string) $idx) ?>"
                                                        name="items[<?= e((string) $idx) ?>][duration_value]"
                                                        min="1"
                                                        max="999"
                                                        step="1"
                                                        inputmode="numeric"
                                                        value="<?= e($durVal) ?>"
                                                        placeholder="Enter number"
                                                        <?= $durLegacy === '' ? 'required' : '' ?>
                                                    >
                                                    <select class="form-select rx-med-duration-unit" name="items[<?= e((string) $idx) ?>][duration_unit]" aria-label="Duration unit" style="max-width: 110px;">
                                                        <?php foreach ($durationUnits as $uCode => $uLbl): ?>
                                                            <option value="<?= e($uCode) ?>" <?= $durUnit === $uCode ? 'selected' : '' ?>><?= e($uLbl) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="rx-duration-legacy-bar<?= $durLegacy === '' ? ' d-none' : '' ?>">
                                                <div class="input-group input-group-sm">
                                                    <input type="text" class="form-control rx-med-duration-legacy" value="<?= e($durLegacy) ?>" maxlength="80" placeholder="Custom duration text">
                                                    <button type="button" class="btn btn-outline-secondary btn-duration-use-numeric" title="Switch to numeric duration">Numeric</button>
                                                </div>
                                                <div class="text-muted mt-1" style="font-size: 0.7rem;">Preserved legacy duration text.</div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Smart Quantity Block -->
                                    <div class="col-12 col-md-6">
                                        <div class="rx-smart-box border rounded p-2">
                                            <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                                <label class="form-label small fw-semibold mb-0" for="medQtyVal_<?= e((string) $idx) ?>">Quantity</label>
                                                <span class="text-muted" style="font-size: 0.7rem;">Confirm manually (optional)</span>
                                            </div>
                                            <input type="hidden" class="rx-med-quantity" name="items[<?= e((string) $idx) ?>][quantity]" value="<?= e($qtyCanon) ?>">
                                            <div class="rx-qty-numeric-group<?= $qtyLegacy !== '' ? ' d-none' : '' ?>">
                                                <div class="input-group input-group-sm">
                                                    <input
                                                        type="number"
                                                        class="form-control rx-med-qty-val"
                                                        id="medQtyVal_<?= e((string) $idx) ?>"
                                                        name="items[<?= e((string) $idx) ?>][quantity_value]"
                                                        min="0.1"
                                                        max="99999"
                                                        step="any"
                                                        inputmode="decimal"
                                                        value="<?= e($qtyVal) ?>"
                                                        placeholder="Custom qty"
                                                    >
                                                    <select class="form-select rx-med-qty-unit" name="items[<?= e((string) $idx) ?>][quantity_unit]" aria-label="Quantity unit" style="max-width: 118px;">
                                                        <?php foreach ($quantityUnits as $quCode => $quLbl): ?>
                                                            <option value="<?= e($quCode) ?>" <?= $qtyUnit === $quCode ? 'selected' : '' ?>><?= e($quLbl) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="button" class="btn btn-outline-secondary btn-clear-qty<?= $qtyVal === '' ? ' d-none' : '' ?>" title="Clear quantity" aria-label="Clear quantity">
                                                        <i class="bi bi-x-lg"></i>
                                                    </button>
                                                </div>
                                                <div class="rx-quick-chips mt-2" role="group" aria-label="Quick quantity suggestions">
                                                    <?php foreach ($quantityPresets as $qp): ?>
                                                        <button
                                                            type="button"
                                                            class="btn btn-sm rx-quick-chip btn-qty-preset<?= ($qtyVal === (string) $qp) ? ' is-selected' : '' ?>"
                                                            data-qty-value="<?= e((string) $qp) ?>"
                                                        >
                                                            <?= e((string) $qp) ?>
                                                        </button>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                            <div class="rx-qty-legacy-bar<?= $qtyLegacy === '' ? ' d-none' : '' ?>">
                                                <div class="input-group input-group-sm">
                                                    <input type="text" class="form-control rx-med-qty-legacy" value="<?= e($qtyLegacy) ?>" maxlength="40" placeholder="Custom quantity text">
                                                    <button type="button" class="btn btn-outline-secondary btn-qty-use-numeric" title="Switch to numeric quantity">Numeric</button>
                                                </div>
                                                <div class="text-muted mt-1" style="font-size: 0.7rem;">Preserved legacy quantity text.</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="rx-row-library-bar mt-2 pt-2 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <div class="form-check mb-0">
                                            <input class="form-check-input rx-save-lib-check" type="checkbox" id="saveLib_<?= e((string) $idx) ?>" name="items[<?= e((string) $idx) ?>][save_to_library]" value="1" <?= !empty($item['save_to_library']) ? 'checked' : '' ?>>
                                            <label class="form-check-label small" for="saveLib_<?= e((string) $idx) ?>">
                                                Save to My Medicine Library
                                            </label>
                                        </div>
                                        <span class="rx-lib-feedback small" aria-live="polite"></span>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1">
                                        <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2 btn-save-lib-now">
                                            <i class="bi bi-bookmark-plus me-1"></i>Save to Library
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 btn-update-lib-tpl d-none">
                                            <i class="bi bi-arrow-repeat me-1"></i>Update Saved Template
                                        </button>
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
        const durationUnits = <?= json_encode($durationUnits, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const quantityPresets = <?= json_encode($quantityPresets, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const quantityUnits = <?= json_encode($quantityUnits, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const appTodayDate = <?= json_encode($todayAppDate, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const defaultDoctorName = <?= json_encode((string) $doctorProfile['full_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const medicineLibrary = <?= json_encode($doctorMedicineLibrary, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        let totalLibraryCount = <?= json_encode((int) $medicineLibraryCount, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const libraryApiUrl = <?= json_encode(url('modules/prescriptions/medicine_library_api.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const csrfToken = <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        const patientSelect = document.getElementById('rx_patient_id');
        const consultSelect = document.getElementById('rx_consultation_id');
        const allergyBanner = document.getElementById('patientAllergyBanner');
        const diagInput = document.getElementById('diagnosis_summary');
        const followInput = document.getElementById('rx_follow_up_date');
        const followPreview = document.getElementById('followupDatePreview');
        const followFeedback = document.getElementById('followupDateFeedback');
        const clearFollowBtn = document.getElementById('btnClearFollowup');
        const followPresetBtns = Array.from(document.querySelectorAll('.btn-followup-preset'));
        const sigInput = document.getElementById('doctor_signature');
        const sigPreview = document.getElementById('signaturePreviewText');
        const headerLibCount = document.getElementById('headerLibraryCount');

        const isValidYmd = (str) => {
            if (!/^\d{4}-\d{2}-\d{2}$/.test(str)) return false;
            const [y, m, d] = str.split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d));
            return dt.getUTCFullYear() === y && (dt.getUTCMonth() + 1) === m && dt.getUTCDate() === d;
        };

        const formatReadableYmd = (str) => {
            if (!isValidYmd(str)) return '';
            const [y, m, d] = str.split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d));
            return dt.toLocaleDateString('en-US', {
                timeZone: 'UTC',
                weekday: 'short',
                month: 'short',
                day: 'numeric',
                year: 'numeric',
            });
        };

        const syncFollowupUi = () => {
            if (!followInput) return;
            const val = followInput.value.trim();
            followPresetBtns.forEach((btn) => {
                btn.classList.toggle('is-selected', val !== '' && btn.getAttribute('data-followup-date') === val);
            });
            if (clearFollowBtn) {
                clearFollowBtn.classList.toggle('d-none', val === '');
            }
            if (val === '') {
                followInput.setCustomValidity('');
                if (followPreview) followPreview.textContent = '';
                if (followFeedback) {
                    followFeedback.textContent = '';
                    followFeedback.classList.add('d-none');
                }
                return;
            }
            if (!isValidYmd(val)) {
                followInput.setCustomValidity('Please enter a valid calendar date.');
                if (followPreview) followPreview.textContent = '';
                if (followFeedback) {
                    followFeedback.textContent = 'Please select a valid calendar date.';
                    followFeedback.classList.remove('d-none');
                }
                return;
            }
            if (appTodayDate && val < appTodayDate) {
                const msg = `Follow-up date cannot be earlier than ${appTodayDate}.`;
                followInput.setCustomValidity(msg);
                if (followPreview) followPreview.textContent = '';
                if (followFeedback) {
                    followFeedback.textContent = msg;
                    followFeedback.classList.remove('d-none');
                }
                return;
            }
            followInput.setCustomValidity('');
            if (followFeedback) {
                followFeedback.textContent = '';
                followFeedback.classList.add('d-none');
            }
            if (followPreview) {
                followPreview.textContent = formatReadableYmd(val);
            }
        };

        if (followInput) {
            followInput.addEventListener('input', syncFollowupUi);
            followInput.addEventListener('change', syncFollowupUi);
            followPresetBtns.forEach((btn) => {
                btn.addEventListener('click', () => {
                    const targetDate = btn.getAttribute('data-followup-date') || '';
                    if (targetDate !== '') {
                        followInput.value = targetDate;
                        syncFollowupUi();
                    }
                });
            });
            if (clearFollowBtn) {
                clearFollowBtn.addEventListener('click', () => {
                    followInput.value = '';
                    syncFollowupUi();
                    followInput.focus();
                });
            }
            syncFollowupUi();
        }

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
                    syncFollowupUi();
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

        const normalizeText = (val) => String(val || '').trim().replace(/\s+/g, ' ');

        const updateHeaderLibraryCount = () => {
            if (headerLibCount) {
                headerLibCount.textContent = String(totalLibraryCount);
            }
        };

        const upsertLocalLibraryTemplate = (tpl) => {
            if (!tpl || !tpl.id) return;
            const existingIdx = medicineLibrary.findIndex((item) => Number(item.id) === Number(tpl.id));
            if (existingIdx >= 0) {
                medicineLibrary[existingIdx] = tpl;
            } else {
                medicineLibrary.push(tpl);
                totalLibraryCount += 1;
                updateHeaderLibraryCount();
            }
            medicineLibrary.sort((a, b) => {
                const cmp = String(a.medicine_name).localeCompare(String(b.medicine_name));
                return cmp !== 0 ? cmp : String(a.strength || '').localeCompare(String(b.strength || ''));
            });
        };

        const setRowFeedback = (row, message, tone = 'muted') => {
            const fb = row.querySelector('.rx-lib-feedback');
            if (!fb) return;
            fb.className = 'rx-lib-feedback small';
            if (tone === 'success') fb.classList.add('text-success', 'fw-semibold');
            else if (tone === 'danger') fb.classList.add('text-danger', 'fw-semibold');
            else if (tone === 'warning') fb.classList.add('text-warning', 'fw-semibold');
            else fb.classList.add('text-muted');
            fb.textContent = message;
        };

        const formatDurationLabel = (val, unit) => {
            const num = parseInt(String(val || ''), 10);
            if (!Number.isFinite(num) || num <= 0) return '';
            const singularMap = { days: 'day', weeks: 'week', months: 'month', years: 'year' };
            const norm = singularMap[unit] ? unit : 'days';
            return `${num} ${num === 1 ? singularMap[norm] : norm}`;
        };

        const formatQuantityLabel = (val, unit) => {
            const str = String(val || '').trim();
            const num = Number(str);
            if (!str || !Number.isFinite(num) || num <= 0) return '';
            const cleanNum = str.replace(/(\.\d*?[1-9])0+$/, '$1').replace(/\.0+$/, '');
            const isOne = num === 1;
            const labels = {
                tablets: isOne ? 'Tablet' : 'Tablets',
                capsules: isOne ? 'Capsule' : 'Capsules',
                ml: 'ml',
                drops: isOne ? 'Drop' : 'Drops',
                bottles: isOne ? 'Bottle' : 'Bottles',
                sachets: isOne ? 'Sachet' : 'Sachets',
                units: isOne ? 'Unit' : 'Units',
            };
            return `${cleanNum} ${labels[unit] || 'Tablets'}`;
        };

        const parseDurationPartsClient = (raw) => {
            const clean = normalizeText(raw);
            if (!clean) return { value: '', unit: 'days', text: '', isCustom: false };
            const m = clean.match(/^(\d{1,3})\s*(days?|d|weeks?|wks?|w|months?|mos?|mo|m|years?|yrs?|y)?$/i);
            if (m && parseInt(m[1], 10) > 0) {
                const val = parseInt(m[1], 10);
                const rawU = (m[2] || '').toLowerCase();
                let unit = 'days';
                if (rawU.startsWith('w')) unit = 'weeks';
                else if (rawU.startsWith('m')) unit = 'months';
                else if (rawU.startsWith('y')) unit = 'years';
                return { value: String(val), unit, text: formatDurationLabel(val, unit), isCustom: false };
            }
            return { value: '', unit: 'days', text: clean, isCustom: true };
        };

        const parseQuantityPartsClient = (raw) => {
            const clean = normalizeText(raw);
            if (!clean) return { value: '', unit: 'tablets', text: '', isCustom: false };
            const m = clean.match(/^(\d+(?:\.\d{1,2})?)\s*(tabs?|tablets?|caps?|capsules?|mls?|milliliters?|drops?|gtts?|bottles?|btls?|sachets?|packs?|units?|u)?$/i);
            if (m && Number(m[1]) > 0) {
                const rawU = (m[2] || '').toLowerCase();
                let unit = 'tablets';
                if (rawU.startsWith('cap')) unit = 'capsules';
                else if (rawU.startsWith('ml') || rawU.startsWith('milli')) unit = 'ml';
                else if (rawU.startsWith('drop') || rawU.startsWith('gtt')) unit = 'drops';
                else if (rawU.startsWith('bo') || rawU.startsWith('btl')) unit = 'bottles';
                else if (rawU.startsWith('sa') || rawU.startsWith('pa')) unit = 'sachets';
                else if (rawU === 'u' || rawU.startsWith('unit')) unit = 'units';
                return { value: m[1], unit, text: formatQuantityLabel(m[1], unit), isCustom: false };
            }
            return { value: '', unit: 'tablets', text: clean, isCustom: true };
        };

        const getRowFields = (row) => ({
            nameInput: row.querySelector('.rx-med-name-input'),
            strengthInput: row.querySelector('.rx-med-strength'),
            dosageInput: row.querySelector('.rx-med-dosage'),
            freqInput: row.querySelector('.rx-med-frequency'),
            durationInput: row.querySelector('.rx-med-duration'),
            durationValInput: row.querySelector('.rx-med-duration-val'),
            durationUnitSelect: row.querySelector('.rx-med-duration-unit'),
            durationLegacyInput: row.querySelector('.rx-med-duration-legacy'),
            durationNumericGroup: row.querySelector('.rx-duration-numeric-group'),
            durationLegacyBar: row.querySelector('.rx-duration-legacy-bar'),
            durationPreview: row.querySelector('.rx-duration-preview'),
            qtyInput: row.querySelector('.rx-med-quantity'),
            qtyValInput: row.querySelector('.rx-med-qty-val'),
            qtyUnitSelect: row.querySelector('.rx-med-qty-unit'),
            qtyLegacyInput: row.querySelector('.rx-med-qty-legacy'),
            qtyNumericGroup: row.querySelector('.rx-qty-numeric-group'),
            qtyLegacyBar: row.querySelector('.rx-qty-legacy-bar'),
            clearQtyBtn: row.querySelector('.btn-clear-qty'),
            foodSelect: row.querySelector('.rx-med-food'),
            instInput: row.querySelector('.rx-med-instructions'),
            saveCheck: row.querySelector('.rx-save-lib-check'),
            saveNowBtn: row.querySelector('.btn-save-lib-now'),
            updateTplBtn: row.querySelector('.btn-update-lib-tpl'),
            tplPill: row.querySelector('.rx-template-pill'),
            tplPillText: row.querySelector('.rx-template-pill-text'),
            menu: row.querySelector('.rx-autocomplete-menu'),
        });

        const syncRowDurationUi = (row) => {
            const f = getRowFields(row);
            const inLegacy = f.durationLegacyBar && !f.durationLegacyBar.classList.contains('d-none');
            if (inLegacy) {
                const legacyTxt = normalizeText(f.durationLegacyInput ? f.durationLegacyInput.value : '');
                if (f.durationInput) f.durationInput.value = legacyTxt;
                if (f.durationValInput) f.durationValInput.required = false;
                if (f.durationPreview) f.durationPreview.classList.add('d-none');
                return;
            }
            if (f.durationValInput) f.durationValInput.required = true;
            const rawVal = f.durationValInput ? f.durationValInput.value.trim() : '';
            const unit = f.durationUnitSelect ? f.durationUnitSelect.value : 'days';
            const num = parseInt(rawVal, 10);
            const validNum = /^\d+$/.test(rawVal) && num > 0 && num <= 999;

            if (f.durationInput) {
                f.durationInput.value = validNum ? formatDurationLabel(num, unit) : '';
            }
            if (f.durationPreview) {
                if (validNum && unit !== 'days') {
                    const eqDays = unit === 'weeks' ? num * 7 : (unit === 'months' ? num * 30 : num * 365);
                    f.durationPreview.textContent = (unit === 'weeks' ? '= ' : '≈ ') + eqDays + ' days';
                    f.durationPreview.classList.remove('d-none');
                } else {
                    f.durationPreview.textContent = '';
                    f.durationPreview.classList.add('d-none');
                }
            }
        };

        const syncRowQuantityUi = (row) => {
            const f = getRowFields(row);
            const inLegacy = f.qtyLegacyBar && !f.qtyLegacyBar.classList.contains('d-none');
            if (inLegacy) {
                const legacyTxt = normalizeText(f.qtyLegacyInput ? f.qtyLegacyInput.value : '');
                if (f.qtyInput) f.qtyInput.value = legacyTxt;
                row.querySelectorAll('.btn-qty-preset').forEach((b) => b.classList.remove('is-selected'));
                return;
            }
            const rawVal = f.qtyValInput ? f.qtyValInput.value.trim() : '';
            const unit = f.qtyUnitSelect ? f.qtyUnitSelect.value : 'tablets';
            const num = Number(rawVal);
            const validNum = /^\d+(?:\.\d{1,2})?$/.test(rawVal) && Number.isFinite(num) && num > 0;

            if (f.qtyInput) {
                f.qtyInput.value = validNum ? formatQuantityLabel(rawVal, unit) : '';
            }
            if (f.clearQtyBtn) {
                f.clearQtyBtn.classList.toggle('d-none', rawVal === '');
            }
            row.querySelectorAll('.btn-qty-preset').forEach((btn) => {
                const pVal = btn.getAttribute('data-qty-value') || '';
                btn.classList.toggle('is-selected', rawVal !== '' && Number(rawVal) === Number(pVal));
            });
        };

        const setDurationNumericMode = (row, val, unit) => {
            const f = getRowFields(row);
            if (f.durationLegacyBar) f.durationLegacyBar.classList.add('d-none');
            if (f.durationNumericGroup) f.durationNumericGroup.classList.remove('d-none');
            if (f.durationLegacyInput) f.durationLegacyInput.value = '';
            if (f.durationValInput) f.durationValInput.value = val || '';
            if (f.durationUnitSelect) f.durationUnitSelect.value = unit || 'days';
            syncRowDurationUi(row);
        };

        const setDurationLegacyMode = (row, text) => {
            const f = getRowFields(row);
            if (f.durationNumericGroup) f.durationNumericGroup.classList.add('d-none');
            if (f.durationLegacyBar) f.durationLegacyBar.classList.remove('d-none');
            if (f.durationValInput) f.durationValInput.value = '';
            if (f.durationLegacyInput) f.durationLegacyInput.value = text || '';
            syncRowDurationUi(row);
        };

        const setQuantityNumericMode = (row, val, unit) => {
            const f = getRowFields(row);
            if (f.qtyLegacyBar) f.qtyLegacyBar.classList.add('d-none');
            if (f.qtyNumericGroup) f.qtyNumericGroup.classList.remove('d-none');
            if (f.qtyLegacyInput) f.qtyLegacyInput.value = '';
            if (f.qtyValInput) f.qtyValInput.value = val || '';
            if (f.qtyUnitSelect) f.qtyUnitSelect.value = unit || 'tablets';
            syncRowQuantityUi(row);
        };

        const setQuantityLegacyMode = (row, text) => {
            const f = getRowFields(row);
            if (f.qtyNumericGroup) f.qtyNumericGroup.classList.add('d-none');
            if (f.qtyLegacyBar) f.qtyLegacyBar.classList.remove('d-none');
            if (f.qtyValInput) f.qtyValInput.value = '';
            if (f.qtyLegacyInput) f.qtyLegacyInput.value = text || '';
            syncRowQuantityUi(row);
        };

        const getRowValues = (row) => {
            syncRowDurationUi(row);
            syncRowQuantityUi(row);
            const f = getRowFields(row);
            const durLegacyVisible = f.durationLegacyBar && !f.durationLegacyBar.classList.contains('d-none');
            const qtyLegacyVisible = f.qtyLegacyBar && !f.qtyLegacyBar.classList.contains('d-none');
            return {
                medicine_name: normalizeText(f.nameInput ? f.nameInput.value : ''),
                strength: normalizeText(f.strengthInput ? f.strengthInput.value : ''),
                dosage: normalizeText(f.dosageInput ? f.dosageInput.value : ''),
                frequency: normalizeText(f.freqInput ? f.freqInput.value : ''),
                duration: normalizeText(f.durationInput ? f.durationInput.value : ''),
                duration_value: durLegacyVisible ? '' : (f.durationValInput ? f.durationValInput.value.trim() : ''),
                duration_unit: f.durationUnitSelect ? f.durationUnitSelect.value : 'days',
                quantity: normalizeText(f.qtyInput ? f.qtyInput.value : ''),
                quantity_value: qtyLegacyVisible ? '' : (f.qtyValInput ? f.qtyValInput.value.trim() : ''),
                quantity_unit: f.qtyUnitSelect ? f.qtyUnitSelect.value : 'tablets',
                food_instruction: f.foodSelect ? f.foodSelect.value : 'after_food',
                special_instructions: String(f.instInput ? f.instInput.value : '').trim(),
            };
        };

        const templateDiffersFromRow = (tpl, row) => {
            if (!tpl) return false;
            const vals = getRowValues(row);
            const tplDur = parseDurationPartsClient(tpl.duration || '');
            const rowDur = parseDurationPartsClient(vals.duration || '');
            const tplQty = parseQuantityPartsClient(tpl.quantity || '');
            const rowQty = parseQuantityPartsClient(vals.quantity || '');
            return (
                vals.medicine_name.toLowerCase() !== String(tpl.medicine_name || '').toLowerCase() ||
                vals.strength.toLowerCase() !== String(tpl.strength || '').toLowerCase() ||
                vals.dosage !== String(tpl.dosage || '') ||
                vals.frequency !== String(tpl.frequency || '') ||
                rowDur.text !== tplDur.text ||
                rowQty.text !== tplQty.text ||
                vals.food_instruction !== String(tpl.food_instruction || 'after_food') ||
                vals.special_instructions !== String(tpl.special_instructions || '')
            );
        };

        const syncRowTemplateState = (row) => {
            const f = getRowFields(row);
            const tplId = Number(row.getAttribute('data-template-id') || '0');
            const tpl = tplId > 0 ? medicineLibrary.find((m) => Number(m.id) === tplId) : null;

            if (tpl && normalizeText(f.nameInput ? f.nameInput.value : '').toLowerCase() === String(tpl.medicine_name || '').toLowerCase()) {
                if (f.tplPill && f.tplPillText) {
                    f.tplPillText.textContent = 'From Library' + (tpl.strength ? ` (${tpl.strength})` : '');
                    f.tplPill.classList.remove('d-none');
                }
                if (f.updateTplBtn) {
                    f.updateTplBtn.classList.toggle('d-none', !templateDiffersFromRow(tpl, row));
                }
            } else {
                row.setAttribute('data-template-id', '');
                if (f.tplPill) f.tplPill.classList.add('d-none');
                if (f.updateTplBtn) f.updateTplBtn.classList.add('d-none');
            }
        };

        const closeAutocomplete = (row) => {
            const f = getRowFields(row);
            if (!f.menu || !f.nameInput) return;
            f.menu.classList.add('d-none');
            f.menu.textContent = '';
            f.nameInput.setAttribute('aria-expanded', 'false');
            f.nameInput.removeAttribute('aria-activedescendant');
        };

        const closeAllAutocompletes = (exceptRow = null) => {
            if (!container) return;
            container.querySelectorAll('.rx-item-row').forEach((r) => {
                if (r !== exceptRow) closeAutocomplete(r);
            });
        };

        const applyTemplateToRow = (row, tpl) => {
            const f = getRowFields(row);
            if (f.nameInput) f.nameInput.value = tpl.medicine_name || '';
            if (f.strengthInput) f.strengthInput.value = tpl.strength || '';
            if (f.dosageInput) f.dosageInput.value = tpl.dosage || '';
            if (f.freqInput) f.freqInput.value = tpl.frequency || '';

            const durParsed = tpl.duration_value
                ? { value: String(tpl.duration_value), unit: tpl.duration_unit || 'days', isCustom: false, text: tpl.duration || '' }
                : parseDurationPartsClient(tpl.duration || '');
            if (durParsed.isCustom) {
                setDurationLegacyMode(row, durParsed.text);
            } else {
                setDurationNumericMode(row, durParsed.value, durParsed.unit);
            }

            const qtyParsed = tpl.quantity_value
                ? { value: String(tpl.quantity_value), unit: tpl.quantity_unit || 'tablets', isCustom: false, text: tpl.quantity || '' }
                : parseQuantityPartsClient(tpl.quantity || '');
            if (qtyParsed.isCustom) {
                setQuantityLegacyMode(row, qtyParsed.text);
            } else {
                setQuantityNumericMode(row, qtyParsed.value, qtyParsed.unit);
            }

            if (f.foodSelect && tpl.food_instruction) f.foodSelect.value = tpl.food_instruction;
            if (f.instInput) f.instInput.value = tpl.special_instructions || '';
            if (f.saveCheck) f.saveCheck.checked = false;

            row.setAttribute('data-template-id', String(tpl.id));
            syncRowTemplateState(row);
            setRowFeedback(row, 'Auto-filled from your library. Edits here only apply to this patient.', 'muted');
            closeAutocomplete(row);
        };

        const filterMatchesLocal = (query) => {
            const q = normalizeText(query).toLowerCase();
            if (q === '') return medicineLibrary.slice(0, 20);
            const prefixMatches = [];
            const partialMatches = [];
            medicineLibrary.forEach((m) => {
                const hay = [m.medicine_name, m.strength, m.dosage, m.frequency, m.special_instructions].join(' ').toLowerCase();
                if (!hay.includes(q)) return;
                if (String(m.medicine_name || '').toLowerCase().startsWith(q)) {
                    prefixMatches.push(m);
                } else {
                    partialMatches.push(m);
                }
            });
            return prefixMatches.concat(partialMatches).slice(0, 25);
        };

        const renderAutocompleteMenu = (row, matches, query) => {
            const f = getRowFields(row);
            if (!f.menu || !f.nameInput) return;

            const rowIdx = row.getAttribute('data-row-index') || '0';
            f.menu.textContent = '';

            const header = document.createElement('div');
            header.className = 'rx-autocomplete-header';
            header.textContent = matches.length > 0
                ? `Your Medicine Library (${matches.length} match${matches.length === 1 ? '' : 'es'})`
                : (normalizeText(query) === ''
                    ? 'Your Medicine Library is empty — enter medicine details below'
                    : 'No saved match — keep typing to prescribe a new medicine');
            f.menu.appendChild(header);

            matches.forEach((tpl, i) => {
                const opt = document.createElement('button');
                opt.type = 'button';
                opt.className = 'rx-autocomplete-option' + (i === 0 ? ' is-active' : '');
                opt.id = `rxOpt_${rowIdx}_${tpl.id}`;
                opt.setAttribute('role', 'option');
                opt.setAttribute('aria-selected', i === 0 ? 'true' : 'false');
                opt.setAttribute('data-template-id', String(tpl.id));

                const top = document.createElement('div');
                top.className = 'rx-autocomplete-title';
                const nameSpan = document.createElement('span');
                nameSpan.className = 'fw-semibold';
                nameSpan.textContent = tpl.medicine_name;
                top.appendChild(nameSpan);

                if (tpl.strength) {
                    const strBadge = document.createElement('span');
                    strBadge.className = 'badge bg-teal-soft';
                    strBadge.textContent = tpl.strength;
                    top.appendChild(strBadge);
                }

                const summary = document.createElement('div');
                summary.className = 'rx-autocomplete-meta';
                const parts = [tpl.dosage, tpl.frequency, tpl.duration, tpl.food_label].filter(Boolean);
                if (tpl.quantity) parts.push(`Qty: ${tpl.quantity}`);
                summary.textContent = parts.join(' · ');

                opt.appendChild(top);
                opt.appendChild(summary);

                opt.addEventListener('mousedown', (ev) => {
                    ev.preventDefault();
                    applyTemplateToRow(row, tpl);
                });

                opt.addEventListener('mouseenter', () => {
                    f.menu.querySelectorAll('.rx-autocomplete-option').forEach((el) => {
                        el.classList.remove('is-active');
                        el.setAttribute('aria-selected', 'false');
                    });
                    opt.classList.add('is-active');
                    opt.setAttribute('aria-selected', 'true');
                    f.nameInput.setAttribute('aria-activedescendant', opt.id);
                });

                f.menu.appendChild(opt);
            });

            if (matches.length > 0) {
                f.nameInput.setAttribute('aria-activedescendant', `rxOpt_${rowIdx}_${matches[0].id}`);
            } else {
                f.nameInput.removeAttribute('aria-activedescendant');
            }

            f.menu.classList.remove('d-none');
            f.nameInput.setAttribute('aria-expanded', 'true');
        };

        let remoteSearchTimer = null;
        const openAutocompleteForRow = (row, query) => {
            closeAllAutocompletes(row);
            const localMatches = filterMatchesLocal(query);
            renderAutocompleteMenu(row, localMatches, query);

            if (totalLibraryCount >= 200) {
                clearTimeout(remoteSearchTimer);
                remoteSearchTimer = setTimeout(async () => {
                    try {
                        const resp = await fetch(`${libraryApiUrl}?q=${encodeURIComponent(query)}&limit=25`, { credentials: 'same-origin' });
                        const data = await resp.json();
                        if (data && data.ok && Array.isArray(data.items)) {
                            const f = getRowFields(row);
                            if (f.menu && !f.menu.classList.contains('d-none')) {
                                renderAutocompleteMenu(row, data.items, query);
                            }
                        }
                    } catch (e) {}
                }, 180);
            }
        };

        const moveHighlight = (row, delta) => {
            const f = getRowFields(row);
            if (!f.menu || f.menu.classList.contains('d-none')) return false;
            const opts = Array.from(f.menu.querySelectorAll('.rx-autocomplete-option'));
            if (opts.length === 0) return false;
            let activeIdx = opts.findIndex((el) => el.classList.contains('is-active'));
            if (activeIdx < 0) activeIdx = 0;
            else activeIdx = (activeIdx + delta + opts.length) % opts.length;

            opts.forEach((el, idx) => {
                const isAct = idx === activeIdx;
                el.classList.toggle('is-active', isAct);
                el.setAttribute('aria-selected', isAct ? 'true' : 'false');
                if (isAct && f.nameInput) {
                    f.nameInput.setAttribute('aria-activedescendant', el.id);
                    el.scrollIntoView({ block: 'nearest' });
                }
            });
            return true;
        };

        const saveOrUpdateRowLibrary = async (row, mode) => {
            const vals = getRowValues(row);
            if (!vals.medicine_name || !vals.dosage || !vals.frequency || !vals.duration) {
                setRowFeedback(row, 'Enter medicine name, dosage, frequency, and duration first.', 'danger');
                return;
            }

            const payload = {
                action: mode,
                medicine_name: vals.medicine_name,
                strength: vals.strength,
                dosage: vals.dosage,
                frequency: vals.frequency,
                duration: vals.duration,
                duration_value: vals.duration_value,
                duration_unit: vals.duration_unit,
                quantity: vals.quantity,
                quantity_value: vals.quantity_value,
                quantity_unit: vals.quantity_unit,
                food_instruction: vals.food_instruction,
                special_instructions: vals.special_instructions,
            };

            if (mode === 'update') {
                const tid = Number(row.getAttribute('data-template-id') || '0');
                if (tid <= 0) {
                    setRowFeedback(row, 'Select a saved medicine template first.', 'danger');
                    return;
                }
                payload.template_id = tid;
            }

            const f = getRowFields(row);
            if (f.saveNowBtn) f.saveNowBtn.disabled = true;
            if (f.updateTplBtn) f.updateTplBtn.disabled = true;
            setRowFeedback(row, mode === 'update' ? 'Updating template...' : 'Saving to library...', 'muted');

            try {
                const resp = await fetch(libraryApiUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrfToken,
                    },
                    body: JSON.stringify(payload),
                });
                const data = await resp.json();
                if (!resp.ok || !data.ok) {
                    setRowFeedback(row, (data && data.error) ? data.error : 'Unable to save template.', 'danger');
                    return;
                }

                if (data.template) {
                    upsertLocalLibraryTemplate(data.template);
                    row.setAttribute('data-template-id', String(data.template.id));
                    if (f.saveCheck) f.saveCheck.checked = false;
                    syncRowTemplateState(row);
                }
                setRowFeedback(
                    row,
                    mode === 'update' ? 'Saved template updated in your library.' : 'Saved to your personal medicine library.',
                    'success'
                );
            } catch (err) {
                setRowFeedback(row, 'Network error while saving medicine template.', 'danger');
            } finally {
                if (f.saveNowBtn) f.saveNowBtn.disabled = false;
                if (f.updateTplBtn) f.updateTplBtn.disabled = false;
            }
        };

        const bindRowEvents = (row) => {
            const f = getRowFields(row);

            if (f.nameInput) {
                f.nameInput.addEventListener('focus', () => {
                    openAutocompleteForRow(row, f.nameInput.value);
                });
                f.nameInput.addEventListener('input', () => {
                    syncRowTemplateState(row);
                    openAutocompleteForRow(row, f.nameInput.value);
                });
                f.nameInput.addEventListener('keydown', (e) => {
                    const isOpen = f.menu && !f.menu.classList.contains('d-none');
                    if (e.key === 'ArrowDown') {
                        e.preventDefault();
                        if (!isOpen) {
                            openAutocompleteForRow(row, f.nameInput.value);
                        } else {
                            moveHighlight(row, 1);
                        }
                    } else if (e.key === 'ArrowUp') {
                        e.preventDefault();
                        if (isOpen) moveHighlight(row, -1);
                    } else if (e.key === 'Enter' && isOpen) {
                        const activeOpt = f.menu.querySelector('.rx-autocomplete-option.is-active');
                        if (activeOpt) {
                            e.preventDefault();
                            const tid = Number(activeOpt.getAttribute('data-template-id') || '0');
                            const tpl = medicineLibrary.find((m) => Number(m.id) === tid);
                            if (tpl) applyTemplateToRow(row, tpl);
                        }
                    } else if (e.key === 'Escape' && isOpen) {
                        e.preventDefault();
                        closeAutocomplete(row);
                    } else if (e.key === 'Tab' && isOpen) {
                        closeAutocomplete(row);
                    }
                });
                f.nameInput.addEventListener('blur', () => {
                    setTimeout(() => closeAutocomplete(row), 140);
                });
            }

            const browseBtn = row.querySelector('.rx-med-browse-btn');
            if (browseBtn) {
                browseBtn.addEventListener('click', () => {
                    const isOpen = f.menu && !f.menu.classList.contains('d-none');
                    if (isOpen) {
                        closeAutocomplete(row);
                    } else if (f.nameInput) {
                        f.nameInput.focus();
                        openAutocompleteForRow(row, f.nameInput.value);
                    }
                });
            }

            // Duration smart controls (never alters Quantity)
            if (f.durationValInput) {
                f.durationValInput.addEventListener('input', () => {
                    syncRowDurationUi(row);
                    syncRowTemplateState(row);
                });
            }
            if (f.durationUnitSelect) {
                f.durationUnitSelect.addEventListener('change', () => {
                    syncRowDurationUi(row);
                    syncRowTemplateState(row);
                });
            }
            if (f.durationLegacyInput) {
                f.durationLegacyInput.addEventListener('input', () => {
                    syncRowDurationUi(row);
                    syncRowTemplateState(row);
                });
            }
            const durUseNumBtn = row.querySelector('.btn-duration-use-numeric');
            if (durUseNumBtn) {
                durUseNumBtn.addEventListener('click', () => {
                    setDurationNumericMode(row, '', 'days');
                    if (f.durationValInput) f.durationValInput.focus();
                    syncRowTemplateState(row);
                });
            }

            // Quantity smart controls (independent from Duration)
            if (f.qtyValInput) {
                f.qtyValInput.addEventListener('input', () => {
                    syncRowQuantityUi(row);
                    syncRowTemplateState(row);
                });
            }
            if (f.qtyUnitSelect) {
                f.qtyUnitSelect.addEventListener('change', () => {
                    syncRowQuantityUi(row);
                    syncRowTemplateState(row);
                });
            }
            if (f.qtyLegacyInput) {
                f.qtyLegacyInput.addEventListener('input', () => {
                    syncRowQuantityUi(row);
                    syncRowTemplateState(row);
                });
            }
            row.querySelectorAll('.btn-qty-preset').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const qVal = btn.getAttribute('data-qty-value') || '';
                    const curUnit = f.qtyUnitSelect ? f.qtyUnitSelect.value : 'tablets';
                    setQuantityNumericMode(row, qVal, curUnit);
                    syncRowTemplateState(row);
                });
            });
            if (f.clearQtyBtn) {
                f.clearQtyBtn.addEventListener('click', () => {
                    const curUnit = f.qtyUnitSelect ? f.qtyUnitSelect.value : 'tablets';
                    setQuantityNumericMode(row, '', curUnit);
                    syncRowTemplateState(row);
                });
            }
            const qtyUseNumBtn = row.querySelector('.btn-qty-use-numeric');
            if (qtyUseNumBtn) {
                qtyUseNumBtn.addEventListener('click', () => {
                    setQuantityNumericMode(row, '', 'tablets');
                    if (f.qtyValInput) f.qtyValInput.focus();
                    syncRowTemplateState(row);
                });
            }

            [f.strengthInput, f.dosageInput, f.freqInput, f.foodSelect, f.instInput].forEach((el) => {
                if (!el) return;
                const evt = el.tagName === 'SELECT' ? 'change' : 'input';
                el.addEventListener(evt, () => syncRowTemplateState(row));
            });

            if (f.saveNowBtn) {
                f.saveNowBtn.addEventListener('click', () => saveOrUpdateRowLibrary(row, 'save'));
            }
            if (f.updateTplBtn) {
                f.updateTplBtn.addEventListener('click', () => saveOrUpdateRowLibrary(row, 'update'));
            }

            syncRowDurationUi(row);
            syncRowQuantityUi(row);
        };

        const reindexRows = () => {
            if (!container) return;
            const rows = container.querySelectorAll('.rx-item-row');
            rows.forEach((row, idx) => {
                row.setAttribute('data-row-index', String(idx));
                const badge = row.querySelector('.rx-row-badge');
                if (badge) badge.textContent = `Medicine #${idx + 1}`;

                row.querySelectorAll('input, select').forEach((el) => {
                    const name = el.getAttribute('name');
                    if (name) {
                        el.setAttribute('name', name.replace(/items\[\d+\]/, `items[${idx}]`));
                    }
                    const id = el.getAttribute('id');
                    if (id && /_\d+$/.test(id)) {
                        const newId = id.replace(/_\d+$/, `_${idx}`);
                        const lbl = row.querySelector(`label[for="${id}"]`);
                        if (lbl) lbl.setAttribute('for', newId);
                        el.setAttribute('id', newId);
                    }
                });

                const menu = row.querySelector('.rx-autocomplete-menu');
                const nameInput = row.querySelector('.rx-med-name-input');
                if (menu && nameInput) {
                    const listId = `rxSuggestList_${idx}`;
                    menu.id = listId;
                    nameInput.setAttribute('aria-controls', listId);
                }

                const remBtn = row.querySelector('.btn-remove-med');
                if (remBtn) {
                    remBtn.disabled = rows.length <= 1;
                }
            });
        };

        const createMedicineRowElement = (idx) => {
            const foodOptsHtml = Object.entries(foodOptions)
                .map(([k, v]) => `<option value="${k}" ${k === 'after_food' ? 'selected' : ''}>${v}</option>`)
                .join('');
            const durUnitOptsHtml = Object.entries(durationUnits)
                .map(([k, v]) => `<option value="${k}" ${k === 'days' ? 'selected' : ''}>${v}</option>`)
                .join('');
            const qtyUnitOptsHtml = Object.entries(quantityUnits)
                .map(([k, v]) => `<option value="${k}" ${k === 'tablets' ? 'selected' : ''}>${v}</option>`)
                .join('');
            const qtyChipsHtml = quantityPresets
                .map((q) => `<button type="button" class="btn btn-sm rx-quick-chip btn-qty-preset" data-qty-value="${q}">${q}</button>`)
                .join('');

            const div = document.createElement('div');
            div.className = 'rx-item-row border rounded p-3 position-relative';
            div.setAttribute('data-row-index', String(idx));
            div.setAttribute('data-template-id', '');
            div.innerHTML = `
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge bg-teal-soft rx-row-badge">Medicine #${idx + 1}</span>
                        <span class="badge badge-neutral rx-template-pill d-none">
                            <i class="bi bi-journal-check me-1"></i><span class="rx-template-pill-text">From Library</span>
                        </span>
                    </div>
                    <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2 btn-remove-med" title="Remove Medicine">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
                <div class="row g-2">
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-semibold mb-1" for="medName_${idx}">Medicine Name *</label>
                        <div class="rx-med-autocomplete position-relative">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input
                                    type="text"
                                    class="form-control rx-med-name-input"
                                    id="medName_${idx}"
                                    name="items[${idx}][medication_name]"
                                    maxlength="150"
                                    placeholder="Search library or enter medicine..."
                                    autocomplete="off"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-expanded="false"
                                    aria-controls="rxSuggestList_${idx}"
                                    required
                                >
                                <button type="button" class="btn btn-outline-secondary rx-med-browse-btn" title="Browse saved medicines" aria-label="Browse saved medicines">
                                    <i class="bi bi-chevron-down"></i>
                                </button>
                            </div>
                            <div class="rx-autocomplete-menu d-none" id="rxSuggestList_${idx}" role="listbox" aria-label="Saved medicine templates"></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label small fw-semibold mb-1" for="medStrength_${idx}">Strength</label>
                        <input type="text" class="form-control form-control-sm rx-med-strength" id="medStrength_${idx}" name="items[${idx}][strength]" maxlength="60" placeholder="e.g. 500 mg">
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label small fw-semibold mb-1" for="medDosage_${idx}">Dosage *</label>
                        <input type="text" class="form-control form-control-sm rx-med-dosage" id="medDosage_${idx}" name="items[${idx}][dosage]" maxlength="80" placeholder="e.g. 1 tablet" required>
                    </div>
                    <div class="col-12 col-md-5">
                        <label class="form-label small fw-semibold mb-1" for="medFrequency_${idx}">Frequency *</label>
                        <input type="text" class="form-control form-control-sm rx-med-frequency" id="medFrequency_${idx}" list="frequencyPresets" name="items[${idx}][frequency]" maxlength="80" placeholder="e.g. 1-0-1 (Twice daily)" required>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label small fw-semibold mb-1" for="medFood_${idx}">Food Instruction</label>
                        <select class="form-select form-select-sm rx-med-food" id="medFood_${idx}" name="items[${idx}][food_instruction]">${foodOptsHtml}</select>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label small fw-semibold mb-1" for="medInst_${idx}">Special Instructions</label>
                        <input type="text" class="form-control form-control-sm rx-med-instructions" id="medInst_${idx}" name="items[${idx}][instructions]" maxlength="255" placeholder="e.g. With warm water">
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="rx-smart-box border rounded p-2">
                            <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                <label class="form-label small fw-semibold mb-0" for="medDurVal_${idx}">Duration *</label>
                                <span class="badge badge-neutral rx-duration-preview d-none" style="font-size: 0.68rem;"></span>
                            </div>
                            <input type="hidden" class="rx-med-duration" name="items[${idx}][duration]" value="">
                            <div class="rx-duration-numeric-group">
                                <div class="input-group input-group-sm">
                                    <input type="number" class="form-control rx-med-duration-val" id="medDurVal_${idx}" name="items[${idx}][duration_value]" min="1" max="999" step="1" inputmode="numeric" placeholder="Enter number" required>
                                    <select class="form-select rx-med-duration-unit" name="items[${idx}][duration_unit]" aria-label="Duration unit" style="max-width: 110px;">${durUnitOptsHtml}</select>
                                </div>
                            </div>
                            <div class="rx-duration-legacy-bar d-none">
                                <div class="input-group input-group-sm">
                                    <input type="text" class="form-control rx-med-duration-legacy" maxlength="80" placeholder="Custom duration text">
                                    <button type="button" class="btn btn-outline-secondary btn-duration-use-numeric" title="Switch to numeric duration">Numeric</button>
                                </div>
                                <div class="text-muted mt-1" style="font-size: 0.7rem;">Preserved legacy duration text.</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="rx-smart-box border rounded p-2">
                            <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                <label class="form-label small fw-semibold mb-0" for="medQtyVal_${idx}">Quantity</label>
                                <span class="text-muted" style="font-size: 0.7rem;">Confirm manually (optional)</span>
                            </div>
                            <input type="hidden" class="rx-med-quantity" name="items[${idx}][quantity]" value="">
                            <div class="rx-qty-numeric-group">
                                <div class="input-group input-group-sm">
                                    <input type="number" class="form-control rx-med-qty-val" id="medQtyVal_${idx}" name="items[${idx}][quantity_value]" min="0.1" max="99999" step="any" inputmode="decimal" placeholder="Custom qty">
                                    <select class="form-select rx-med-qty-unit" name="items[${idx}][quantity_unit]" aria-label="Quantity unit" style="max-width: 118px;">${qtyUnitOptsHtml}</select>
                                    <button type="button" class="btn btn-outline-secondary btn-clear-qty d-none" title="Clear quantity" aria-label="Clear quantity">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                </div>
                                <div class="rx-quick-chips mt-2" role="group" aria-label="Quick quantity suggestions">${qtyChipsHtml}</div>
                            </div>
                            <div class="rx-qty-legacy-bar d-none">
                                <div class="input-group input-group-sm">
                                    <input type="text" class="form-control rx-med-qty-legacy" maxlength="40" placeholder="Custom quantity text">
                                    <button type="button" class="btn btn-outline-secondary btn-qty-use-numeric" title="Switch to numeric quantity">Numeric</button>
                                </div>
                                <div class="text-muted mt-1" style="font-size: 0.7rem;">Preserved legacy quantity text.</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="rx-row-library-bar mt-2 pt-2 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="form-check mb-0">
                            <input class="form-check-input rx-save-lib-check" type="checkbox" id="saveLib_${idx}" name="items[${idx}][save_to_library]" value="1">
                            <label class="form-check-label small" for="saveLib_${idx}">
                                Save to My Medicine Library
                            </label>
                        </div>
                        <span class="rx-lib-feedback small" aria-live="polite"></span>
                    </div>
                    <div class="d-flex flex-wrap gap-1">
                        <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2 btn-save-lib-now">
                            <i class="bi bi-bookmark-plus me-1"></i>Save to Library
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 btn-update-lib-tpl d-none">
                            <i class="bi bi-arrow-repeat me-1"></i>Update Saved Template
                        </button>
                    </div>
                </div>
            `;
            return div;
        };

        if (container) {
            container.querySelectorAll('.rx-item-row').forEach((row) => bindRowEvents(row));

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

        document.addEventListener('click', (e) => {
            if (!e.target.closest('.rx-med-autocomplete')) {
                closeAllAutocompletes();
            }
        });

        if (addBtn && container) {
            addBtn.addEventListener('click', () => {
                const idx = container.querySelectorAll('.rx-item-row').length;
                const newRow = createMedicineRowElement(idx);
                container.appendChild(newRow);
                bindRowEvents(newRow);
                reindexRows();
                const input = newRow.querySelector('.rx-med-name-input');
                if (input) input.focus();
            });
        }
    });
    </script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
