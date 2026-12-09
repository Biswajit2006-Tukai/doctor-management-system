<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_RECEPTIONIST, ROLE_ADMIN]);
$pdo         = get_db();

$errors       = [];
$prePatientId = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
$mode         = isset($_POST['patient_mode']) ? (string) $_POST['patient_mode'] : ($prePatientId > 0 ? 'existing' : 'existing');

if (is_post()) {
    require_valid_csrf();
    $mode       = (string) ($_POST['patient_mode'] ?? 'existing');
    $doctorId   = (int) ($_POST['doctor_id'] ?? 0);
    $visitType  = trim((string) ($_POST['visit_type'] ?? 'new_visit'));
    $status     = trim((string) ($_POST['status'] ?? 'waiting'));
    $reason     = trim((string) ($_POST['reason'] ?? ''));
    $notes      = trim((string) ($_POST['notes'] ?? ''));
    $patientId  = (int) ($_POST['patient_id'] ?? 0);

    if ($mode === 'new') {
        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName  = trim((string) ($_POST['last_name'] ?? ''));
        $phone     = trim((string) ($_POST['phone'] ?? ''));
        $gender    = (string) ($_POST['gender'] ?? 'other');
        $dob       = trim((string) ($_POST['date_of_birth'] ?? ''));
        $ageInput  = trim((string) ($_POST['age_years'] ?? ''));
        $email     = strtolower(trim((string) ($_POST['email'] ?? '')));

        if ($dob === '' && $ageInput !== '' && ctype_digit($ageInput)) {
            $ageNum = (int) $ageInput;
            if ($ageNum >= 0 && $ageNum <= 130) {
                $dob = sprintf('%04d-01-01', ((int) date('Y')) - $ageNum);
            }
        }

        if ($firstName === '' || $lastName === '') {
            $errors[] = 'First name and last name are required for new walk-in patient.';
        }
        if ($phone === '' || strlen(preg_replace('/\D+/', '', $phone) ?? '') < 6) {
            $errors[] = 'A valid phone number is required.';
        }
        if (!in_array($gender, ['male', 'female', 'other'], true)) {
            $errors[] = 'Invalid gender.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email address format is invalid.';
        }
        if ($dob !== '') {
            $dobObj = DateTimeImmutable::createFromFormat('Y-m-d', $dob);
            if (!$dobObj || $dobObj->format('Y-m-d') !== $dob || $dobObj > new DateTimeImmutable('today')) {
                $errors[] = 'Date of birth must be a valid past/current date.';
            }
        }

        if (empty($errors)) {
            if ($email !== '') {
                $dupEmail = $pdo->prepare('SELECT patient_code FROM patients WHERE LOWER(email) = ? LIMIT 1');
                $dupEmail->execute([$email]);
                if ($code = $dupEmail->fetchColumn()) {
                    $errors[] = "A patient with that email already exists ($code). Switch to Existing Patient mode.";
                }
            }

            if (empty($errors)) {
                $dupPat = $pdo->prepare(
                    'SELECT patient_code FROM patients WHERE LOWER(first_name) = ? AND LOWER(last_name) = ? AND phone = ? LIMIT 1'
                );
                $dupPat->execute([mb_strtolower($firstName), mb_strtolower($lastName), $phone]);
                if ($code = $dupPat->fetchColumn()) {
                    $errors[] = "A matching patient ($code) already exists. Please select them under Existing Patient.";
                }
            }
        }

        if (empty($errors)) {
            $patientCode = generate_patient_code($pdo);
            $insPat      = $pdo->prepare(
                'INSERT INTO patients (patient_code, first_name, last_name, date_of_birth, gender, phone, email, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insPat->execute([
                $patientCode,
                $firstName,
                $lastName,
                $dob !== '' ? $dob : null,
                $gender,
                $phone,
                $email !== '' ? $email : null,
                (int) $currentUser['id'],
            ]);
            $patientId = (int) $pdo->lastInsertId();
            log_audit((int) $currentUser['id'], 'patient_registered', 'patient', $patientId, 'Quick-registered during walk-in (' . $patientCode . ')');
        }
    }

    if (empty($errors)) {
        $res = register_walkin($pdo, [
            'patient_id'       => $patientId,
            'doctor_id'        => $doctorId,
            'visit_type'       => $visitType,
            'status'           => $status,
            'reason'           => $reason,
            'notes'            => $notes,
            'appointment_date' => date('Y-m-d'),
        ], (int) $currentUser['id']);

        if ($res['ok']) {
            set_flash(
                'success',
                sprintf('Walk-in registered (%s). Issued daily token: %s', $res['appointment_number'], $res['token_code'])
            );
            redirect('modules/queue/index.php');
        }
        $errors[] = $res['error'] ?? 'Could not register walk-in.';
    }
}

