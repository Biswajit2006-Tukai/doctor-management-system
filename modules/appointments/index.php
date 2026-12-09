<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_DOCTOR]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$canBook      = in_array($currentUser['role_slug'], [ROLE_ADMIN, ROLE_RECEPTIONIST], true);
$ownDoctorId  = null;

if ($isDoctorUser) {
    $docOwnStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = ? LIMIT 1');
    $docOwnStmt->execute([(int) $currentUser['id']]);
    $rowDoc      = $docOwnStmt->fetch();
    $ownDoctorId = $rowDoc ? (int) $rowDoc['id'] : 0;
}

$errors = [];
$prePatientId = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
$preDoctorId  = isset($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : 0;
$preDate      = trim((string) ($_GET['book_date'] ?? date('Y-m-d')));

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'book_appointment') {
        if (!$canBook) {
            log_audit((int) $currentUser['id'], 'access_denied', 'appointment_book', null, 'Unauthorized booking attempt');
            redirect('unauthorized.php');
        }

        $res = book_appointment($pdo, $_POST, (int) $currentUser['id']);
        if ($res['ok']) {
            set_flash('success', 'Appointment ' . $res['appointment_number'] . ' booked successfully.');
            redirect('modules/appointments/index.php');
        }
        $errors[]     = $res['error'] ?? 'Could not book appointment.';
        $prePatientId = (int) ($_POST['patient_id'] ?? 0);
        $preDoctorId  = (int) ($_POST['doctor_id'] ?? 0);
        $preDate      = trim((string) ($_POST['appointment_date'] ?? date('Y-m-d')));
    } elseif ($action === 'update_status') {
        $apptId    = (int) ($_POST['appointment_id'] ?? 0);
        $newStatus = (string) ($_POST['new_status'] ?? '');

        $res = update_appointment_status(
            $pdo,
            $apptId,
            $newStatus,
            (int) $currentUser['id'],
            $isDoctorUser ? $ownDoctorId : null
        );
        if ($res['ok']) {
            $tokenMsg = !empty($res['token_code']) ? ' (Token ' . $res['token_code'] . ' assigned)' : '';
            set_flash('success', 'Appointment status updated to ' . appointment_status_meta($newStatus)['label'] . $tokenMsg . '.');
        } else {
            set_flash('danger', $res['error'] ?? 'Failed to update status.');
        }
        redirect('modules/appointments/index.php');
    }
}

$activeDoctors = get_doctors_list($pdo, true);
$allDoctors    = get_doctors_list($pdo, false);
$patientsList  = $canBook ? $pdo->query('SELECT id, patient_code, first_name, last_name, phone FROM patients ORDER BY id DESC LIMIT 200')->fetchAll() : [];

// Initial server-rendered slots when doctor + date are pre-selected
$initialSlots = [];
if ($preDoctorId > 0 && $preDate !== '') {
    $initialSlots = get_doctor_available_slots($pdo, $preDoctorId, $preDate);
} elseif (!empty($activeDoctors)) {
    $preDoctorId  = (int) $activeDoctors[0]['id'];
    $initialSlots = get_doctor_available_slots($pdo, $preDoctorId, $preDate);
}

