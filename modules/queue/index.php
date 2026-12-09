<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_RECEPTIONIST, ROLE_ADMIN, ROLE_DOCTOR]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$canFrontDesk = in_array($currentUser['role_slug'], [ROLE_RECEPTIONIST, ROLE_ADMIN], true);
$ownDoctorId  = null;

if ($isDoctorUser) {
    $docStmt = $pdo->prepare('SELECT id FROM doctors WHERE user_id = ? LIMIT 1');
    $docStmt->execute([(int) $currentUser['id']]);
    $row         = $docStmt->fetch();
    $ownDoctorId = $row ? (int) $row['id'] : 0;
}

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'queue_status') {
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
            $tokenNote = !empty($res['token_code']) ? ' (Token ' . $res['token_code'] . ')' : '';
            set_flash('success', 'Queue status updated to ' . appointment_status_meta($newStatus)['label'] . $tokenNote . '.');
        } else {
            set_flash('danger', $res['error'] ?? 'Could not update queue status.');
        }
        redirect('modules/queue/index.php');
    }
}

$filterDoctor = $isDoctorUser ? (int) $ownDoctorId : (int) ($_GET['doctor'] ?? 0);
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$search       = trim((string) ($_GET['q'] ?? ''));
$dateState    = resolve_date_filter($_GET, 'today');

$whereSql = ' WHERE 1=1';
$params   = [];

if ($dateState['error'] !== null) {
    $whereSql .= ' AND 1 = 0';
} else {
    date_filter_apply_sql('a.appointment_date', $dateState, 'date', $whereSql, $params);
}

if ($isDoctorUser) {
    $whereSql .= ' AND a.doctor_id = ?';
    $params[] = (int) $ownDoctorId;
} elseif ($filterDoctor > 0) {
    $whereSql .= ' AND a.doctor_id = ?';
    $params[] = $filterDoctor;
}

if ($filterStatus !== '') {
    $whereSql .= ' AND a.status = ?';
    $params[] = $filterStatus;
}
if ($search !== '') {
    $whereSql .= ' AND (a.token_code LIKE ? OR a.appointment_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_code LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            SUM(CASE WHEN a.status IN ('arrived', 'waiting', 'checked_in') THEN 1 ELSE 0 END) AS arrived_waiting,
            SUM(CASE WHEN a.status IN ('in_consultation', 'in_progress') THEN 1 ELSE 0 END) AS in_consultation,
            SUM(CASE WHEN a.status = 'completed' THEN 1 ELSE 0 END) AS completed,
            SUM(CASE WHEN a.status = 'no_show' THEN 1 ELSE 0 END) AS no_show
     FROM appointments a
     INNER JOIN patients p ON p.id = a.patient_id
     INNER JOIN doctors d ON d.id = a.doctor_id
     INNER JOIN users u ON u.id = d.user_id" . $whereSql
);
$countStmt->execute($params);
$countRow = $countStmt->fetch() ?: [];

$counts = [
    'total'           => (int) ($countRow['total'] ?? 0),
    'arrived_waiting' => (int) ($countRow['arrived_waiting'] ?? 0),
    'in_consultation' => (int) ($countRow['in_consultation'] ?? 0),
    'completed'       => (int) ($countRow['completed'] ?? 0),
    'no_show'         => (int) ($countRow['no_show'] ?? 0),
];

$pagination = paginate_params($counts['total'], 20);
$queryState = array_merge([
    'q'        => $search,
    'doctor'   => $isDoctorUser ? 0 : $filterDoctor,
    'status'   => $filterStatus,
    'per_page' => $pagination['per_page'],
], date_filter_query_params($dateState));

$sql = "SELECT a.*, p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone,
               u.full_name AS doctor_name, d.specialization, d.room_number,
               i.id AS active_invoice_id,
               c.id AS existing_consultation_id
        FROM appointments a
        INNER JOIN patients p ON p.id = a.patient_id
        INNER JOIN doctors d ON d.id = a.doctor_id
        INNER JOIN users u ON u.id = d.user_id
        LEFT JOIN invoices i ON i.appointment_id = a.id AND i.payment_status != 'void'
        LEFT JOIN consultations c ON c.appointment_id = a.id" . $whereSql . "
        ORDER BY
            a.appointment_date DESC,
            CASE a.status
                WHEN 'in_consultation' THEN 1
                WHEN 'in_progress' THEN 1
                WHEN 'waiting' THEN 2
                WHEN 'checked_in' THEN 2
                WHEN 'arrived' THEN 3
                WHEN 'confirmed' THEN 4
                WHEN 'scheduled' THEN 5
                WHEN 'completed' THEN 6
                ELSE 7
            END ASC,
            COALESCE(a.token_number, 999999) ASC,
            a.appointment_time ASC
        LIMIT " . (int) $pagination['per_page'] . " OFFSET " . (int) $pagination['offset'];

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$queueItems = $stmt->fetchAll();