$activeDoctors = get_doctors_list($pdo, true);
$allDoctors    = get_doctors_list($pdo, false);
$patientsList  = $pdo->query('SELECT id, patient_code, first_name, last_name, phone FROM patients ORDER BY id DESC LIMIT 200')->fetchAll();

// Walk-In Token History (paginated & date-filtered, defaults to Today)
$tokenDateState = resolve_date_filter($_GET, 'today');
$tokenSearch    = trim((string) ($_GET['q'] ?? ''));
$tokenDoctor    = (int) ($_GET['doctor'] ?? 0);

$tokenWhere  = ' WHERE a.token_number IS NOT NULL';
$tokenParams = [];

if ($tokenDateState['error'] !== null) {
    $tokenWhere .= ' AND 1 = 0';
} else {
    date_filter_apply_sql('a.appointment_date', $tokenDateState, 'date', $tokenWhere, $tokenParams);
}

if ($tokenDoctor > 0) {
    $tokenWhere   .= ' AND a.doctor_id = ?';
    $tokenParams[] = $tokenDoctor;
}

if ($tokenSearch !== '') {
    $tokenWhere .= ' AND (a.token_code LIKE ? OR a.appointment_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_code LIKE ?)';
    $like        = '%' . $tokenSearch . '%';
    array_push($tokenParams, $like, $like, $like, $like, $like);
}

$tokenCountStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM appointments a
     INNER JOIN patients p ON p.id = a.patient_id
     INNER JOIN doctors d ON d.id = a.doctor_id
     INNER JOIN users u ON u.id = d.user_id" . $tokenWhere
);
$tokenCountStmt->execute($tokenParams);
$totalTokens = (int) $tokenCountStmt->fetchColumn();

$tokenPagination = paginate_params($totalTokens, 10);
$tokenQueryState = array_merge([
    'q'        => $tokenSearch,
    'doctor'   => $tokenDoctor,
    'per_page' => $tokenPagination['per_page'],
], date_filter_query_params($tokenDateState));

$tokenStmt = $pdo->prepare(
    "SELECT a.token_code, a.token_number, a.appointment_number, a.appointment_date, a.status, a.appointment_time,
            p.first_name, p.last_name, p.patient_code, u.full_name AS doctor_name
     FROM appointments a
     INNER JOIN patients p ON p.id = a.patient_id
     INNER JOIN doctors d ON d.id = a.doctor_id
     INNER JOIN users u ON u.id = d.user_id" . $tokenWhere . "
     ORDER BY a.appointment_date DESC, u.full_name ASC, a.token_number DESC
     LIMIT " . (int) $tokenPagination['per_page'] . " OFFSET " . (int) $tokenPagination['offset']
);
$tokenStmt->execute($tokenParams);
$todayWalkins = $tokenStmt->fetchAll();

