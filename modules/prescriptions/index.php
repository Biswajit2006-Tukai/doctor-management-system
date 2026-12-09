<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_DOCTOR, ROLE_ADMIN]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$ownDoctorId  = 0;

if ($isDoctorUser) {
    $docProfile  = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
    $ownDoctorId = $docProfile ? (int) $docProfile['id'] : 0;
}

$search        = trim((string) ($_GET['q'] ?? ''));
$filterDoctor  = $isDoctorUser ? $ownDoctorId : (int) ($_GET['doctor'] ?? 0);
$filterPatient = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
$dateState     = resolve_date_filter($_GET, 'all');

$sortMap = [
    'rx_number' => 'rx.prescription_number',
    'patient'   => 'p.last_name',
    'doctor'    => 'du.full_name',
    'issued_at' => 'rx.issued_at',
];
$sort = (string) ($_GET['sort'] ?? 'issued_at');
if (!isset($sortMap[$sort])) {
    $sort = 'issued_at';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($isDoctorUser) {
    $whereSql .= ' AND rx.doctor_id = ?';
    $params[] = $ownDoctorId;
} elseif ($filterDoctor > 0) {
    $whereSql .= ' AND rx.doctor_id = ?';
    $params[] = $filterDoctor;
}

if ($filterPatient > 0) {
    $whereSql .= ' AND rx.patient_id = ?';
    $params[] = $filterPatient;
}

if ($search !== '') {
    $whereSql .= ' AND (rx.prescription_number LIKE ? OR p.patient_code LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR CONCAT(p.first_name, " ", p.last_name) LIKE ? OR rx.diagnosis_summary LIKE ? OR c.consultation_number LIKE ? OR EXISTS (SELECT 1 FROM prescription_items pi2 WHERE pi2.prescription_id = rx.id AND pi2.medication_name LIKE ?))';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
}

date_filter_apply_sql('rx.issued_at', $dateState, 'datetime', $whereSql, $params);

$todayDate     = prescription_today_date();
$todayEndDate  = (new DateTimeImmutable($todayDate, app_timezone()))->add(new DateInterval('P1D'))->format('Y-m-d');
$summaryStmt   = $pdo->prepare(
    'SELECT COUNT(*) AS total_cnt,
            SUM(CASE WHEN rx.issued_at >= ? AND rx.issued_at < ? THEN 1 ELSE 0 END) AS today_cnt,
            SUM(CASE WHEN rx.consultation_id IS NOT NULL THEN 1 ELSE 0 END) AS linked_cnt
     FROM prescriptions rx
     INNER JOIN patients p ON p.id = rx.patient_id
     LEFT JOIN consultations c ON c.id = rx.consultation_id' . $whereSql
);
$summaryStmt->execute(array_merge([$todayDate . ' 00:00:00', $todayEndDate . ' 00:00:00'], $params));
$summary = $summaryStmt->fetch() ?: ['total_cnt' => 0, 'today_cnt' => 0, 'linked_cnt' => 0];

$pagination = paginate_params((int) $summary['total_cnt'], 20);

$sql = 'SELECT rx.*, p.patient_code, p.first_name, p.last_name,
               du.full_name AS doctor_name, d.specialization,
               c.consultation_number,
               (SELECT COUNT(*) FROM prescription_items pi WHERE pi.prescription_id = rx.id) AS item_count,
               (SELECT GROUP_CONCAT(pi.medication_name ORDER BY pi.id ASC SEPARATOR ", ") FROM prescription_items pi WHERE pi.prescription_id = rx.id) AS medicines_preview
        FROM prescriptions rx
        INNER JOIN patients p ON p.id = rx.patient_id
        INNER JOIN doctors d ON d.id = rx.doctor_id
        INNER JOIN users du ON du.id = d.user_id
        LEFT JOIN consultations c ON c.id = rx.consultation_id'
    . $whereSql
    . sprintf(' ORDER BY %s %s, rx.id DESC LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$prescriptions = $stmt->fetchAll();

$allDoctors = !$isDoctorUser ? get_doctors_list($pdo, false) : [];

$queryState = array_merge(
    [
        'q'          => $search,
        'doctor'     => $filterDoctor,
        'patient_id' => $filterPatient,
        'sort'       => $sort,
        'dir'        => $dir,
        'per_page'   => $pagination['per_page'],
    ],
    date_filter_query_params($dateState)
);

$pageTitle   = 'Electronic Prescriptions';
$activeMenu  = 'prescriptions';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($currentUser['role_slug']))],
    ['label' => 'Prescriptions'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Electronic Prescriptions</h2>
        <p class="text-muted small mb-0">
            <?= $isDoctorUser
                ? 'Issue multi-medicine prescriptions, link clinical consultations, and print or download PDF copies.'
                : 'Audit issued electronic prescriptions across practitioners (read-only view).' ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/consultations/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-clipboard2-pulse me-1"></i>Consultations
        </a>
        <?php if ($isDoctorUser && $ownDoctorId > 0): ?>
            <a href="<?= e(url('modules/prescriptions/library.php')) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-journal-medical me-1"></i>My Medicine Library
            </a>
            <a href="<?= e(url('modules/prescriptions/create.php')) ?>" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-circle me-1"></i>Create Prescription
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Summary KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Total Prescriptions</div>
                    <div class="fs-4 fw-bold mt-1"><?= e((string) ($summary['total_cnt'] ?? 0)) ?></div>
                </div>
                <span class="kpi-icon bg-teal-soft"><i class="bi bi-capsule"></i></span>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Issued Today</div>
                    <div class="fs-4 fw-bold mt-1 text-primary-teal"><?= e((string) ($summary['today_cnt'] ?? 0)) ?></div>
                </div>
                <span class="kpi-icon bg-info bg-opacity-10 text-info"><i class="bi bi-calendar-check"></i></span>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="kpi-card py-3">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Linked to Consultations</div>
                    <div class="fs-4 fw-bold mt-1 text-success"><?= e((string) ($summary['linked_cnt'] ?? 0)) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-link-45deg"></i></span>
            </div>
        </div>
    </div>
</div>

<div class="card-clean p-4">
    <form method="get" action="<?= e(url('modules/prescriptions/index.php')) ?>" class="mb-3">
        <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
        <?php if ($filterPatient > 0): ?>
            <input type="hidden" name="patient_id" value="<?= e((string) $filterPatient) ?>">
        <?php endif; ?>
        <div class="row g-2">
            <div class="col-md-<?= $isDoctorUser ? '10' : '6' ?>">
                <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search Rx #, patient, medicine name, diagnosis...">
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
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" name="date_preset" value="<?= e($dateState['preset']) ?>" class="btn btn-outline-secondary btn-sm flex-fill"><i class="bi bi-search me-1"></i>Filter</button>
            </div>
        </div>

        <?= render_date_filter_bar([
            'state'      => $dateState,
            'clear_href' => url('modules/prescriptions/index.php' . ($filterPatient > 0 ? '?patient_id=' . $filterPatient : '')),
            'label'      => 'Prescription Issued Date Range',
        ]) ?>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle small mb-0">
            <thead>
                <tr>
                    <th><?= sort_link('modules/prescriptions/index.php', 'rx_number', 'Rx #', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/prescriptions/index.php', 'patient', 'Patient', $sort, $dir, $queryState) ?></th>
                    <?php if (!$isDoctorUser): ?>
                        <th><?= sort_link('modules/prescriptions/index.php', 'doctor', 'Doctor', $sort, $dir, $queryState) ?></th>
                    <?php endif; ?>
                    <th>Consultation &amp; Diagnosis</th>
                    <th>Medications</th>
                    <th><?= sort_link('modules/prescriptions/index.php', 'issued_at', 'Issued', $sort, $dir, $queryState) ?></th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($prescriptions)): ?>
                    <tr>
                        <td colspan="<?= $isDoctorUser ? '7' : '8' ?>" class="text-center text-muted py-5">
                            <i class="bi bi-capsule fs-2 d-block mb-2 opacity-75"></i>
                            No electronic prescriptions found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($prescriptions as $rx): ?>
                        <?php $lockMeta = prescription_lock_meta($rx); ?>
                        <tr>
                            <td>
                                <a href="<?= e(url('modules/prescriptions/view.php?id=' . (int) $rx['id'])) ?>" class="font-monospace fw-semibold text-decoration-none">
                                    <?= e($rx['prescription_number']) ?>
                                </a>
                            </td>
                            <td>
                                <a href="<?= e(url('modules/patients/view.php?id=' . (int) $rx['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                    <?= e($rx['first_name'] . ' ' . $rx['last_name']) ?>
                                </a>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= e($rx['patient_code']) ?></div>
                            </td>
                            <?php if (!$isDoctorUser): ?>
                                <td>
                                    <div class="fw-semibold"><?= e($rx['doctor_name']) ?></div>
                                    <div class="text-muted" style="font-size: 0.74rem;"><?= e($rx['specialization']) ?></div>
                                </td>
                            <?php endif; ?>
                            <td style="max-width: 240px;">
                                <?php if (!empty($rx['consultation_number'])): ?>
                                    <a href="<?= e(url('modules/consultations/view.php?id=' . (int) $rx['consultation_id'])) ?>" class="font-monospace text-decoration-none">
                                        <?= e($rx['consultation_number']) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted">Direct Rx</span>
                                <?php endif; ?>
                                <?php if (!empty($rx['diagnosis_summary'])): ?>
                                    <div class="text-muted text-truncate" title="<?= e($rx['diagnosis_summary']) ?>" style="font-size: 0.75rem;">
                                        <?= e($rx['diagnosis_summary']) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="max-width: 260px;">
                                <span class="badge bg-teal-soft me-1"><?= e((string) $rx['item_count']) ?> items</span>
                                <div class="text-muted text-truncate mt-1" title="<?= e($rx['medicines_preview'] ?? '') ?>" style="font-size: 0.75rem;">
                                    <?= e($rx['medicines_preview'] ?: '-') ?>
                                </div>
                            </td>
                            <td class="text-nowrap">
                                <div><?= e(date('M j, Y', strtotime($rx['issued_at']))) ?></div>
                                <div class="text-muted" style="font-size: 0.74rem;"><?= e(date('h:i A', strtotime($rx['issued_at']))) ?></div>
                            </td>
                            <td class="text-nowrap">
                                <span class="badge bg-<?= e($lockMeta['badge']) ?>">
                                    <i class="bi <?= e($lockMeta['icon']) ?> me-1" aria-hidden="true"></i><?= e($lockMeta['label']) ?>
                                </span>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php
                                $rxId    = (int) $rx['id'];
                                $rxItems = [
                                    [
                                        'type'       => 'link',
                                        'label'      => 'View & Print',
                                        'href'       => url('modules/prescriptions/view.php?id=' . $rxId),
                                        'icon'       => 'bi-printer',
                                        'icon_class' => 'text-secondary',
                                    ],
                                    [
                                        'type'       => 'link',
                                        'label'      => 'Download PDF',
                                        'href'       => url('modules/prescriptions/pdf.php?id=' . $rxId),
                                        'icon'       => 'bi-file-earmark-pdf',
                                        'icon_class' => 'text-danger',
                                    ],
                                ];
                                if ($isDoctorUser && $lockMeta['editable']) {
                                    $rxItems[] = ['type' => 'divider'];
                                    $rxItems[] = [
                                        'type'       => 'link',
                                        'label'      => 'Edit Prescription',
                                        'href'       => url('modules/prescriptions/create.php?id=' . $rxId),
                                        'icon'       => 'bi-pencil-square',
                                        'icon_class' => 'text-primary',
                                        'badge'      => ['text' => 'Today', 'class' => 'bg-status-editable'],
                                    ];
                                }
                                echo render_table_actions_dropdown([
                                    'id'              => 'rxActionsBtn' . $rxId,
                                    'aria_label'      => 'View all actions for ' . $rx['prescription_number'],
                                    'header_title'    => $rx['prescription_number'],
                                    'header_subtitle' => $rx['first_name'] . ' ' . $rx['last_name'],
                                    'items'           => $rxItems,
                                ]);
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?= render_pagination('modules/prescriptions/index.php', $pagination, $queryState) ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