$doctors = get_doctors_list($pdo, false);

$pageTitle   = $isDoctorUser ? 'Patient Queue & History' : 'Reception Queue & History';
$activeMenu  = 'queue';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => $pageTitle],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1"><?= e($pageTitle) ?> <span class="badge bg-teal-soft fs-6 align-middle ms-1"><?= e($dateState['summary_label']) ?></span></h2>
        <p class="text-muted small mb-0">Live patient queue and historical reception queue entries across date ranges.</p>
    </div>
    <div class="d-flex gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print Queue
        </button>
        <?php if ($canFrontDesk): ?>
            <a href="<?= e(url('modules/queue/walkin.php')) ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-person-walking me-1"></i>Register Walk-In
            </a>
            <a href="<?= e(url('modules/appointments/index.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-calendar-plus me-1"></i>Book Appointment
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Summary Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Queue Total</div>
            <div class="fs-4 fw-bold"><?= e((string) $counts['total']) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Arrived / Waiting</div>
            <div class="fs-4 fw-bold text-warning"><?= e((string) $counts['arrived_waiting']) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">In Consultation</div>
            <div class="fs-4 fw-bold text-primary-teal"><?= e((string) $counts['in_consultation']) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Completed / No-show</div>
            <div class="fs-4 fw-bold text-success"><?= e((string) $counts['completed']) ?> <span class="text-muted fs-6">/ <?= e((string) $counts['no_show']) ?></span></div>
        </div>
    </div>
</div>

