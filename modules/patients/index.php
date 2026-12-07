<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_DOCTOR]);
$pdo         = get_db();

$canManage    = in_array($currentUser['role_slug'], [ROLE_ADMIN, ROLE_RECEPTIONIST], true);
$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$ownDoctorId  = 0;
if ($isDoctorUser) {
    $docOwnRow   = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
    $ownDoctorId = $docOwnRow ? (int) $docOwnRow['id'] : 0;
}
$errors    = [];
$editId    = ($canManage && isset($_GET['edit'])) ? (int) $_GET['edit'] : 0;
$editRow   = null;

if (is_post()) {
    require_valid_csrf();
    if (!$canManage) {
        log_audit((int) $currentUser['id'], 'access_denied', 'patient_write', null, 'Doctor attempted patient write');
        redirect('unauthorized.php');
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save_patient') {
        $patientId    = (int) ($_POST['patient_id'] ?? 0);
        $firstName    = trim((string) ($_POST['first_name'] ?? ''));
        $lastName     = trim((string) ($_POST['last_name'] ?? ''));
        $dob          = trim((string) ($_POST['date_of_birth'] ?? ''));
        $ageInput     = trim((string) ($_POST['age_years'] ?? ''));
        $gender       = (string) ($_POST['gender'] ?? 'other');
        $bloodGroup   = trim((string) ($_POST['blood_group'] ?? ''));
        $phone        = trim((string) ($_POST['phone'] ?? ''));
        $email        = strtolower(trim((string) ($_POST['email'] ?? '')));
        $address      = trim((string) ($_POST['address'] ?? ''));
        $emergName    = trim((string) ($_POST['emergency_contact_name'] ?? ''));
        $emergPhone   = trim((string) ($_POST['emergency_contact_phone'] ?? ''));
        $allergies    = trim((string) ($_POST['allergies'] ?? ''));
        $medHistory   = trim((string) ($_POST['medical_history_notes'] ?? ''));

        // If DOB omitted but age in years given, compute approximate DOB (Jan 1 of birth year)
        if ($dob === '' && $ageInput !== '' && ctype_digit($ageInput)) {
            $ageNum = (int) $ageInput;
            if ($ageNum >= 0 && $ageNum <= 130) {
                $dob = sprintf('%04d-01-01', ((int) date('Y')) - $ageNum);
            }
        }

        if ($firstName === '' || $lastName === '') {
            $errors[] = 'First name and last name are required.';
        }
        if ($phone === '' || strlen(preg_replace('/\D+/', '', $phone) ?? '') < 6) {
            $errors[] = 'A valid phone number (at least 6 digits) is required.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email address format is invalid.';
        }
        if (!in_array($gender, ['male', 'female', 'other'], true)) {
            $errors[] = 'Invalid gender selected.';
        }
        if ($dob !== '') {
            $dobObj = DateTimeImmutable::createFromFormat('Y-m-d', $dob);
            if (!$dobObj || $dobObj->format('Y-m-d') !== $dob || $dobObj > new DateTimeImmutable('today')) {
                $errors[] = 'Date of birth must be a valid past/current date.';
            }
        }

        // Duplicate patient prevention
        if (empty($errors)) {
            if ($email !== '') {
                $dupEmail = $pdo->prepare('SELECT patient_code, first_name, last_name FROM patients WHERE LOWER(email) = ? AND id != ? LIMIT 1');
                $dupEmail->execute([$email, $patientId]);
                if ($match = $dupEmail->fetch()) {
                    $errors[] = sprintf(
                        'Duplicate prevented: email "%s" is already registered to %s %s (%s).',
                        $email,
                        $match['first_name'],
                        $match['last_name'],
                        $match['patient_code']
                    );
                }
            }

            if (empty($errors)) {
                $dupNamePhone = $pdo->prepare(
                    'SELECT patient_code, first_name, last_name FROM patients
                     WHERE LOWER(first_name) = ? AND LOWER(last_name) = ? AND phone = ? AND id != ?
                     LIMIT 1'
                );
                $dupNamePhone->execute([mb_strtolower($firstName), mb_strtolower($lastName), $phone, $patientId]);
                if ($match = $dupNamePhone->fetch()) {
                    $errors[] = sprintf(
                        'Duplicate prevented: %s %s with phone %s already exists (%s).',
                        $match['first_name'],
                        $match['last_name'],
                        $phone,
                        $match['patient_code']
                    );
                }
            }
        }

        if (empty($errors)) {
            if ($patientId === 0) {
                $patientCode = generate_patient_code($pdo);
                $ins = $pdo->prepare(
                    'INSERT INTO patients
                     (patient_code, first_name, last_name, date_of_birth, gender, blood_group, phone, email, address, emergency_contact_name, emergency_contact_phone, allergies, medical_history_notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $patientCode,
                    $firstName,
                    $lastName,
                    $dob !== '' ? $dob : null,
                    $gender,
                    $bloodGroup !== '' ? $bloodGroup : null,
                    $phone,
                    $email !== '' ? $email : null,
                    $address !== '' ? $address : null,
                    $emergName !== '' ? $emergName : null,
                    $emergPhone !== '' ? $emergPhone : null,
                    $allergies !== '' ? $allergies : null,
                    $medHistory !== '' ? $medHistory : null,
                    (int) $currentUser['id'],
                ]);
                $newId = (int) $pdo->lastInsertId();
                log_audit((int) $currentUser['id'], 'patient_registered', 'patient', $newId, sprintf('Registered %s %s (%s)', $firstName, $lastName, $patientCode));
                set_flash('success', sprintf('Patient %s %s registered with ID %s.', $firstName, $lastName, $patientCode));
            } else {
                $upd = $pdo->prepare(
                    'UPDATE patients
                     SET first_name = ?, last_name = ?, date_of_birth = ?, gender = ?, blood_group = ?,
                         phone = ?, email = ?, address = ?, emergency_contact_name = ?, emergency_contact_phone = ?,
                         allergies = ?, medical_history_notes = ?
                     WHERE id = ?'
                );
                $upd->execute([
                    $firstName,
                    $lastName,
                    $dob !== '' ? $dob : null,
                    $gender,
                    $bloodGroup !== '' ? $bloodGroup : null,
                    $phone,
                    $email !== '' ? $email : null,
                    $address !== '' ? $address : null,
                    $emergName !== '' ? $emergName : null,
                    $emergPhone !== '' ? $emergPhone : null,
                    $allergies !== '' ? $allergies : null,
                    $medHistory !== '' ? $medHistory : null,
                    $patientId,
                ]);
                log_audit((int) $currentUser['id'], 'patient_updated', 'patient', $patientId, sprintf('Updated patient #%d (%s %s)', $patientId, $firstName, $lastName));
                set_flash('success', sprintf('Patient %s %s updated.', $firstName, $lastName));
            }
            redirect('modules/patients/index.php');
        } else {
            $editId = $patientId;
            $editRow = [
                'id'                      => $patientId,
                'first_name'              => $firstName,
                'last_name'               => $lastName,
                'date_of_birth'           => $dob,
                'gender'                  => $gender,
                'blood_group'             => $bloodGroup,
                'phone'                   => $phone,
                'email'                   => $email,
                'address'                 => $address,
                'emergency_contact_name'  => $emergName,
                'emergency_contact_phone' => $emergPhone,
                'allergies'               => $allergies,
                'medical_history_notes'   => $medHistory,
            ];
        }
    }
}