// Filters, Sorting & Pagination
$search       = trim((string) ($_GET['q'] ?? ''));
$filterDoctor = $isDoctorUser ? (int) $ownDoctorId : (int) ($_GET['doctor'] ?? 0);
$legacyDate   = trim((string) ($_GET['date'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));

$dateInput = $_GET;
if ($legacyDate !== '' && empty($dateInput['date_preset']) && empty($dateInput['from']) && empty($dateInput['to'])) {
    $dateInput['date_preset'] = 'custom';
    $dateInput['from']        = $legacyDate;
    $dateInput['to']          = $legacyDate;
}
$dateState = resolve_date_filter($dateInput, 'all');

$sortMap = [
    'ref'     => 'a.appointment_number',
    'date'    => 'a.appointment_date',
    'patient' => 'p.last_name',
    'doctor'  => 'u.full_name',
    'status'  => 'a.status',
];
$sort = (string) ($_GET['sort'] ?? 'date');
if (!isset($sortMap[$sort])) {
    $sort = 'date';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($isDoctorUser) {
    $whereSql .= ' AND a.doctor_id = ?';
    $params[] = (int) $ownDoctorId;
} elseif ($filterDoctor > 0) {
    $whereSql .= ' AND a.doctor_id = ?';
    $params[] = $filterDoctor;
}

if ($search !== '') {
    $whereSql .= ' AND (a.appointment_number LIKE ? OR a.token_code LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR p.phone LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
}
date_filter_apply_sql('a.appointment_date', $dateState, 'date', $whereSql, $params);
if ($filterStatus !== '') {
    $whereSql .= ' AND a.status = ?';
    $params[] = $filterStatus;
}

$countStmt = $pdo->prepare(
    'SELECT COUNT(*)
     FROM appointments a
     INNER JOIN patients p ON p.id = a.patient_id
     INNER JOIN doctors d ON d.id = a.doctor_id
     INNER JOIN users u ON u.id = d.user_id' . $whereSql
);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$pagination = paginate_params($totalRows, 20);

$orderSql = $sort === 'date'
    ? sprintf(' ORDER BY a.appointment_date %s, a.appointment_time ASC, a.id DESC', strtoupper($dir))
    : sprintf(' ORDER BY %s %s, a.appointment_date DESC, a.id DESC', $sortMap[$sort], strtoupper($dir));

$sql = 'SELECT a.id, a.appointment_number, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time,
               a.visit_type, a.is_walk_in, a.token_code, a.status,
               p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone,
               u.full_name AS doctor_name, d.specialization,
               i.id AS active_invoice_id, i.invoice_number AS active_invoice_number,
               c.id AS existing_consultation_id
        FROM appointments a
        INNER JOIN patients p ON p.id = a.patient_id
        INNER JOIN doctors d ON d.id = a.doctor_id
        INNER JOIN users u ON u.id = d.user_id
        LEFT JOIN invoices i ON i.appointment_id = a.id AND i.payment_status != \'void\'
        LEFT JOIN consultations c ON c.appointment_id = a.id'
    . $whereSql
    . $orderSql
    . sprintf(' LIMIT %d OFFSET %d', $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$appointments = $stmt->fetchAll();

$queryState = array_merge(
    [
        'q'        => $search,
        'doctor'   => $filterDoctor,
        'status'   => $filterStatus,
        'sort'     => $sort,
        'dir'      => $dir,
        'per_page' => $pagination['per_page'],
    ],
    date_filter_query_params($dateState)
);

$pageTitle   = 'Appointment Management';
$activeMenu  = 'appointments';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Appointments'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Appointments</h2>
        <p class="text-muted small mb-0">
            <?= $canBook ? 'Book appointments using live doctor schedules and prevent double-booked time slots.' : 'Review and update your scheduled patient appointments.' ?>
        </p>
    </div>
    <div class="d-flex gap-2">
        <?php if ($canBook): ?>
            <a href="<?= e(url('modules/queue/walkin.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-person-walking me-1"></i>Register Walk-In
            </a>
        <?php endif; ?>
        <a href="<?= e(url('modules/queue/index.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-door-open me-1"></i>Open Today's Queue
        </a>
    </div>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <?php if ($canBook): ?>
        <div class="col-lg-4">
            <div class="card-clean p-4">
                <h3 class="h6 fw-bold mb-3"><i class="bi bi-calendar-plus me-2 text-primary-teal"></i>Book Appointment</h3>

                <?php if (empty($patientsList)): ?>
                    <div class="alert alert-warning small mb-0">
                        No registered patients yet. <a href="<?= e(url('modules/patients/index.php')) ?>">Register a patient</a> first.
                    </div>
                <?php elseif (empty($activeDoctors)): ?>
                    <div class="alert alert-warning small mb-0">
                        No active &amp; enabled doctors available for booking.
                    </div>
                <?php else: ?>
                    <form method="post" action="<?= e(url('modules/appointments/index.php')) ?>" class="needs-validation" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="book_appointment">

                        <div class="mb-3">
                            <label for="patient_id" class="form-label small fw-semibold">Registered Patient *</label>
                            <select class="form-select form-select-sm" id="patient_id" name="patient_id" required>
                                <option value="">Select Patient...</option>
                                <?php foreach ($patientsList as $p): ?>
                                    <option value="<?= e((string) $p['id']) ?>" <?= $prePatientId === (int) $p['id'] ? 'selected' : '' ?>>
                                        <?= e($p['first_name'] . ' ' . $p['last_name']) ?> (<?= e($p['patient_code']) ?> &middot; <?= e($p['phone']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="booking_doctor_id" class="form-label small fw-semibold">Doctor *</label>
                            <select class="form-select form-select-sm" id="booking_doctor_id" name="doctor_id" required>
                                <?php foreach ($activeDoctors as $d): ?>
                                    <option value="<?= e((string) $d['id']) ?>" <?= $preDoctorId === (int) $d['id'] ? 'selected' : '' ?>>
                                        <?= e($d['full_name']) ?> (<?= e($d['specialization']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="booking_date" class="form-label small fw-semibold">Appointment Date *</label>
                                <input type="date" class="form-control form-control-sm" id="booking_date" name="appointment_date" min="<?= e(date('Y-m-d')) ?>" value="<?= e($preDate) ?>" required>
                            </div>
                            <div class="col-6">
                                <label for="visit_type" class="form-label small fw-semibold">Visit Type</label>
                                <select class="form-select form-select-sm" id="visit_type" name="visit_type">
                                    <option value="new_visit">New Visit</option>
                                    <option value="follow_up">Follow-up</option>
                                    <option value="checkup">Checkup</option>
                                    <option value="emergency">Emergency</option>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Available Time Slots *</label>
                            <div id="slotPickerContainer" data-slots-endpoint="<?= e(url('modules/appointments/slots.php')) ?>" class="border rounded p-2 bg-light">
                                <?php if (empty($initialSlots)): ?>
                                    <div class="text-muted small py-2 text-center">No active schedule slots for this doctor on <?= e($preDate) ?>.</div>
                                <?php else: ?>
                                    <div class="row g-2">
                                        <?php foreach ($initialSlots as $idx => $slot): ?>
                                            <div class="col-4">
                                                <input
                                                    type="radio"
                                                    class="btn-check"
                                                    name="appointment_time"
                                                    id="slot_<?= e((string) $idx) ?>"
                                                    value="<?= e($slot['time']) ?>"
                                                    <?= !$slot['available'] ? 'disabled' : '' ?>
                                                    required
                                                >
                                                <label
                                                    class="btn btn-sm w-100 <?= $slot['available'] ? 'btn-outline-primary' : 'btn-outline-secondary' ?>"
                                                    for="slot_<?= e((string) $idx) ?>"
                                                >
                                                    <?= e($slot['label']) ?>
                                                    <?= !$slot['available'] ? '<span class="d-block" style="font-size:0.65rem;">Booked</span>' : '' ?>
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label for="booking_status" class="form-label small fw-semibold">Initial Status</label>
                                <select class="form-select form-select-sm" id="booking_status" name="status">
                                    <option value="scheduled">Scheduled</option>
                                    <option value="confirmed">Confirmed</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label for="reason" class="form-label small fw-semibold">Reason</label>
                                <input type="text" class="form-control form-control-sm" id="reason" name="reason" placeholder="Chief reason">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label small fw-semibold">Notes</label>
                            <textarea class="form-control form-control-sm" id="notes" name="notes" rows="2"></textarea>
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">
                            <i class="bi bi-calendar-check me-1"></i>Confirm Booking
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="<?= $canBook ? 'col-lg-8' : 'col-12' ?>">
        <div class="card-clean p-4">
            <form method="get" action="<?= e(url('modules/appointments/index.php')) ?>" class="mb-3">
                <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
                <div class="row g-2">
                    <div class="col-md-<?= $isDoctorUser ? '6' : '4' ?>">
                        <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search ref, token, patient, phone...">
                    </div>
                    <?php if (!$isDoctorUser): ?>
                        <div class="col-md-4">
                            <select class="form-select form-select-sm" name="doctor">
                                <option value="0">All Doctors</option>
                                <?php foreach ($allDoctors as $d): ?>
                                    <option value="<?= e((string) $d['id']) ?>" <?= $filterDoctor === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['full_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-<?= $isDoctorUser ? '4' : '3' ?>">
                        <select class="form-select form-select-sm" name="status">
                            <option value="">All Status</option>
                            <?php foreach (['scheduled', 'confirmed', 'arrived', 'waiting', 'in_consultation', 'completed', 'cancelled', 'no_show'] as $st): ?>
                                <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e(appointment_status_meta($st)['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-<?= $isDoctorUser ? '2' : '1' ?> d-grid">
                        <button type="submit" name="date_preset" value="<?= e($dateState['preset']) ?>" class="btn btn-outline-secondary btn-sm" title="Filter"><i class="bi bi-search"></i></button>
                    </div>
                </div>

                <?= render_date_filter_bar([
                    'state'      => $dateState,
                    'clear_href' => url('modules/appointments/index.php'),
                    'label'      => 'Appointment Date Range',
                ]) ?>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle small mb-0">
                    <thead class="table-light">
                        <tr>
                            <th><?= sort_link('modules/appointments/index.php', 'ref', 'Ref / Token', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/appointments/index.php', 'date', 'Date & Time', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/appointments/index.php', 'patient', 'Patient', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/appointments/index.php', 'doctor', 'Doctor', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/appointments/index.php', 'status', 'Status', $sort, $dir, $queryState) ?></th>
                            <th class="text-end">Update Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($appointments)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No appointments found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($appointments as $a): ?>
                                <?php $meta = appointment_status_meta($a['status']); ?>
                                <tr>
                                    <td>
                                        <div class="font-monospace fw-semibold"><?= e($a['appointment_number']) ?></div>
                                        <?php if ((int) $a['is_walk_in'] === 1): ?>
                                            <span class="badge badge-walkin">Walk-In</span>
                                        <?php else: ?>
                                            <span class="badge badge-appointment"><?= e(visit_type_label($a['visit_type'])) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($a['token_code'])): ?>
                                            <span class="badge bg-teal-soft"><?= e($a['token_code']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?= e($a['appointment_date']) ?></div>
                                        <div class="text-muted"><?= e(format_time_12h($a['appointment_time'])) ?></div>
                                    </td>
                                    <td>
                                        <a href="<?= e(url('modules/patients/view.php?id=' . (int) $a['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                            <?= e($a['first_name'] . ' ' . $a['last_name']) ?>
                                        </a>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($a['patient_code']) ?> &middot; <?= e($a['patient_phone']) ?></div>
                                    </td>
                                    <td>
                                        <div><?= e($a['doctor_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($a['specialization']) ?></div>
                                    </td>
                                    <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                                    <td class="text-end text-nowrap">
                                        <?php
                                        $apptId      = (int) $a['id'];
                                        $apptItems   = [];
                                        $statusIcons = [
                                            'scheduled'       => ['icon' => 'bi-calendar', 'cls' => 'text-secondary'],
                                            'confirmed'       => ['icon' => 'bi-check-circle', 'cls' => 'text-primary'],
                                            'arrived'         => ['icon' => 'bi-person-check', 'cls' => 'text-info'],
                                            'in_consultation' => ['icon' => 'bi-clipboard2-pulse', 'cls' => 'text-primary'],
                                            'completed'       => ['icon' => 'bi-check2-all', 'cls' => 'text-success'],
                                            'cancelled'       => ['icon' => 'bi-x-circle', 'cls' => 'text-secondary'],
                                            'no_show'         => ['icon' => 'bi-person-x', 'cls' => 'text-danger'],
                                        ];

                                        if ($isDoctorUser && $a['status'] !== 'cancelled') {
                                            $apptItems[] = [
                                                'type'       => 'link',
                                                'label'      => !empty($a['existing_consultation_id']) ? 'Open Consultation' : 'Start Consultation',
                                                'href'       => url('modules/consultations/form.php?appointment_id=' . $apptId),
                                                'icon'       => 'bi-clipboard2-pulse',
                                                'icon_class' => 'text-primary',
                                            ];
                                        }

                                        if ($canBook && $a['status'] !== 'cancelled') {
                                            if (!empty($a['active_invoice_id'])) {
                                                $apptItems[] = [
                                                    'type'       => 'link',
                                                    'label'      => 'View Invoice',
                                                    'href'       => url('modules/billing/view.php?id=' . (int) $a['active_invoice_id']),
                                                    'icon'       => 'bi-receipt',
                                                    'icon_class' => 'text-secondary',
                                                    'badge'      => !empty($a['active_invoice_number']) ? ['text' => $a['active_invoice_number'], 'class' => 'badge-neutral'] : null,
                                                ];
                                            } else {
                                                $apptItems[] = [
                                                    'type'       => 'link',
                                                    'label'      => 'Create Invoice',
                                                    'href'       => url('modules/billing/create.php?appointment_id=' . $apptId),
                                                    'icon'       => 'bi-receipt-cutoff',
                                                    'icon_class' => 'text-success',
                                                ];
                                            }
                                        }

                                        $statusChoices = $isDoctorUser
                                            ? ['in_consultation', 'completed', 'no_show']
                                            : ['scheduled', 'confirmed', 'arrived', 'completed', 'cancelled', 'no_show'];
                                        $hasStatusSection = false;
                                        foreach ($statusChoices as $opt) {
                                            if ($a['status'] === $opt) {
                                                continue;
                                            }
                                            if (!$hasStatusSection) {
                                                if (!empty($apptItems)) {
                                                    $apptItems[] = ['type' => 'divider'];
                                                }
                                                $apptItems[]      = ['type' => 'section', 'label' => 'Update Status'];
                                                $hasStatusSection = true;
                                            }
                                            $sIcon       = $statusIcons[$opt] ?? ['icon' => 'bi-arrow-right-circle', 'cls' => 'text-secondary'];
                                            $apptItems[] = [
                                                'type'       => 'post',
                                                'label'      => 'Mark ' . appointment_status_meta($opt)['label'],
                                                'action_url' => url('modules/appointments/index.php'),
                                                'icon'       => $sIcon['icon'],
                                                'icon_class' => $sIcon['cls'],
                                                'fields'     => [
                                                    'action'         => 'update_status',
                                                    'appointment_id' => (string) $apptId,
                                                    'new_status'     => $opt,
                                                ],
                                            ];
                                        }

                                        echo render_table_actions_dropdown([
                                            'id'              => 'apptActionsBtn' . $apptId,
                                            'aria_label'      => 'View all actions for ' . $a['appointment_number'],
                                            'header_title'    => $a['appointment_number'],
                                            'header_subtitle' => $a['first_name'] . ' ' . $a['last_name'],
                                            'items'           => $apptItems,
                                        ]);
                                        ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_pagination('modules/appointments/index.php', $pagination, $queryState) ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
