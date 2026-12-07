<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_DOCTOR]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$doctors      = get_doctors_list($pdo, false);

$selectedDoctorId = 0;
if ($isDoctorUser) {
    $ownStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = ? LIMIT 1');
    $ownStmt->execute([(int) $currentUser['id']]);
    $selectedDoctorId = (int) $ownStmt->fetchColumn();
} else {
    $selectedDoctorId = isset($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : (int) ($doctors[0]['id'] ?? 0);
}

$selectedDoctor = null;
foreach ($doctors as $d) {
    if ((int) $d['id'] === $selectedDoctorId) {
        $selectedDoctor = $d;
        break;
    }
}

$errors = [];

if (is_post()) {
    require_valid_csrf();
    $action   = (string) ($_POST['action'] ?? '');
    $postDocId = $isDoctorUser ? $selectedDoctorId : (int) ($_POST['doctor_id'] ?? 0);

    if ($postDocId <= 0) {
        $errors[] = 'No valid doctor profile selected.';
    } elseif ($action === 'add_schedule') {
        $dayOfWeek    = (int) ($_POST['day_of_week'] ?? -1);
        $startTimeRaw = trim((string) ($_POST['start_time'] ?? ''));
        $endTimeRaw   = trim((string) ($_POST['end_time'] ?? ''));
        $slotDuration = (int) ($_POST['slot_duration_minutes'] ?? 20);
        $isActive     = isset($_POST['is_active']) ? 1 : 0;

        $startTime = strlen($startTimeRaw) === 5 ? $startTimeRaw . ':00' : $startTimeRaw;
        $endTime   = strlen($endTimeRaw) === 5 ? $endTimeRaw . ':00' : $endTimeRaw;

        if ($dayOfWeek < 0 || $dayOfWeek > 6) {
            $errors[] = 'Invalid day of week.';
        }
        if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $startTime) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $endTime)) {
            $errors[] = 'Valid start and end times are required.';
        } elseif ($startTime >= $endTime) {
            $errors[] = 'End time must be later than start time.';
        }
        if ($slotDuration < 5 || $slotDuration > 120) {
            $errors[] = 'Slot duration must be between 5 and 120 minutes.';
        }

        // Prevent overlapping schedule windows on the same day
        if (empty($errors)) {
            $overlap = $pdo->prepare(
                'SELECT id FROM doctor_schedules
                 WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1
                   AND start_time < ? AND end_time > ?
                 LIMIT 1'
            );
            $overlap->execute([$postDocId, $dayOfWeek, $endTime, $startTime]);
            if ($isActive === 1 && $overlap->fetchColumn()) {
                $errors[] = 'This time window overlaps with an existing active schedule on ' . weekday_name($dayOfWeek) . '.';
            }
        }

        if (empty($errors)) {
            $ins = $pdo->prepare(
                'INSERT INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, slot_duration_minutes, is_active)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$postDocId, $dayOfWeek, $startTime, $endTime, $slotDuration, $isActive]);
            log_audit(
                (int) $currentUser['id'],
                'doctor_schedule_added',
                'doctor_schedule',
                (int) $pdo->lastInsertId(),
                sprintf('Added %s %s-%s (%d min) for doctor #%d', weekday_name($dayOfWeek), $startTime, $endTime, $slotDuration, $postDocId)
            );
            set_flash('success', 'Schedule window added for ' . weekday_name($dayOfWeek) . '.');
            redirect('modules/doctors/schedules.php?doctor_id=' . $postDocId);
        }
    } elseif ($action === 'toggle_schedule') {
        $schedId = (int) ($_POST['schedule_id'] ?? 0);
        $newVal  = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;

        if ($newVal === 1) {
            $curStmt = $pdo->prepare('SELECT day_of_week, start_time, end_time FROM doctor_schedules WHERE id = ? AND doctor_id = ? LIMIT 1');
            $curStmt->execute([$schedId, $postDocId]);
            $curRow = $curStmt->fetch();
            if ($curRow) {
                $overlap = $pdo->prepare(
                    'SELECT id FROM doctor_schedules
                     WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1 AND id != ?
                       AND start_time < ? AND end_time > ?
                     LIMIT 1'
                );
                $overlap->execute([$postDocId, (int) $curRow['day_of_week'], $schedId, $curRow['end_time'], $curRow['start_time']]);
                if ($overlap->fetchColumn()) {
                    set_flash('danger', 'Cannot activate: this window overlaps an existing active schedule on ' . weekday_name((int) $curRow['day_of_week']) . '.');
                    redirect('modules/doctors/schedules.php?doctor_id=' . $postDocId);
                }
            }
        }

        $upd = $pdo->prepare('UPDATE doctor_schedules SET is_active = ? WHERE id = ? AND doctor_id = ?');
        $upd->execute([$newVal, $schedId, $postDocId]);
        log_audit((int) $currentUser['id'], 'doctor_schedule_toggled', 'doctor_schedule', $schedId, 'Active=' . $newVal);
        set_flash('success', 'Schedule window updated.');
        redirect('modules/doctors/schedules.php?doctor_id=' . $postDocId);
    } elseif ($action === 'remove_schedule') {
        $schedId = (int) ($_POST['schedule_id'] ?? 0);
        $del = $pdo->prepare('DELETE FROM doctor_schedules WHERE id = ? AND doctor_id = ?');
        $del->execute([$schedId, $postDocId]);
        log_audit((int) $currentUser['id'], 'doctor_schedule_removed', 'doctor_schedule', $schedId, 'Removed shift for doctor #' . $postDocId);
        set_flash('info', 'Schedule window removed.');
        redirect('modules/doctors/schedules.php?doctor_id=' . $postDocId);
    }
}

