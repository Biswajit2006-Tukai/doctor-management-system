<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_DOCTOR, ROLE_ADMIN]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$ownDoctorId  = 0;
$doctorProfile = null;

if ($isDoctorUser) {
    $doctorProfile = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
    $ownDoctorId   = $doctorProfile ? (int) $doctorProfile['id'] : 0;
}

$search        = trim((string) ($_GET['q'] ?? ''));
$filterStatus  = trim((string) ($_GET['status'] ?? ''));
$filterDoctor  = $isDoctorUser ? $ownDoctorId : (int) ($_GET['doctor'] ?? 0);
$filterPatient = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
$dateState     = resolve_date_filter($_GET, 'all');

$sortMap = [
    'number'     => 'c.consultation_number',
    'patient'    => 'p.last_name',
    'doctor'     => 'du.full_name',
    'status'     => 'c.status',
    'follow_up'  => 'c.follow_up_date',
    'created_at' => 'c.created_at',
];
$sort = (string) ($_GET['sort'] ?? 'created_at');
if (!isset($sortMap[$sort])) {
    $sort = 'created_at';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($isDoctorUser) {
    $whereSql .= ' AND c.doctor_id = ?';
    $params[] = $ownDoctorId;
} elseif ($filterDoctor > 0) {
    $whereSql .= ' AND c.doctor_id = ?';
    $params[] = $filterDoctor;
}

if ($filterPatient > 0) {
    $whereSql .= ' AND c.patient_id = ?';
    $params[] = $filterPatient;
}

if ($search !== '') {
    $whereSql .= ' AND (c.consultation_number LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR c.chief_complaint LIKE ? OR c.diagnosis LIKE ? OR a.appointment_number LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
}

if (in_array($filterStatus, ['in_progress', 'completed'], true)) {
    $whereSql .= ' AND c.status = ?';
    $params[] = $filterStatus;
}

date_filter_apply_sql('c.created_at', $dateState, 'datetime', $whereSql, $params);

$summaryStmt = $pdo->prepare(
    "SELECT COUNT(*) AS total_cnt,
            SUM(CASE WHEN c.status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_cnt,
            SUM(CASE WHEN c.status = 'completed' THEN 1 ELSE 0 END) AS completed_cnt,
            SUM(CASE WHEN c.status = 'completed' AND COALESCE(c.completed_at, c.updated_at) >= ? AND COALESCE(c.completed_at, c.updated_at) < ? THEN 1 ELSE 0 END) AS completed_today_cnt
     FROM consultations c
     INNER JOIN patients p ON p.id = c.patient_id
     LEFT JOIN appointments a ON a.id = c.appointment_id" . $whereSql
);
$todayConStart = prescription_today_date() . ' 00:00:00';
$todayConEnd   = (new DateTimeImmutable(prescription_today_date(), app_timezone()))->add(new DateInterval('P1D'))->format('Y-m-d') . ' 00:00:00';
$summaryStmt->execute(array_merge([$todayConStart, $todayConEnd], $params));
$summary = $summaryStmt->fetch() ?: [
    'total_cnt'           => 0,
    'in_progress_cnt'     => 0,
    'completed_cnt'       => 0,
    'completed_today_cnt' => 0,
];

$pagination = paginate_params((int) $summary['total_cnt'], 20);

$sql = 'SELECT c.*, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.allergies,
               du.full_name AS doctor_name, d.specialization,
               a.appointment_number, a.token_code, a.appointment_date,
               (SELECT COUNT(*) FROM prescriptions rx WHERE rx.consultation_id = c.id) AS rx_count,
               (SELECT rx.id FROM prescriptions rx WHERE rx.consultation_id = c.id ORDER BY rx.issued_at DESC, rx.id DESC LIMIT 1) AS latest_rx_id,
               (SELECT rx.issued_at FROM prescriptions rx WHERE rx.consultation_id = c.id ORDER BY rx.issued_at DESC, rx.id DESC LIMIT 1) AS latest_rx_issued_at
        FROM consultations c
        INNER JOIN patients p ON p.id = c.patient_id
        INNER JOIN doctors d ON d.id = c.doctor_id
        INNER JOIN users du ON du.id = d.user_id
        LEFT JOIN appointments a ON a.id = c.appointment_id'
    . $whereSql
    . sprintf(' ORDER BY %s %s, c.id DESC LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$consultations = $stmt->fetchAll();

$arrivedPatients = $isDoctorUser ? get_arrived_patients_for_doctor($pdo, $ownDoctorId) : [];
$doctorPatients  = $isDoctorUser ? get_doctor_patients_list($pdo, $ownDoctorId) : [];
$allDoctors      = !$isDoctorUser ? get_doctors_list($pdo, false) : [];

$queryState = array_merge(
    [
        'q'          => $search,
        'status'     => $filterStatus,
        'doctor'     => $filterDoctor,
        'patient_id' => $filterPatient,
        'sort'       => $sort,
        'dir'        => $dir,
        'per_page'   => $pagination['per_page'],
    ],
    date_filter_query_params($dateState)
);

$pageTitle   = 'Consultations & Clinical Notes';
$activeMenu  = 'consultations';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Consultations'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Consultations</h2>
        <p class="text-muted small mb-0">
            <?= $isDoctorUser
                ? 'Start consultations from arrived patients, document clinical findings, and review consultation history.'
                : 'Clinical consultation oversight across practitioners (read-only audit view).' ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/queue/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-door-open me-1"></i>Today's Queue
        </a>
        <?php if ($isDoctorUser && $ownDoctorId > 0): ?>
            <a href="<?= e(url('modules/prescriptions/index.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-capsule me-1"></i>Prescriptions
            </a>
            <?php if (!empty($doctorPatients)): ?>
                <a href="<?= e(url('modules/consultations/form.php')) ?>" class="btn btn-primary btn-sm">
                    <i class="bi bi-clipboard2-plus me-1"></i>New Consultation
                </a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if ($isDoctorUser && $ownDoctorId <= 0): ?>
    <div class="alert alert-warning small">
        <i class="bi bi-exclamation-triangle me-2"></i>
        Your Doctor profile has not been configured yet. Contact the System Admin to link your practitioner profile.
    </div>
<?php endif; ?>

<!-- Summary KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Total Consultations</div>
                    <div class="fs-4 fw-bold mt-1"><?= e((string) ($summary['total_cnt'] ?? 0)) ?></div>
                </div>
                <span class="kpi-icon bg-teal-soft"><i class="bi bi-clipboard2-pulse"></i></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">In Progress</div>
                    <div class="fs-4 fw-bold mt-1 text-info"><?= e((string) ($summary['in_progress_cnt'] ?? 0)) ?></div>
                </div>
                <span class="kpi-icon bg-info bg-opacity-10 text-info"><i class="bi bi-hourglass-split"></i></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Completed</div>
                    <div class="fs-4 fw-bold mt-1 text-success"><?= e((string) ($summary['completed_cnt'] ?? 0)) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-check2-circle"></i></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold"><?= $isDoctorUser ? 'Arrived / Ready' : 'Completed Today' ?></div>
                    <div class="fs-4 fw-bold mt-1 text-primary-teal">
                        <?= e((string) ($isDoctorUser ? count($arrivedPatients) : ($summary['completed_today_cnt'] ?? 0))) ?>
                    </div>
                </div>
                <span class="kpi-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-person-check"></i></span>
            </div>
        </div>
    </div>
</div>

<?php if ($isDoctorUser): ?>
    <!-- Arrived Patients Ready to Start Consultation -->
    <div class="card-clean p-4 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h3 class="h6 fw-bold mb-0">
                    <i class="bi bi-person-check-fill me-2 text-primary-teal"></i>Arrived &amp; Active Queue Patients
                </h3>
                <div class="text-muted small">Start or continue a clinical consultation directly from checked-in patients.</div>
            </div>
            <span class="badge bg-teal-soft"><?= e((string) count($arrivedPatients)) ?> ready</span>
        </div>

        <?php if (empty($arrivedPatients)): ?>
            <div class="text-muted small py-3 text-center border rounded bg-light">
                <i class="bi bi-calendar2-check me-1"></i>
                No arrived or waiting patients in your queue right now. Patients marked <strong>Arrived</strong> or <strong>Waiting</strong> in the queue appear here automatically.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle small mb-0">
                    <thead>
                        <tr>
                            <th>Token / Ref</th>
                            <th>Patient</th>
                            <th>Visit &amp; Reason</th>
                            <th>Queue Status</th>
                            <th>Consult Status</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($arrivedPatients as $ap): ?>
                            <?php
                            $stMeta = appointment_status_meta($ap['status']);
                            $age    = calculate_age($ap['date_of_birth']);
                            $hasCon = !empty($ap['existing_consultation_id']);
                            ?>
                            <tr>
                                <td>
                                    <?php if (!empty($ap['token_code'])): ?>
                                        <span class="token-pill"><?= e($ap['token_code']) ?></span>
                                    <?php endif; ?>
                                    <div class="font-monospace text-muted mt-1" style="font-size: 0.74rem;"><?= e($ap['appointment_number']) ?></div>
                                </td>
                                <td>
                                    <a href="<?= e(url('modules/patients/view.php?id=' . (int) $ap['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                        <?= e($ap['first_name'] . ' ' . $ap['last_name']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.74rem;">
                                        <?= e($ap['patient_code']) ?> &middot; <?= $age !== null ? e((string) $age . 'y ') : '' ?><?= e(ucfirst($ap['gender'])) ?>
                                    </div>
                                    <?php if (!empty($ap['allergies'])): ?>
                                        <div class="text-danger fw-semibold" style="font-size: 0.72rem;">
                                            <i class="bi bi-exclamation-triangle me-1"></i>Allergy: <?= e($ap['allergies']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?= e($ap['appointment_date']) ?> &middot; <?= e(format_time_12h($ap['appointment_time'])) ?></div>
                                    <div class="text-muted" style="font-size: 0.75rem;"><?= e($ap['reason'] ?: visit_type_label($ap['visit_type'])) ?></div>
                                </td>
                                <td><span class="badge bg-<?= e($stMeta['badge']) ?>"><?= e($stMeta['label']) ?></span></td>
                                <td>
                                    <?php if ($hasCon): ?>
                                        <?php $cm = consultation_status_meta((string) $ap['consultation_status']); ?>
                                        <span class="badge bg-<?= e($cm['badge']) ?>"><?= e($cm['label']) ?></span>
                                        <div class="font-monospace text-muted" style="font-size: 0.72rem;"><?= e($ap['consultation_number']) ?></div>
                                    <?php else: ?>
                                        <span class="badge badge-neutral">Not Started</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <a href="<?= e(url('modules/consultations/form.php?appointment_id=' . (int) $ap['id'])) ?>" class="btn btn-primary btn-sm">
                                        <i class="bi bi-clipboard2-pulse me-1"></i><?= $hasCon ? 'Continue Consultation' : 'Start Consultation' ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- Consultation History & Search Filters -->
<div class="card-clean p-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h3 class="h6 fw-bold mb-0"><i class="bi bi-journal-medical me-2 text-primary-teal"></i>Consultation History</h3>
    </div>

    <form method="get" action="<?= e(url('modules/consultations/index.php')) ?>" class="mb-3">
        <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
        <?php if ($filterPatient > 0): ?>
            <input type="hidden" name="patient_id" value="<?= e((string) $filterPatient) ?>">
        <?php endif; ?>
        <div class="row g-2">
            <div class="col-md-<?= $isDoctorUser ? '6' : '4' ?>">
                <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search CON #, patient, complaint, diagnosis...">
            </div>
            <?php if (!$isDoctorUser): ?>
                <div class="col-md-4">
                    <select name="doctor" class="form-select form-select-sm">
                        <option value="0">All Doctors</option>
                        <?php foreach ($allDoctors as $d): ?>
                            <option value="<?= e((string) $d['id']) ?>" <?= $filterDoctor === (int) $d['id'] ? 'selected' : '' ?>><?= e($d['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-md-<?= $isDoctorUser ? '4' : '3' ?>">
                <select name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <option value="in_progress" <?= $filterStatus === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                    <option value="completed" <?= $filterStatus === 'completed' ? 'selected' : '' ?>>Completed</option>
                </select>
            </div>
            <div class="col-md-<?= $isDoctorUser ? '2' : '1' ?> d-grid">
                <button type="submit" name="date_preset" value="<?= e($dateState['preset']) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-search me-1"></i>Filter</button>
            </div>
        </div>

        <?= render_date_filter_bar([
            'state'      => $dateState,
            'clear_href' => url('modules/consultations/index.php' . ($filterPatient > 0 ? '?patient_id=' . $filterPatient : '')),
            'label'      => 'Consultation Date Range',
        ]) ?>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle small mb-0">
            <thead>
                <tr>
                    <th><?= sort_link('modules/consultations/index.php', 'number', 'Consultation #', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/consultations/index.php', 'patient', 'Patient', $sort, $dir, $queryState) ?></th>
                    <?php if (!$isDoctorUser): ?>
                        <th><?= sort_link('modules/consultations/index.php', 'doctor', 'Doctor', $sort, $dir, $queryState) ?></th>
                    <?php endif; ?>
                    <th>Complaint &amp; Diagnosis</th>
                    <th><?= sort_link('modules/consultations/index.php', 'follow_up', 'Follow-up', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/consultations/index.php', 'status', 'Status', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/consultations/index.php', 'created_at', 'Date', $sort, $dir, $queryState) ?></th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($consultations)): ?>
                    <tr>
                        <td colspan="<?= $isDoctorUser ? '7' : '8' ?>" class="text-center text-muted py-5">
                            <i class="bi bi-clipboard2-pulse fs-2 d-block mb-2 opacity-75"></i>
                            No consultations recorded or matched your filters yet.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($consultations as $c): ?>
                        <?php $cm = consultation_status_meta($c['status']); ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('modules/consultations/view.php?id=' . (int) $c['id'])) ?>" class="font-monospace fw-semibold text-decoration-none">
                                    <?= e($c['consultation_number'] ?: ('CON-' . (int) $c['id'])) ?>
                                </a>
                                <?php if (!empty($c['appointment_number'])): ?>
                                    <div class="text-muted" style="font-size: 0.72rem;">
                                        <?= e($c['appointment_number']) ?>
                                        <?= !empty($c['token_code']) ? ' &middot; ' . e($c['token_code']) : '' ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?= e(url('modules/patients/view.php?id=' . (int) $c['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                    <?= e($c['first_name'] . ' ' . $c['last_name']) ?>
                                </a>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= e($c['patient_code']) ?></div>
                            </td>
                            <?php if (!$isDoctorUser): ?>
                                <td>
                                    <div class="fw-semibold"><?= e($c['doctor_name']) ?></div>
                                    <div class="text-muted" style="font-size: 0.74rem;"><?= e($c['specialization']) ?></div>
                                </td>
                            <?php endif; ?>
                            <td style="max-width: 280px;">
                                <div class="fw-semibold text-truncate" title="<?= e($c['chief_complaint']) ?>"><?= e($c['chief_complaint']) ?></div>
                                <div class="text-muted text-truncate" title="<?= e($c['diagnosis']) ?>" style="font-size: 0.75rem;">
                                    Dx: <?= e($c['diagnosis'] ?: 'Pending') ?>
                                </div>
                            </td>
                            <td class="text-nowrap">
                                <?= !empty($c['follow_up_date']) ? e(date('M j, Y', strtotime($c['follow_up_date']))) : '<span class="text-muted">-</span>' ?>
                            </td>
                            <td>
                                <span class="badge bg-<?= e($cm['badge']) ?>"><?= e($cm['label']) ?></span>
                                <?php if ((int) $c['rx_count'] > 0): ?>
                                    <span class="badge bg-teal-soft ms-1" title="Linked Prescriptions"><i class="bi bi-capsule me-1"></i><?= e((string) $c['rx_count']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-nowrap">
                                <div><?= e(date('M j, Y', strtotime($c['created_at']))) ?></div>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= e(date('h:i A', strtotime($c['created_at']))) ?></div>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php $conId = (int) $c['id']; ?>
                                <?php if ($isDoctorUser): ?>
                                    <?php
                                    $conItems = [
                                        [
                                            'type'       => 'link',
                                            'label'      => 'View Clinical Summary',
                                            'href'       => url('modules/consultations/view.php?id=' . $conId),
                                            'icon'       => 'bi-eye',
                                            'icon_class' => 'text-secondary',
                                        ],
                                        [
                                            'type'       => 'link',
                                            'label'      => 'Edit Consultation',
                                            'href'       => url('modules/consultations/form.php?id=' . $conId),
                                            'icon'       => 'bi-pencil-square',
                                            'icon_class' => 'text-primary',
                                        ],
                                        ['type' => 'divider'],
                                    ];
                                    if (!empty($c['latest_rx_id'])) {
                                        if (is_prescription_editable(['issued_at' => $c['latest_rx_issued_at']])) {
                                            $conItems[] = [
                                                'type'       => 'link',
                                                'label'      => "Edit Today's Prescription",
                                                'href'       => url('modules/prescriptions/create.php?id=' . (int) $c['latest_rx_id']),
                                                'icon'       => 'bi-capsule',
                                                'icon_class' => 'text-success',
                                            ];
                                        } else {
                                            $conItems[] = [
                                                'type'       => 'link',
                                                'label'      => 'View Locked Prescription',
                                                'href'       => url('modules/prescriptions/view.php?id=' . (int) $c['latest_rx_id']),
                                                'icon'       => 'bi-lock',
                                                'icon_class' => 'text-secondary',
                                            ];
                                        }
                                    } else {
                                        $conItems[] = [
                                            'type'       => 'link',
                                            'label'      => 'Write Prescription',
                                            'href'       => url('modules/prescriptions/create.php?consultation_id=' . $conId),
                                            'icon'       => 'bi-capsule',
                                            'icon_class' => 'text-success',
                                        ];
                                    }
                                    echo render_table_actions_dropdown([
                                        'id'              => 'consultActionsBtn' . $conId,
                                        'aria_label'      => 'View all actions for ' . ($c['consultation_number'] ?: ('CON-' . $conId)),
                                        'header_title'    => $c['consultation_number'] ?: ('CON-' . $conId),
                                        'header_subtitle' => $c['first_name'] . ' ' . $c['last_name'],
                                        'items'           => $conItems,
                                    ]);
                                    ?>
                                <?php else: ?>
                                    <a href="<?= e(url('modules/consultations/view.php?id=' . $conId)) ?>" class="btn btn-outline-secondary btn-sm" title="View Clinical Summary">
                                        <i class="bi bi-eye me-1"></i>View
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?= render_pagination('modules/consultations/index.php', $pagination, $queryState) ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
