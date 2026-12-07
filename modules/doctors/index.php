<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN]);
$pdo         = get_db();

$errors  = [];
$editId  = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$preUser = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$editRow = null;

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'toggle_availability') {
        $docId     = (int) ($_POST['doctor_id'] ?? 0);
        $available = (int) ($_POST['is_available'] ?? 0) === 1 ? 1 : 0;

        $stmt = $pdo->prepare('SELECT d.id, u.full_name FROM doctors d INNER JOIN users u ON u.id = d.user_id WHERE d.id = ? LIMIT 1');
        $stmt->execute([$docId]);
        $doc = $stmt->fetch();

        if ($doc) {
            $upd = $pdo->prepare('UPDATE doctors SET is_available = ? WHERE id = ?');
            $upd->execute([$available, $docId]);
            log_audit(
                (int) $currentUser['id'],
                'doctor_availability_toggled',
                'doctor',
                $docId,
                sprintf('%s profile %s', $doc['full_name'], $available ? 'enabled' : 'disabled')
            );
            set_flash('success', sprintf('%s profile %s.', $doc['full_name'], $available ? 'enabled' : 'disabled'));
        }
        redirect('modules/doctors/index.php');
    }

    if ($action === 'save_doctor') {
        $doctorId       = (int) ($_POST['doctor_id'] ?? 0);
        $userId         = (int) ($_POST['user_id'] ?? 0);
        $specialization = trim((string) ($_POST['specialization'] ?? ''));
        $licenseNumber  = trim((string) ($_POST['license_number'] ?? ''));
        $qualification  = trim((string) ($_POST['qualification'] ?? ''));
        $experienceYrs  = (int) ($_POST['experience_years'] ?? 0);
        $feeRaw         = trim((string) ($_POST['consultation_fee'] ?? '0'));
        $followUpRaw    = trim((string) ($_POST['follow_up_fee'] ?? ''));
        $roomNumber     = trim((string) ($_POST['room_number'] ?? ''));
        $bio            = trim((string) ($_POST['bio'] ?? ''));
        $isAvailable    = isset($_POST['is_available']) ? 1 : 0;

        if ($specialization === '') {
            $errors[] = 'Specialization is required.';
        }
        if ($licenseNumber === '') {
            $errors[] = 'Medical license number is required.';
        }
        if ($experienceYrs < 0 || $experienceYrs > 80) {
            $errors[] = 'Experience years must be between 0 and 80.';
        }
        if (!is_numeric($feeRaw) || (float) $feeRaw < 0) {
            $errors[] = 'Consultation fee must be a valid non-negative number.';
        }
        if ($followUpRaw !== '' && (!is_numeric($followUpRaw) || (float) $followUpRaw < 0)) {
            $errors[] = 'Follow-up fee must be a valid non-negative number.';
        }

        if ($doctorId === 0) {
            $uStmt = $pdo->prepare(
                "SELECT u.id, u.full_name FROM users u
                 INNER JOIN roles r ON r.id = u.role_id
                 WHERE u.id = ? AND r.slug = 'doctor' LIMIT 1"
            );
            $uStmt->execute([$userId]);
            $targetUser = $uStmt->fetch();
            if (!$targetUser) {
                $errors[] = 'Please select a valid user account with the Doctor role.';
            } else {
                $dupUser = $pdo->prepare('SELECT id FROM doctors WHERE user_id = ? LIMIT 1');
                $dupUser->execute([$userId]);
                if ($dupUser->fetchColumn()) {
                    $errors[] = 'This user already has a doctor profile.';
                }
            }
        }

        if (empty($errors)) {
            $dupLic = $pdo->prepare('SELECT id FROM doctors WHERE license_number = ? AND id != ? LIMIT 1');
            $dupLic->execute([$licenseNumber, $doctorId]);
            if ($dupLic->fetchColumn()) {
                $errors[] = 'That license number is already assigned to another doctor.';
            }
        }

        if (empty($errors)) {
            $fee         = round((float) $feeRaw, 2);
            $followUpFee = $followUpRaw !== '' ? round((float) $followUpRaw, 2) : null;

            if ($doctorId === 0) {
                $ins = $pdo->prepare(
                    'INSERT INTO doctors (user_id, specialization, license_number, qualification, experience_years, consultation_fee, follow_up_fee, room_number, bio, is_available)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $userId,
                    $specialization,
                    $licenseNumber,
                    $qualification !== '' ? $qualification : null,
                    $experienceYrs,
                    $fee,
                    $followUpFee,
                    $roomNumber !== '' ? $roomNumber : null,
                    $bio !== '' ? $bio : null,
                    $isAvailable,
                ]);
                $newId = (int) $pdo->lastInsertId();
                log_audit((int) $currentUser['id'], 'doctor_created', 'doctor', $newId, 'Created doctor profile (' . $licenseNumber . ')');
                set_flash('success', 'Doctor profile created successfully.');
            } else {
                $upd = $pdo->prepare(
                    'UPDATE doctors
                     SET specialization = ?, license_number = ?, qualification = ?, experience_years = ?,
                         consultation_fee = ?, follow_up_fee = ?, room_number = ?, bio = ?, is_available = ?
                     WHERE id = ?'
                );
                $upd->execute([
                    $specialization,
                    $licenseNumber,
                    $qualification !== '' ? $qualification : null,
                    $experienceYrs,
                    $fee,
                    $followUpFee,
                    $roomNumber !== '' ? $roomNumber : null,
                    $bio !== '' ? $bio : null,
                    $isAvailable,
                    $doctorId,
                ]);
                log_audit((int) $currentUser['id'], 'doctor_updated', 'doctor', $doctorId, 'Updated doctor profile (' . $licenseNumber . ')');
                set_flash('success', 'Doctor profile updated successfully.');
            }

            redirect('modules/doctors/index.php');
        } else {
            $editId = $doctorId;
            $editRow = [
                'id'               => $doctorId,
                'user_id'          => $userId,
                'specialization'   => $specialization,
                'license_number'   => $licenseNumber,
                'qualification'    => $qualification,
                'experience_years' => $experienceYrs,
                'consultation_fee' => $feeRaw,
                'follow_up_fee'    => $followUpRaw,
                'room_number'      => $roomNumber,
                'bio'              => $bio,
                'is_available'     => $isAvailable,
            ];
        }
    }
}