$schedules = [];
if ($selectedDoctor !== null) {
    $sStmt = $pdo->prepare(
        'SELECT * FROM doctor_schedules WHERE doctor_id = ? ORDER BY day_of_week ASC, start_time ASC'
    );
    $sStmt->execute([(int) $selectedDoctor['id']]);
    $schedules = $sStmt->fetchAll();
}

$pageTitle   = $isDoctorUser ? 'My Weekly Availability' : 'Doctor Weekly Schedules';
$activeMenu  = $isDoctorUser ? 'schedule' : 'schedules';
$breadcrumbs = $isDoctorUser
    ? [
        ['label' => 'Dashboard', 'href' => url('dashboards/doctor.php')],
        ['label' => 'My Availability'],
    ]
    : [
        ['label' => 'Dashboard', 'href' => url('dashboards/admin.php')],
        ['label' => 'Doctor Profiles', 'href' => url('modules/doctors/index.php')],
        ['label' => 'Weekly Schedules'],
    ];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1"><?= e($pageTitle) ?></h2>
        <p class="text-muted small mb-0">Configure weekly consultation hours and appointment slot durations.</p>
    </div>
    <?php if (!$isDoctorUser): ?>
        <a href="<?= e(url('modules/doctors/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back to Doctor Profiles
        </a>
    <?php endif; ?>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($selectedDoctor === null): ?>
    <div class="alert alert-warning">
        No doctor profile found for your account yet. Please contact a System Admin to link your practitioner profile.
    </div>