$pageTitle   = 'Walk-In Registration';
$activeMenu  = 'walkin';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Reception Queue', 'href' => url('modules/queue/index.php')],
    ['label' => 'Walk-In Registration'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Walk-In Patient Registration</h2>
        <p class="text-muted small mb-0">Register walk-in patients and issue unique sequential daily tokens per doctor.</p>
    </div>
    <a href="<?= e(url('modules/queue/index.php')) ?>" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-door-open me-1"></i>View Today's Queue
    </a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card-clean p-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-walking me-2 text-primary-teal"></i>Issue Walk-In Token (<?= e(date('Y-m-d')) ?>)</h3>

            <?php if (empty($activeDoctors)): ?>
                <div class="alert alert-warning small mb-0">No active &amp; enabled doctors available to receive walk-ins.</div>
            <?php else: ?>
                <form method="post" action="<?= e(url('modules/queue/walkin.php')) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>

                    <div class="btn-group w-100 mb-3" role="group" aria-label="Patient Mode">
                        <input type="radio" class="btn-check" name="patient_mode" id="modeExisting" value="existing" <?= $mode !== 'new' ? 'checked' : '' ?>>
                        <label class="btn btn-outline-primary btn-sm" for="modeExisting">Existing Patient</label>

                        <input type="radio" class="btn-check" name="patient_mode" id="modeNew" value="new" <?= $mode === 'new' ? 'checked' : '' ?>>
                        <label class="btn btn-outline-primary btn-sm" for="modeNew">Quick-Register New Patient</label>
                    </div>

                    <div id="existingPatientFields" class="<?= $mode === 'new' ? 'd-none' : '' ?> mb-3">
                        <label for="walkin_patient_id" class="form-label small fw-semibold">Select Registered Patient *</label>
                        <select class="form-select form-select-sm" id="walkin_patient_id" name="patient_id">
                            <option value="">Choose patient...</option>
                            <?php foreach ($patientsList as $p): ?>
                                <option value="<?= e((string) $p['id']) ?>" <?= $prePatientId === (int) $p['id'] ? 'selected' : '' ?>>
                                    <?= e($p['first_name'] . ' ' . $p['last_name']) ?> (<?= e($p['patient_code']) ?> &middot; <?= e($p['phone']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="newPatientFields" class="<?= $mode === 'new' ? '' : 'd-none' ?> border rounded p-3 bg-light mb-3">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label for="first_name" class="form-label small fw-semibold">First Name *</label>
                                <input type="text" class="form-control form-control-sm" id="first_name" name="first_name" value="<?= e($_POST['first_name'] ?? '') ?>">
                            </div>
                            <div class="col-6">
                                <label for="last_name" class="form-label small fw-semibold">Last Name *</label>
                                <input type="text" class="form-control form-control-sm" id="last_name" name="last_name" value="<?= e($_POST['last_name'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-5">
                                <label for="phone" class="form-label small fw-semibold">Phone *</label>
                                <input type="text" class="form-control form-control-sm" id="phone" name="phone" value="<?= e($_POST['phone'] ?? '') ?>">
                            </div>
                            <div class="col-4">
                                <label for="date_of_birth" class="form-label small fw-semibold">DOB</label>
                                <input type="date" class="form-control form-control-sm" id="date_of_birth" name="date_of_birth" max="<?= e(date('Y-m-d')) ?>" value="<?= e($_POST['date_of_birth'] ?? '') ?>">
                            </div>
                            <div class="col-3">
                                <label for="age_years" class="form-label small fw-semibold">or Age</label>
                                <input type="number" min="0" max="130" class="form-control form-control-sm" id="age_years" name="age_years" value="<?= e($_POST['age_years'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="row g-2">
                            <div class="col-5">
                                <label for="gender" class="form-label small fw-semibold">Gender</label>
                                <select class="form-select form-select-sm" id="gender" name="gender">
                                    <option value="male">Male</option>
                                    <option value="female">Female</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                            <div class="col-7">
                                <label for="email" class="form-label small fw-semibold">Email (optional)</label>
                                <input type="email" class="form-control form-control-sm" id="email" name="email" value="<?= e($_POST['email'] ?? '') ?>">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="doctor_id" class="form-label small fw-semibold">Assign to Doctor *</label>
                        <select class="form-select form-select-sm" id="doctor_id" name="doctor_id" required>
                            <?php foreach ($activeDoctors as $d): ?>
                                <option value="<?= e((string) $d['id']) ?>" <?= ((int) ($_POST['doctor_id'] ?? 0) === (int) $d['id']) ? 'selected' : '' ?>>
                                    <?= e($d['full_name']) ?> &mdash; <?= e($d['specialization']) ?> (<?= e($d['room_number'] ?: 'No room') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="visit_type" class="form-label small fw-semibold">Visit Type</label>
                            <select class="form-select form-select-sm" id="visit_type" name="visit_type">
                                <option value="new_visit">New Visit</option>
                                <option value="follow_up">Follow-up</option>
                                <option value="emergency">Emergency</option>
                                <option value="checkup">Checkup</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label for="status" class="form-label small fw-semibold">Queue Entry Status</label>
                            <select class="form-select form-select-sm" id="status" name="status">
                                <option value="waiting">Waiting</option>
                                <option value="arrived">Arrived</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="reason" class="form-label small fw-semibold">Chief Complaint / Reason</label>
                        <input type="text" class="form-control form-control-sm" id="reason" name="reason" value="<?= e($_POST['reason'] ?? '') ?>" placeholder="Brief visit reason">
                    </div>

                    <button type="submit" class="btn btn-primary w-100 fw-semibold">
                        <i class="bi bi-ticket-perforated me-2"></i>Register Walk-In &amp; Generate Token
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Daily Tokens Issued & History -->
    <div class="col-lg-6">
        <div class="card-clean p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-ticket-detailed me-2 text-primary-teal"></i>Walk-In Token History</h3>
                <span class="badge badge-neutral"><?= e((string) $totalTokens) ?> tokens</span>
            </div>

            <form method="get" action="<?= e(url('modules/queue/walkin.php')) ?>" class="mb-3">
                <input type="hidden" name="per_page" value="<?= e((string) $tokenPagination['per_page']) ?>">
                <div class="row g-2">
                    <div class="col-sm-6">
                        <input type="text" class="form-control form-control-sm" name="q" value="<?= e($tokenSearch) ?>" placeholder="Search token, patient...">
                    </div>
                    <div class="col-sm-4">
                        <select name="doctor" class="form-select form-select-sm">
                            <option value="0">All Doctors</option>
                            <?php foreach ($allDoctors as $d): ?>
                                <option value="<?= e((string) $d['id']) ?>" <?= $tokenDoctor === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-2 d-grid">
                        <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-search"></i></button>
                    </div>
                </div>
                <?= render_date_filter_bar([
                    'state'      => $tokenDateState,
                    'clear_href' => url('modules/queue/walkin.php'),
                    'label'      => 'Token Date Range',
                ]) ?>
            </form>

            <?php if (empty($todayWalkins)): ?>
                <div class="text-center text-muted py-5 small">
                    <i class="bi bi-ticket fs-2 d-block mb-2"></i>
                    No walk-in tokens match the selected date range or filters.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Token</th>
                                <th>Date</th>
                                <th>Doctor</th>
                                <th>Patient</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($todayWalkins as $t): ?>
                                <?php $meta = appointment_status_meta($t['status']); ?>
                                <tr>
                                    <td><span class="token-pill"><?= e($t['token_code']) ?></span></td>
                                    <td class="text-muted text-nowrap"><?= e(format_date_display($t['appointment_date'])) ?></td>
                                    <td><?= e($t['doctor_name']) ?></td>
                                    <td>
                                        <div class="fw-semibold"><?= e($t['first_name'] . ' ' . $t['last_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.74rem;"><?= e($t['patient_code']) ?></div>
                                    </td>
                                    <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?= render_pagination('modules/queue/walkin.php', $tokenPagination, $tokenQueryState) ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const modeExisting = document.getElementById('modeExisting');
    const modeNew = document.getElementById('modeNew');
    const existingBox = document.getElementById('existingPatientFields');
    const newBox = document.getElementById('newPatientFields');
    const toggle = () => {
        if (modeNew && modeNew.checked) {
            existingBox?.classList.add('d-none');
            newBox?.classList.remove('d-none');
        } else {
            existingBox?.classList.remove('d-none');
            newBox?.classList.add('d-none');
        }
    };
    modeExisting?.addEventListener('change', toggle);
    modeNew?.addEventListener('change', toggle);
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