if ($editId > 0 && $editRow === null) {
    $eStmt = $pdo->prepare('SELECT d.*, u.full_name FROM doctors d INNER JOIN users u ON u.id = d.user_id WHERE d.id = ? LIMIT 1');
    $eStmt->execute([$editId]);
    $editRow = $eStmt->fetch() ?: null;
}

// Users with Doctor role who do not have a doctor profile yet
$unlinkedDoctors = $pdo->query(
    "SELECT u.id, u.full_name, u.username
     FROM users u
     INNER JOIN roles r ON r.id = u.role_id
     LEFT JOIN doctors d ON d.user_id = u.id
     WHERE r.slug = 'doctor' AND d.id IS NULL
     ORDER BY u.full_name ASC"
)->fetchAll();

// All doctor profiles with schedule counts, sorting & pagination
$search = trim((string) ($_GET['q'] ?? ''));
$sortMap = [
    'name'   => 'u.full_name',
    'fee'    => 'd.consultation_fee',
    'exp'    => 'd.experience_years',
    'status' => 'd.is_available',
];
$sort = (string) ($_GET['sort'] ?? 'name');
if (!isset($sortMap[$sort])) {
    $sort = 'name';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

$whereSql = ' WHERE 1=1';
$params   = [];
if ($search !== '') {
    $whereSql .= ' AND (u.full_name LIKE ? OR d.specialization LIKE ? OR d.license_number LIKE ? OR d.qualification LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM doctors d INNER JOIN users u ON u.id = d.user_id' . $whereSql);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$pagination = paginate_params($totalRows, 15);

$sql = "SELECT d.*, u.full_name, u.username, u.email, u.phone, u.status AS user_status,
               (SELECT COUNT(*) FROM doctor_schedules ds WHERE ds.doctor_id = d.id AND ds.is_active = 1) AS active_schedules
        FROM doctors d
        INNER JOIN users u ON u.id = d.user_id"
    . $whereSql
    . sprintf(' ORDER BY %s %s LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$doctors = $stmt->fetchAll();

$queryState = ['q' => $search, 'sort' => $sort, 'dir' => $dir];

$pageTitle   = 'Doctor Management';
$activeMenu  = 'doctors';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/admin.php')],
    ['label' => 'Doctor Profiles'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Doctor Profiles &amp; Availability</h2>
        <p class="text-muted small mb-0">Manage practitioner credentials, experience, fees, active status, and weekly schedules.</p>
    </div>
    <a href="<?= e(url('modules/doctors/schedules.php')) ?>" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-calendar-week me-1"></i>Weekly Schedules
    </a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <!-- Doctor Profile Form -->
    <div class="col-lg-4">
        <div class="card-clean p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0">
                    <i class="bi bi-heart-pulse me-2 text-primary-teal"></i>
                    <?= $editRow ? 'Edit Doctor Profile' : 'Create Doctor Profile' ?>
                </h3>
                <?php if ($editRow): ?>
                    <a href="<?= e(url('modules/doctors/index.php')) ?>" class="btn btn-link btn-sm p-0">Cancel</a>
                <?php endif; ?>
            </div>

            <?php if (!$editRow && empty($unlinkedDoctors)): ?>
                <div class="alert alert-info small mb-0">
                    All existing Doctor accounts already have profiles. To add a new doctor, first create a staff account with the
                    <strong>Doctor</strong> role in <a href="<?= e(url('modules/staff/index.php')) ?>">Staff &amp; Roles</a>.
                </div>
            <?php else: ?>
                <form method="post" action="<?= e(url('modules/doctors/index.php')) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_doctor">
                    <input type="hidden" name="doctor_id" value="<?= e((string) ($editRow['id'] ?? 0)) ?>">

                    <?php if ($editRow): ?>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Practitioner</label>
                            <input type="text" class="form-control form-control-sm bg-light" value="<?= e($editRow['full_name'] ?? '') ?>" readonly>
                            <input type="hidden" name="user_id" value="<?= e((string) ($editRow['user_id'] ?? 0)) ?>">
                        </div>
                    <?php else: ?>
                        <div class="mb-3">
                            <label for="user_id" class="form-label small fw-semibold">Doctor Staff Account *</label>
                            <select class="form-select form-select-sm" id="user_id" name="user_id" required>
                                <option value="">Select Doctor User...</option>
                                <?php foreach ($unlinkedDoctors as $ud): ?>
                                    <option value="<?= e((string) $ud['id']) ?>" <?= ($preUser === (int) $ud['id']) ? 'selected' : '' ?>>
                                        <?= e($ud['full_name']) ?> (@<?= e($ud['username']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="specialization" class="form-label small fw-semibold">Specialization *</label>
                        <input type="text" class="form-control form-control-sm" id="specialization" name="specialization" value="<?= e($editRow['specialization'] ?? '') ?>" placeholder="e.g. Cardiology, Internal Medicine" required>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="license_number" class="form-label small fw-semibold">License Number *</label>
                            <input type="text" class="form-control form-control-sm" id="license_number" name="license_number" value="<?= e($editRow['license_number'] ?? '') ?>" required>
                        </div>
                        <div class="col-6">
                            <label for="qualification" class="form-label small fw-semibold">Qualification</label>
                            <input type="text" class="form-control form-control-sm" id="qualification" name="qualification" value="<?= e($editRow['qualification'] ?? '') ?>" placeholder="MBBS, MD">
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="experience_years" class="form-label small fw-semibold">Exp (Yrs)</label>
                            <input type="number" min="0" max="80" class="form-control form-control-sm" id="experience_years" name="experience_years" value="<?= e((string) ($editRow['experience_years'] ?? 0)) ?>">
                        </div>
                        <div class="col-6">
                            <label for="room_number" class="form-label small fw-semibold">Room</label>
                            <input type="text" class="form-control form-control-sm" id="room_number" name="room_number" value="<?= e($editRow['room_number'] ?? '') ?>" placeholder="Suite 101">
                        </div>
                        <div class="col-6">
                            <label for="consultation_fee" class="form-label small fw-semibold">Consult Fee (<?= e(APP_CURRENCY_SYMBOL) ?>)</label>
                            <input type="number" min="0" step="0.01" class="form-control form-control-sm" id="consultation_fee" name="consultation_fee" value="<?= e((string) ($editRow['consultation_fee'] ?? '0.00')) ?>">
                        </div>
                        <div class="col-6">
                            <label for="follow_up_fee" class="form-label small fw-semibold">Follow-up Fee (<?= e(APP_CURRENCY_SYMBOL) ?>)</label>
                            <input type="number" min="0" step="0.01" class="form-control form-control-sm" id="follow_up_fee" name="follow_up_fee" value="<?= e((string) ($editRow['follow_up_fee'] ?? '')) ?>" placeholder="Optional">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="bio" class="form-label small fw-semibold">Bio / Clinical Summary</label>
                        <textarea class="form-control form-control-sm" id="bio" name="bio" rows="2"><?= e($editRow['bio'] ?? '') ?></textarea>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="is_available" name="is_available" <?= (!isset($editRow['is_available']) || (int) $editRow['is_available'] === 1) ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="is_available">Profile Enabled (Available for bookings &amp; walk-ins)</label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">
                        <i class="bi bi-check2-circle me-1"></i><?= $editRow ? 'Update Profile' : 'Save Doctor Profile' ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Doctors Table -->
    <div class="col-lg-8">
        <div class="card-clean p-4">
            <form method="get" action="<?= e(url('modules/doctors/index.php')) ?>" class="row g-2 mb-3">
                <div class="col-md-9">
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search by doctor name, specialization, qualification, or license...">
                </div>
                <div class="col-md-3 d-grid">
                    <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-search me-1"></i>Search</button>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle small mb-0">
                    <thead class="table-light">
                        <tr>
                            <th><?= sort_link('modules/doctors/index.php', 'name', 'Doctor', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/doctors/index.php', 'exp', 'Credentials & Exp', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/doctors/index.php', 'fee', 'Fee & Room', $sort, $dir, $queryState) ?></th>
                            <th>Schedule</th>
                            <th><?= sort_link('modules/doctors/index.php', 'status', 'Status', $sort, $dir, $queryState) ?></th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($doctors)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No doctor profiles found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($doctors as $doc): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= e($doc['full_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.78rem;"><?= e($doc['specialization']) ?></div>
                                    </td>
                                    <td>
                                        <div><?= e($doc['qualification'] ?: '-') ?> &middot; <?= e((string) $doc['experience_years']) ?> yrs</div>
                                        <div class="text-muted" style="font-size: 0.78rem;"><code><?= e($doc['license_number']) ?></code></div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?= e(format_money($doc['consultation_fee'])) ?></div>
                                        <div class="text-muted" style="font-size: 0.78rem;">
                                            <?= $doc['follow_up_fee'] !== null ? 'F/U ' . e(format_money($doc['follow_up_fee'])) . ' &middot; ' : '' ?>
                                            <?= e($doc['room_number'] ?: 'No room') ?>
                                        </div>
                                    </td>
                                    <td>
                                        <a href="<?= e(url('modules/doctors/schedules.php?doctor_id=' . (int) $doc['id'])) ?>" class="badge badge-appointment text-decoration-none">
                                            <?= e((string) $doc['active_schedules']) ?> shifts
                                        </a>
                                    </td>
                                    <td>
                                        <?php if ((int) $doc['is_available'] === 1 && $doc['user_status'] === 'active'): ?>
                                            <span class="badge badge-status-active">Enabled</span>
                                        <?php elseif ($doc['user_status'] !== 'active'): ?>
                                            <span class="badge badge-status-suspended">User <?= e($doc['user_status']) ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-status-inactive">Disabled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <?php
                                        $docId     = (int) $doc['id'];
                                        $isEnabled = ((int) $doc['is_available'] === 1);
                                        echo render_table_actions_dropdown([
                                            'id'              => 'doctorActionsBtn' . $docId,
                                            'aria_label'      => 'View all actions for ' . $doc['full_name'],
                                            'header_title'    => $doc['full_name'],
                                            'header_subtitle' => $doc['specialization'],
                                            'items'           => [
                                                [
                                                    'type'       => 'link',
                                                    'label'      => 'Weekly Schedule',
                                                    'href'       => url('modules/doctors/schedules.php?doctor_id=' . $docId),
                                                    'icon'       => 'bi-calendar-week',
                                                    'icon_class' => 'text-info',
                                                ],
                                                [
                                                    'type'       => 'link',
                                                    'label'      => 'Edit Profile',
                                                    'href'       => url('modules/doctors/index.php?edit=' . $docId),
                                                    'icon'       => 'bi-pencil-square',
                                                    'icon_class' => 'text-primary',
                                                ],
                                                ['type' => 'divider'],
                                                [
                                                    'type'            => 'post',
                                                    'label'           => $isEnabled ? 'Disable Profile' : 'Enable Profile',
                                                    'action_url'      => url('modules/doctors/index.php'),
                                                    'icon'            => $isEnabled ? 'bi-pause-circle' : 'bi-play-circle',
                                                    'icon_class'      => $isEnabled ? 'text-warning' : 'text-success',
                                                    'fields'          => [
                                                        'action'       => 'toggle_availability',
                                                        'doctor_id'    => (string) $docId,
                                                        'is_available' => $isEnabled ? '0' : '1',
                                                    ],
                                                    'confirm'         => $isEnabled
                                                        ? "Disable {$doc['full_name']}'s profile? New bookings and walk-ins will be blocked."
                                                        : "Enable {$doc['full_name']}'s profile for bookings and walk-ins?",
                                                    'confirm_variant' => $isEnabled ? 'warning' : 'success',
                                                ],
                                            ],
                                        ]);
                                        ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_pagination('modules/doctors/index.php', $pagination, $queryState) ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