<div class="card-clean p-4">
    <form method="get" action="<?= e(url('modules/queue/index.php')) ?>" class="mb-3">
        <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
        <div class="row g-2">
            <div class="col-md-4">
                <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search token, patient name, ID...">
            </div>
            <?php if (!$isDoctorUser): ?>
                <div class="col-md-4">
                    <select name="doctor" class="form-select form-select-sm">
                        <option value="0">All Doctors</option>
                        <?php foreach ($doctors as $d): ?>
                            <option value="<?= e((string) $d['id']) ?>" <?= $filterDoctor === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-md-3">
                <select name="status" class="form-select form-select-sm">
                    <option value="">All Queue Statuses</option>
                    <?php foreach (['scheduled', 'confirmed', 'arrived', 'waiting', 'in_consultation', 'completed', 'no_show', 'cancelled'] as $st): ?>
                        <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e(appointment_status_meta($st)['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1 d-grid">
                <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-funnel"></i></button>
            </div>
        </div>
        <?= render_date_filter_bar([
            'state'      => $dateState,
            'clear_href' => url('modules/queue/index.php'),
            'label'      => 'Queue Date Range',
        ]) ?>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle small mb-0">
            <thead class="table-light">
                <tr>
                    <th>Token</th>
                    <th>Patient</th>
                    <th>Doctor</th>
                    <th>Date &amp; Time</th>
                    <th>Status</th>
                    <th class="text-end">Queue Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($queueItems)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-5">
                            <i class="bi bi-calendar2-check fs-2 d-block mb-2"></i>
                            No queue entries match the selected date range or filters.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($queueItems as $q): ?>
                        <?php $meta = appointment_status_meta($q['status']); ?>
                        <tr>
                            <td>
                                <?php if (!empty($q['token_code'])): ?>
                                    <span class="token-pill"><?= e($q['token_code']) ?></span>
                                <?php else: ?>
                                    <span class="badge badge-neutral">Pending</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= e(url('modules/patients/view.php?id=' . (int) $q['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                    <?= e($q['first_name'] . ' ' . $q['last_name']) ?>
                                </a>
                                <div class="text-muted" style="font-size: 0.75rem;">
                                    <?= e($q['patient_code']) ?> &middot; <?= e($q['patient_phone']) ?>
                                </div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e($q['doctor_name']) ?></div>
                                <div class="text-muted" style="font-size: 0.75rem;">
                                    <?= e($q['specialization']) ?>
                                    <?= !empty($q['room_number']) ? ' &middot; ' . e($q['room_number']) : '' ?>
                                </div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= e(format_date_display($q['appointment_date'])) ?></div>
                                <div class="text-muted" style="font-size: 0.75rem;"><?= e(format_time_12h($q['appointment_time'])) ?></div>
                                <div class="mt-1">
                                    <?= (int) $q['is_walk_in'] === 1
                                        ? '<span class="badge badge-walkin">Walk-In</span>'
                                        : '<span class="badge badge-appointment">Appointment</span>' ?>
                                </div>
                            </td>
                            <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                            <td class="text-end text-nowrap">
                                <?php
                                $queueId    = (int) $q['id'];
                                $queueItemsMenu = [];

                                if ($isDoctorUser && $q['status'] !== 'cancelled') {
                                    $queueItemsMenu[] = [
                                        'type'       => 'link',
                                        'label'      => !empty($q['existing_consultation_id']) ? 'Open Consultation' : 'Start Consultation',
                                        'href'       => url('modules/consultations/form.php?appointment_id=' . $queueId),
                                        'icon'       => 'bi-clipboard2-pulse',
                                        'icon_class' => 'text-primary',
                                    ];
                                }

                                if ($canFrontDesk && $q['status'] !== 'cancelled') {
                                    if (!empty($q['active_invoice_id'])) {
                                        $queueItemsMenu[] = [
                                            'type'       => 'link',
                                            'label'      => 'View Invoice',
                                            'href'       => url('modules/billing/view.php?id=' . (int) $q['active_invoice_id']),
                                            'icon'       => 'bi-receipt',
                                            'icon_class' => 'text-secondary',
                                        ];
                                    } else {
                                        $queueItemsMenu[] = [
                                            'type'       => 'link',
                                            'label'      => 'Bill Visit',
                                            'href'       => url('modules/billing/create.php?appointment_id=' . $queueId),
                                            'icon'       => 'bi-receipt-cutoff',
                                            'icon_class' => 'text-success',
                                        ];
                                    }
                                }

                                $buttons = $canFrontDesk
                                    ? [
                                        'arrived'         => ['label' => 'Mark Arrived', 'icon' => 'bi-person-check', 'cls' => 'text-info'],
                                        'waiting'         => ['label' => 'Mark Waiting', 'icon' => 'bi-hourglass-split', 'cls' => 'text-warning'],
                                        'in_consultation' => ['label' => 'Move to In Consult', 'icon' => 'bi-clipboard2-pulse', 'cls' => 'text-primary'],
                                        'completed'       => ['label' => 'Mark Completed', 'icon' => 'bi-check2-circle', 'cls' => 'text-success'],
                                        'no_show'         => ['label' => 'Mark No-show', 'icon' => 'bi-person-x', 'cls' => 'text-danger'],
                                    ]
                                    : [
                                        'in_consultation' => ['label' => 'Start Consult Status', 'icon' => 'bi-clipboard2-pulse', 'cls' => 'text-primary'],
                                        'completed'       => ['label' => 'Mark Complete', 'icon' => 'bi-check2-circle', 'cls' => 'text-success'],
                                        'no_show'         => ['label' => 'Mark No-show', 'icon' => 'bi-person-x', 'cls' => 'text-danger'],
                                    ];
                                $addedStatusHeader = false;
                                foreach ($buttons as $stKey => $btn) {
                                    if ($q['status'] === $stKey) {
                                        continue;
                                    }
                                    if (!$addedStatusHeader) {
                                        if (!empty($queueItemsMenu)) {
                                            $queueItemsMenu[] = ['type' => 'divider'];
                                        }
                                        $queueItemsMenu[]  = ['type' => 'section', 'label' => 'Queue Status'];
                                        $addedStatusHeader = true;
                                    }
                                    $itemDef = [
                                        'type'       => 'post',
                                        'label'      => $btn['label'],
                                        'action_url' => url('modules/queue/index.php'),
                                        'icon'       => $btn['icon'],
                                        'icon_class' => $btn['cls'],
                                        'fields'     => [
                                            'action'         => 'queue_status',
                                            'appointment_id' => (string) $queueId,
                                            'new_status'     => $stKey,
                                        ],
                                    ];
                                    if ($stKey === 'no_show') {
                                        $itemDef['confirm']         = 'Mark this patient visit as No-show?';
                                        $itemDef['confirm_variant'] = 'danger';
                                        $itemDef['item_class']      = 'text-danger';
                                    }
                                    $queueItemsMenu[] = $itemDef;
                                }

                                echo render_table_actions_dropdown([
                                    'id'              => 'queueActionsBtn' . $queueId,
                                    'aria_label'      => 'View all actions for ' . $q['first_name'] . ' ' . $q['last_name'],
                                    'header_title'    => $q['first_name'] . ' ' . $q['last_name'],
                                    'header_subtitle' => !empty($q['token_code']) ? $q['token_code'] : $q['appointment_number'],
                                    'items'           => $queueItemsMenu,
                                ]);
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= render_pagination('modules/queue/index.php', $pagination, $queryState) ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