<?php else: ?>
    <?php if (!$isDoctorUser): ?>
        <div class="card-clean p-3 mb-4">
            <form method="get" action="<?= e(url('modules/doctors/schedules.php')) ?>" class="row g-2 align-items-center">
                <div class="col-auto"><label for="doctor_id" class="col-form-label small fw-semibold">Select Doctor:</label></div>
                <div class="col-md-5">
                    <select name="doctor_id" id="doctor_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        <?php foreach ($doctors as $d): ?>
                            <option value="<?= e((string) $d['id']) ?>" <?= ((int) $d['id'] === (int) $selectedDoctor['id']) ? 'selected' : '' ?>>
                                <?= e($d['full_name']) ?> &mdash; <?= e($d['specialization']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card-clean p-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-plus-circle me-2 text-primary-teal"></i>Add Consultation Window</h3>
                <form method="post" action="<?= e(url('modules/doctors/schedules.php?doctor_id=' . (int) $selectedDoctor['id'])) ?>" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_schedule">
                    <input type="hidden" name="doctor_id" value="<?= e((string) $selectedDoctor['id']) ?>">

                    <div class="mb-3">
                        <label for="day_of_week" class="form-label small fw-semibold">Day of Week *</label>
                        <select class="form-select form-select-sm" id="day_of_week" name="day_of_week" required>
                            <?php for ($i = 0; $i <= 6; $i++): ?>
                                <option value="<?= e((string) $i) ?>"><?= e(weekday_name($i)) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="start_time" class="form-label small fw-semibold">Start Time *</label>
                            <input type="time" class="form-control form-control-sm" id="start_time" name="start_time" value="09:00" required>
                        </div>
                        <div class="col-6">
                            <label for="end_time" class="form-label small fw-semibold">End Time *</label>
                            <input type="time" class="form-control form-control-sm" id="end_time" name="end_time" value="13:00" required>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="slot_duration_minutes" class="form-label small fw-semibold">Slot Duration (minutes) *</label>
                        <select class="form-select form-select-sm" id="slot_duration_minutes" name="slot_duration_minutes">
                            <?php foreach ([10, 15, 20, 30, 45, 60] as $mins): ?>
                                <option value="<?= e((string) $mins) ?>" <?= $mins === 20 ? 'selected' : '' ?>><?= e((string) $mins) ?> minutes</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" checked>
                        <label class="form-check-label small" for="is_active">Active for appointment slot booking</label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">
                        <i class="bi bi-calendar-plus me-1"></i>Add Weekly Shift
                    </button>
                </form>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card-clean p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h3 class="h6 fw-bold mb-0"><?= e($selectedDoctor['full_name']) ?> &mdash; Weekly Shifts</h3>
                        <div class="text-muted small"><?= e($selectedDoctor['specialization']) ?> &middot; <?= e($selectedDoctor['room_number'] ?: 'No room assigned') ?></div>
                    </div>
                    <span class="badge badge-status-<?= (int) $selectedDoctor['is_available'] === 1 ? 'active' : 'inactive' ?>">
                        <?= (int) $selectedDoctor['is_available'] === 1 ? 'Profile Enabled' : 'Profile Disabled' ?>
                    </span>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Day</th>
                                <th>Hours</th>
                                <th>Slot Duration</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($schedules)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">
                                        No consultation shifts configured yet. Add weekly hours on the left to enable appointment slots.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($schedules as $s): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= e(weekday_name((int) $s['day_of_week'])) ?></td>
                                        <td><?= e(format_time_12h($s['start_time'])) ?> &ndash; <?= e(format_time_12h($s['end_time'])) ?></td>
                                        <td><?= e((string) $s['slot_duration_minutes']) ?> mins</td>
                                        <td>
                                            <span class="badge badge-status-<?= (int) $s['is_active'] === 1 ? 'active' : 'inactive' ?>">
                                                <?= (int) $s['is_active'] === 1 ? 'Active' : 'Paused' ?>
                                            </span>
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <?php
                                            $schedId     = (int) $s['id'];
                                            $selDocId    = (int) $selectedDoctor['id'];
                                            $schedActive = ((int) $s['is_active'] === 1);
                                            $schedUrl    = url('modules/doctors/schedules.php?doctor_id=' . $selDocId);
                                            echo render_table_actions_dropdown([
                                                'id'              => 'scheduleActionsBtn' . $schedId,
                                                'aria_label'      => 'View all actions for ' . weekday_name((int) $s['day_of_week']) . ' shift',
                                                'header_title'    => weekday_name((int) $s['day_of_week']),
                                                'header_subtitle' => format_time_12h($s['start_time']) . ' – ' . format_time_12h($s['end_time']),
                                                'items'           => [
                                                    [
                                                        'type'       => 'post',
                                                        'label'      => $schedActive ? 'Pause Shift' : 'Activate Shift',
                                                        'action_url' => $schedUrl,
                                                        'icon'       => $schedActive ? 'bi-pause-circle' : 'bi-play-circle',
                                                        'icon_class' => $schedActive ? 'text-warning' : 'text-success',
                                                        'fields'     => [
                                                            'action'      => 'toggle_schedule',
                                                            'doctor_id'   => (string) $selDocId,
                                                            'schedule_id' => (string) $schedId,
                                                            'is_active'   => $schedActive ? '0' : '1',
                                                        ],
                                                    ],
                                                    ['type' => 'divider'],
                                                    [
                                                        'type'            => 'post',
                                                        'label'           => 'Remove Schedule',
                                                        'action_url'      => $schedUrl,
                                                        'icon'            => 'bi-trash',
                                                        'icon_class'      => 'text-danger',
                                                        'item_class'      => 'text-danger',
                                                        'fields'          => [
                                                            'action'      => 'remove_schedule',
                                                            'doctor_id'   => (string) $selDocId,
                                                            'schedule_id' => (string) $schedId,
                                                        ],
                                                        'confirm'         => 'Remove this consultation schedule window?',
                                                        'confirm_variant' => 'danger',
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
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