if ($editId > 0 && $editRow === null) {
    $eStmt = $pdo->prepare('SELECT * FROM patients WHERE id = ? LIMIT 1');
    $eStmt->execute([$editId]);
    $editRow = $eStmt->fetch() ?: null;
}

// Search, Filter, Sorting & Pagination
$search       = trim((string) ($_GET['q'] ?? ''));
$filterGender = trim((string) ($_GET['gender'] ?? ''));

$sortMap = [
    'code'   => 'p.patient_code',
    'name'   => 'p.last_name',
    'dob'    => 'p.date_of_birth',
    'visits' => 'visit_count',
    'id'     => 'p.id',
];
$sort = (string) ($_GET['sort'] ?? 'id');
if (!isset($sortMap[$sort])) {
    $sort = 'id';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($isDoctorUser) {
    $whereSql .= ' AND (
        EXISTS (SELECT 1 FROM appointments a_own WHERE a_own.patient_id = p.id AND a_own.doctor_id = ?)
        OR EXISTS (SELECT 1 FROM consultations c_own WHERE c_own.patient_id = p.id AND c_own.doctor_id = ?)
        OR EXISTS (SELECT 1 FROM prescriptions rx_own WHERE rx_own.patient_id = p.id AND rx_own.doctor_id = ?)
    )';
    array_push($params, $ownDoctorId, $ownDoctorId, $ownDoctorId);
}

if ($search !== '') {
    $whereSql .= ' AND (p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR p.phone LIKE ? OR p.email LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if (in_array($filterGender, ['male', 'female', 'other'], true)) {
    $whereSql .= ' AND p.gender = ?';
    $params[] = $filterGender;
}

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM patients p' . $whereSql);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$pagination = paginate_params($totalRows, 15);

$visitSubquery = $isDoctorUser
    ? '(SELECT COUNT(*) FROM appointments a WHERE a.patient_id = p.id AND a.doctor_id = ' . (int) $ownDoctorId . ')'
    : '(SELECT COUNT(*) FROM appointments a WHERE a.patient_id = p.id)';

$sql = 'SELECT p.*, ' . $visitSubquery . ' AS visit_count
        FROM patients p'
    . $whereSql
    . sprintf(' ORDER BY %s %s LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$patients = $stmt->fetchAll();

$consultationContextMap = [];
if ($isDoctorUser && $ownDoctorId > 0 && !empty($patients)) {
    $consultationContextMap = resolve_doctor_patient_consultation_map(
        $pdo,
        $ownDoctorId,
        array_column($patients, 'id')
    );
}

$queryState = ['q' => $search, 'gender' => $filterGender, 'sort' => $sort, 'dir' => $dir];

$pageTitle   = 'Patient Management';
$activeMenu  = 'patients';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Patient Directory'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Patient Directory</h2>
        <p class="text-muted small mb-0">
            <?= $canManage ? 'Register, search, update, and inspect patient records and visit history.' : 'Search and inspect patient records and clinical history.' ?>
        </p>
    </div>
    <?php if ($canManage): ?>
        <div class="d-flex gap-2">
            <a href="<?= e(url('modules/queue/walkin.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-person-walking me-1"></i>Walk-In Registration
            </a>
            <a href="<?= e(url('modules/appointments/index.php')) ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-calendar-plus me-1"></i>Book Appointment
            </a>
        </div>
    <?php endif; ?>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <?php if ($canManage): ?>
        <div class="col-lg-4">
            <div class="card-clean p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold mb-0">
                        <i class="bi <?= $editRow ? 'bi-pencil-square' : 'bi-person-plus' ?> me-2 text-primary-teal"></i>
                        <?= $editRow ? 'Edit Patient (' . e($editRow['patient_code'] ?? '') . ')' : 'Register New Patient' ?>
                    </h3>
                    <?php if ($editRow): ?>
                        <a href="<?= e(url('modules/patients/index.php')) ?>" class="btn btn-link btn-sm p-0">Cancel</a>
                    <?php endif; ?>
                </div>

                <form method="post" action="<?= e(url('modules/patients/index.php')) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_patient">
                    <input type="hidden" name="patient_id" value="<?= e((string) ($editRow['id'] ?? 0)) ?>">

                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label for="first_name" class="form-label small fw-semibold">First Name *</label>
                            <input type="text" class="form-control form-control-sm" id="first_name" name="first_name" value="<?= e($editRow['first_name'] ?? '') ?>" required>
                        </div>
                        <div class="col-6">
                            <label for="last_name" class="form-label small fw-semibold">Last Name *</label>
                            <input type="text" class="form-control form-control-sm" id="last_name" name="last_name" value="<?= e($editRow['last_name'] ?? '') ?>" required>
                        </div>
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label for="date_of_birth" class="form-label small fw-semibold">Date of Birth</label>
                            <input type="date" class="form-control form-control-sm" id="date_of_birth" name="date_of_birth" max="<?= e(date('Y-m-d')) ?>" value="<?= e($editRow['date_of_birth'] ?? '') ?>">
                        </div>
                        <div class="col-3">
                            <label for="age_years" class="form-label small fw-semibold">or Age</label>
                            <input type="number" min="0" max="130" class="form-control form-control-sm" id="age_years" name="age_years" placeholder="Yrs">
                        </div>
                        <div class="col-3">
                            <label for="gender" class="form-label small fw-semibold">Gender *</label>
                            <select class="form-select form-select-sm" id="gender" name="gender" required>
                                <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $gVal => $gLbl): ?>
                                    <option value="<?= e($gVal) ?>" <?= (($editRow['gender'] ?? 'male') === $gVal) ? 'selected' : '' ?>><?= e($gLbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label for="phone" class="form-label small fw-semibold">Phone *</label>
                            <input type="text" class="form-control form-control-sm" id="phone" name="phone" value="<?= e($editRow['phone'] ?? '') ?>" required>
                        </div>
                        <div class="col-6">
                            <label for="blood_group" class="form-label small fw-semibold">Blood Group</label>
                            <select class="form-select form-select-sm" id="blood_group" name="blood_group">
                                <option value="">Unknown</option>
                                <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bg): ?>
                                    <option value="<?= e($bg) ?>" <?= (($editRow['blood_group'] ?? '') === $bg) ? 'selected' : '' ?>><?= e($bg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label for="email" class="form-label small fw-semibold">Email</label>
                        <input type="email" class="form-control form-control-sm" id="email" name="email" value="<?= e($editRow['email'] ?? '') ?>">
                    </div>

                    <div class="mb-2">
                        <label for="address" class="form-label small fw-semibold">Address</label>
                        <input type="text" class="form-control form-control-sm" id="address" name="address" value="<?= e($editRow['address'] ?? '') ?>">
                    </div>

                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label for="emergency_contact_name" class="form-label small fw-semibold">Emergency Contact</label>
                            <input type="text" class="form-control form-control-sm" id="emergency_contact_name" name="emergency_contact_name" value="<?= e($editRow['emergency_contact_name'] ?? '') ?>">
                        </div>
                        <div class="col-6">
                            <label for="emergency_contact_phone" class="form-label small fw-semibold">Emergency Phone</label>
                            <input type="text" class="form-control form-control-sm" id="emergency_contact_phone" name="emergency_contact_phone" value="<?= e($editRow['emergency_contact_phone'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label for="allergies" class="form-label small fw-semibold">Known Allergies</label>
                        <input type="text" class="form-control form-control-sm" id="allergies" name="allergies" value="<?= e($editRow['allergies'] ?? '') ?>" placeholder="e.g. Penicillin">
                    </div>

                    <div class="mb-3">
                        <label for="medical_history_notes" class="form-label small fw-semibold">Medical History Notes</label>
                        <textarea class="form-control form-control-sm" id="medical_history_notes" name="medical_history_notes" rows="2"><?= e($editRow['medical_history_notes'] ?? '') ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i><?= $editRow ? 'Save Patient Changes' : 'Register Patient' ?>
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <div class="<?= $canManage ? 'col-lg-8' : 'col-12' ?>">
        <div class="card-clean p-4">
            <form method="get" action="<?= e(url('modules/patients/index.php')) ?>" class="row g-2 mb-3">
                <div class="col-md-6">
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search by Patient ID, name, phone, or email...">
                </div>
                <div class="col-md-3">
                    <select class="form-select form-select-sm" name="gender">
                        <option value="">All Genders</option>
                        <option value="male" <?= $filterGender === 'male' ? 'selected' : '' ?>>Male</option>
                        <option value="female" <?= $filterGender === 'female' ? 'selected' : '' ?>>Female</option>
                        <option value="other" <?= $filterGender === 'other' ? 'selected' : '' ?>>Other</option>
                    </select>
                </div>
                <div class="col-md-3 d-grid">
                    <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-search me-1"></i>Search</button>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle small mb-0">
                    <thead class="table-light">
                        <tr>
                            <th><?= sort_link('modules/patients/index.php', 'code', 'Patient ID', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/patients/index.php', 'name', 'Patient Name', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/patients/index.php', 'dob', 'Age / Gender', $sort, $dir, $queryState) ?></th>
                            <th>Contact</th>
                            <th><?= sort_link('modules/patients/index.php', 'visits', 'Visits', $sort, $dir, $queryState) ?></th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($patients)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No patients registered or matched your search.</td></tr>
                        <?php else: ?>
                            <?php foreach ($patients as $p): ?>
                                <?php
                                $pid         = (int) $p['id'];
                                $age         = calculate_age($p['date_of_birth']);
                                $consultCtx  = $consultationContextMap[$pid] ?? [
                                    'consultation_id' => null,
                                    'appointment_id'  => null,
                                    'href'            => 'modules/consultations/form.php?patient_id=' . $pid,
                                ];
                                $hasDraftCon = $consultCtx['consultation_id'] !== null;
                                $hasOpenAppt = $consultCtx['appointment_id'] !== null;
                                $dropdownId  = 'patientActionsBtn' . $pid;
                                ?>
                                <tr>
                                    <td><span class="badge badge-neutral font-monospace"><?= e($p['patient_code']) ?></span></td>
                                    <td>
                                        <div class="fw-semibold"><?= e($p['first_name'] . ' ' . $p['last_name']) ?></div>
                                        <?php if (!empty($p['allergies'])): ?>
                                            <div class="text-danger" style="font-size: 0.74rem;"><i class="bi bi-exclamation-circle me-1"></i>Allergy: <?= e($p['allergies']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><?= $age !== null ? e((string) $age . ' yrs') : '-' ?> &middot; <?= e(ucfirst($p['gender'])) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($p['date_of_birth'] ?: 'DOB not set') ?></div>
                                    </td>
                                    <td>
                                        <div><?= e($p['phone']) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($p['email'] ?: '-') ?></div>
                                    </td>
                                    <td><span class="badge badge-neutral"><?= e((string) $p['visit_count']) ?></span></td>
                                    <td class="text-end text-nowrap">
                                        <div class="dropdown d-inline-block patient-actions-dropdown">
                                            <button
                                                type="button"
                                                class="btn btn-outline-primary btn-sm dropdown-toggle patient-actions-toggle"
                                                id="<?= e($dropdownId) ?>"
                                                data-bs-toggle="dropdown"
                                                data-bs-popper-config='{"strategy":"fixed"}'
                                                aria-expanded="false"
                                                aria-label="View all actions for <?= e($p['first_name'] . ' ' . $p['last_name']) ?>"
                                            >
                                                <i class="bi bi-grid me-1" aria-hidden="true"></i>View All
                                            </button>
                                            <ul class="dropdown-menu dropdown-menu-end patient-actions-menu shadow-sm" aria-labelledby="<?= e($dropdownId) ?>">
                                                <li class="dropdown-header patient-actions-header">
                                                    <span class="fw-semibold d-block text-truncate"><?= e($p['first_name'] . ' ' . $p['last_name']) ?></span>
                                                    <span class="font-monospace opacity-75" style="font-size: 0.7rem;"><?= e($p['patient_code']) ?></span>
                                                </li>
                                                <li><hr class="dropdown-divider my-1"></li>
                                                <li>
                                                    <a class="dropdown-item patient-action-item" href="<?= e(url('modules/patients/view.php?id=' . $pid)) ?>">
                                                        <i class="bi bi-person-vcard text-info" aria-hidden="true"></i>
                                                        <span>View Patient Profile</span>
                                                    </a>
                                                </li>
                                                <li>
                                                    <a class="dropdown-item patient-action-item" href="<?= e(url('modules/patients/view.php?id=' . $pid . '#visit-history')) ?>">
                                                        <i class="bi bi-clock-history text-secondary" aria-hidden="true"></i>
                                                        <span>Patient History</span>
                                                    </a>
                                                </li>
                                                <?php if ($isDoctorUser && $ownDoctorId > 0): ?>
                                                    <li><hr class="dropdown-divider my-1"></li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url($consultCtx['href'])) ?>">
                                                            <i class="bi bi-clipboard2-pulse text-primary" aria-hidden="true"></i>
                                                            <span>Start Consultation</span>
                                                            <?php if ($hasDraftCon): ?>
                                                                <span class="badge bg-teal-soft ms-auto" style="font-size: 0.65rem;">In Progress</span>
                                                            <?php elseif ($hasOpenAppt): ?>
                                                                <span class="badge badge-status-arrived ms-auto" style="font-size: 0.65rem;">Active Visit</span>
                                                            <?php endif; ?>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url('modules/consultations/index.php?patient_id=' . $pid)) ?>">
                                                            <i class="bi bi-journal-medical text-primary" aria-hidden="true"></i>
                                                            <span>Consultation History</span>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url('modules/prescriptions/create.php?patient_id=' . $pid)) ?>">
                                                            <i class="bi bi-capsule text-success" aria-hidden="true"></i>
                                                            <span>Write Prescription</span>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url('modules/prescriptions/index.php?patient_id=' . $pid)) ?>">
                                                            <i class="bi bi-file-earmark-medical text-success" aria-hidden="true"></i>
                                                            <span>View Prescriptions</span>
                                                        </a>
                                                    </li>
                                                <?php endif; ?>
                                                <?php if ($canManage): ?>
                                                    <li><hr class="dropdown-divider my-1"></li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url('modules/patients/index.php?edit=' . $pid)) ?>">
                                                            <i class="bi bi-pencil-square text-primary" aria-hidden="true"></i>
                                                            <span>Edit Patient</span>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url('modules/appointments/index.php?patient_id=' . $pid)) ?>">
                                                            <i class="bi bi-calendar-plus text-success" aria-hidden="true"></i>
                                                            <span>Book Appointment</span>
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item patient-action-item" href="<?= e(url('modules/billing/create.php?patient_id=' . $pid)) ?>">
                                                            <i class="bi bi-receipt text-warning" aria-hidden="true"></i>
                                                            <span>Create Invoice</span>
                                                        </a>
                                                    </li>
                                                    <?php if ($currentUser['role_slug'] === ROLE_ADMIN): ?>
                                                        <li><hr class="dropdown-divider my-1"></li>
                                                        <li>
                                                            <a class="dropdown-item patient-action-item" href="<?= e(url('modules/consultations/index.php?patient_id=' . $pid)) ?>">
                                                                <i class="bi bi-journal-medical text-info" aria-hidden="true"></i>
                                                                <span>Consultation History</span>
                                                            </a>
                                                        </li>
                                                        <li>
                                                            <a class="dropdown-item patient-action-item" href="<?= e(url('modules/prescriptions/index.php?patient_id=' . $pid)) ?>">
                                                                <i class="bi bi-capsule text-success" aria-hidden="true"></i>
                                                                <span>View Prescriptions</span>
                                                            </a>
                                                        </li>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_pagination('modules/patients/index.php', $pagination, $queryState) ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
