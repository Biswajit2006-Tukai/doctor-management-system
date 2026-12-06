<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$user = require_role([ROLE_DOCTOR]);
$pdo  = get_db();

$doctorProfile = null;
$metrics       = [
    'today_queue'     => 0,
    'waiting'         => 0,
    'in_consultation' => 0,
    'completed_today' => 0,
];
$todayQueue   = [];
$trendLabels  = [];
$trendCounts  = [];
$activeShifts = 0;

try {
    $docStmt = $pdo->prepare('SELECT * FROM doctors WHERE user_id = ? LIMIT 1');
    $docStmt->execute([(int) $user['id']]);
    $doctorProfile = $docStmt->fetch() ?: null;

    if ($doctorProfile !== null) {
        $docId = (int) $doctorProfile['id'];

        if (is_post()) {
            require_valid_csrf();
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'doctor_queue_status') {
                $apptId    = (int) ($_POST['appointment_id'] ?? 0);
                $newStatus = (string) ($_POST['new_status'] ?? '');
                $res       = update_appointment_status($pdo, $apptId, $newStatus, (int) $user['id'], $docId);
                if ($res['ok']) {
                    set_flash('success', 'Patient visit updated to ' . appointment_status_meta($newStatus)['label'] . '.');
                } else {
                    set_flash('danger', $res['error'] ?? 'Could not update status.');
                }
                redirect('dashboards/doctor.php');
            }
        }

        $qStmt = $pdo->prepare("SELECT a.*, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.phone AS patient_phone,
                                       c.id AS consultation_id, c.status AS consultation_status
                                FROM appointments a
                                INNER JOIN patients p ON p.id = a.patient_id
                                LEFT JOIN consultations c ON c.appointment_id = a.id
                                WHERE a.doctor_id = ? AND a.appointment_date = CURDATE()
                                ORDER BY
                                  CASE a.status
                                    WHEN 'in_consultation' THEN 1
                                    WHEN 'in_progress' THEN 1
                                    WHEN 'waiting' THEN 2
                                    WHEN 'checked_in' THEN 2
                                    WHEN 'arrived' THEN 3
                                    WHEN 'confirmed' THEN 4
                                    WHEN 'scheduled' THEN 5
                                    ELSE 6
                                  END ASC,
                                  COALESCE(a.token_number, 999999) ASC,
                                  a.appointment_time ASC");
        $qStmt->execute([$docId]);
        $todayQueue = $qStmt->fetchAll();

        foreach ($todayQueue as $row) {
            $metrics['today_queue']++;
            if (in_array($row['status'], ['arrived', 'waiting', 'checked_in'], true)) {
                $metrics['waiting']++;
            } elseif (in_array($row['status'], ['in_consultation', 'in_progress'], true)) {
                $metrics['in_consultation']++;
            } elseif ($row['status'] === 'completed') {
                $metrics['completed_today']++;
            }
        }

        $shiftStmt = $pdo->prepare('SELECT COUNT(*) FROM doctor_schedules WHERE doctor_id = ? AND is_active = 1');
        $shiftStmt->execute([$docId]);
        $activeShifts = (int) $shiftStmt->fetchColumn();

        // Real 7-day workload for this doctor
        $trendStmt = $pdo->prepare(
            "SELECT appointment_date, COUNT(*) AS cnt
             FROM appointments
             WHERE doctor_id = ?
               AND status != 'cancelled'
               AND appointment_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND CURDATE()
             GROUP BY appointment_date"
        );
        $trendStmt->execute([$docId]);
        $byDate = [];
        foreach ($trendStmt->fetchAll() as $r) {
            $byDate[$r['appointment_date']] = (int) $r['cnt'];
        }
        for ($i = 6; $i >= 0; $i--) {
            $d             = date('Y-m-d', strtotime("-{$i} days"));
            $trendLabels[] = date('M j', strtotime($d));
            $trendCounts[] = $byDate[$d] ?? 0;
        }
    }
} catch (Throwable $e) {
    app_log_error('DOCTOR_DASHBOARD', $e);
    set_flash('warning', 'Unable to load clinical dashboard metrics right now.');
}

$pageTitle   = 'Doctor Dashboard';
$activeMenu  = 'dashboard';
$needsCharts = true;
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/doctor.php')],
    ['label' => 'Clinical Workspace'],
];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Good day, <?= e($user['full_name']) ?></h2>
        <p class="text-muted small mb-0">
            Clinical Workspace &middot;
            <?= e($doctorProfile['specialization'] ?? 'Practitioner') ?>
            <?php if (!empty($doctorProfile['room_number'])): ?>
                &middot; <?= e($doctorProfile['room_number']) ?>
            <?php endif; ?>
        </p>
    </div>
    <div class="d-flex align-items-center gap-2 no-print">
        <a href="<?= e(url('modules/consultations/index.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-clipboard2-pulse me-1"></i>Consultations
        </a>
        <a href="<?= e(url('modules/prescriptions/create.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-capsule me-1"></i>New Prescription
        </a>
        <a href="<?= e(url('modules/doctors/schedules.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-clock-history me-1"></i>My Availability (<?= e((string) $activeShifts) ?> shifts)
        </a>
        <span class="badge <?= ($doctorProfile === null || !empty($doctorProfile['is_available'])) ? 'badge-status-active' : 'badge-status-inactive' ?> px-3 py-2">
            <i class="bi bi-circle-fill me-1" style="font-size: 0.55rem;"></i>
            <?= ($doctorProfile === null || !empty($doctorProfile['is_available'])) ? 'Available' : 'Disabled' ?>
        </span>
    </div>
</div>

<!-- KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Today's Total Queue</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['today_queue']) ?></div>
                </div>
                <span class="kpi-icon bg-teal-soft"><i class="bi bi-calendar2-check"></i></span>
            </div>
            <div class="text-muted small mt-2">Appointments &amp; walk-ins</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Arrived / Waiting</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['waiting']) ?></div>
                </div>
                <span class="kpi-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-hourglass-split"></i></span>
            </div>
            <div class="text-muted small mt-2">Ready for consultation</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">In Consultation</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['in_consultation']) ?></div>
                </div>
                <span class="kpi-icon bg-info bg-opacity-10 text-info"><i class="bi bi-clipboard2-pulse"></i></span>
            </div>
            <div class="text-muted small mt-2">Currently active</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Completed Today</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['completed_today']) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-check2-circle"></i></span>
            </div>
            <div class="text-muted small mt-2">Visits finalized today</div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card-clean p-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-list-check me-2 text-primary-teal"></i>Today's Patient Queue (<?= e(date('M j, Y')) ?>)</h3>
                <a href="<?= e(url('modules/queue/index.php')) ?>" class="btn btn-outline-secondary btn-sm no-print">Full Queue View</a>
            </div>

            <?php if (empty($todayQueue)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="bi bi-calendar2-pulse fs-1 d-block mb-3 text-primary-teal opacity-75"></i>
                    <p class="fw-semibold mb-1">No Appointments or Walk-Ins Today</p>
                    <p class="small mb-0">Checked-in and scheduled patients assigned to you for today will appear here.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead>
                            <tr>
                                <th>Token</th>
                                <th>Patient</th>
                                <th>Time / Type</th>
                                <th>Status</th>
                                <th class="text-end no-print">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($todayQueue as $q): ?>
                                <?php
                                $meta = appointment_status_meta($q['status']);
                                $age  = calculate_age($q['date_of_birth']);
                                ?>
                                <tr>
                                    <td>
                                        <?php if (!empty($q['token_code'])): ?>
                                            <span class="token-pill"><?= e($q['token_code']) ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-neutral">Scheduled</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="<?= e(url('modules/patients/view.php?id=' . (int) $q['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                            <?= e($q['first_name'] . ' ' . $q['last_name']) ?>
                                        </a>
                                        <div class="text-muted" style="font-size: 0.75rem;">
                                            <?= e($q['patient_code']) ?> &middot; <?= $age !== null ? e((string) $age . 'y ') : '' ?><?= e(ucfirst($q['gender'])) ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div><?= e(format_time_12h($q['appointment_time'])) ?></div>
                                        <div class="text-muted" style="font-size: 0.75rem;">
                                            <?= (int) $q['is_walk_in'] === 1 ? 'Walk-In' : e(visit_type_label($q['visit_type'])) ?>
                                        </div>
                                    </td>
                                    <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                                    <td class="text-end text-nowrap no-print">
                                        <?php if ($q['status'] !== 'cancelled'): ?>
                                            <a href="<?= e(url('modules/consultations/form.php?appointment_id=' . (int) $q['id'])) ?>" class="btn btn-primary btn-sm mb-1" title="<?= !empty($q['consultation_id']) ? 'Open Consultation' : 'Start Consultation' ?>">
                                                <i class="bi bi-clipboard2-pulse me-1"></i><?= !empty($q['consultation_id']) ? 'Open Consult' : 'Consult' ?>
                                            </a>
                                        <?php endif; ?>
                                        <?php foreach (['in_consultation' => 'Start', 'completed' => 'Complete', 'no_show' => 'No-show'] as $st => $lbl): ?>
                                            <?php if ($q['status'] === $st) continue; ?>
                                            <form
                                                method="post"
                                                action="<?= e(url('dashboards/doctor.php')) ?>"
                                                class="d-inline"
                                                <?= $st === 'no_show' ? 'data-confirm="Mark this patient as No-show?" data-confirm-variant="danger"' : '' ?>
                                            >
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="doctor_queue_status">
                                                <input type="hidden" name="appointment_id" value="<?= e((string) $q['id']) ?>">
                                                <input type="hidden" name="new_status" value="<?= e($st) ?>">
                                                <button type="submit" class="btn btn-outline-<?= $st === 'completed' ? 'success' : ($st === 'no_show' ? 'danger' : 'primary') ?> btn-sm">
                                                    <?= e($lbl) ?>
                                                </button>
                                            </form>
                                        <?php endforeach; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card-clean p-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-graph-up me-2 text-primary-teal"></i>My 7-Day Patient Volume</h3>
            <div class="chart-container" style="height: 190px;">
                <canvas id="doctorVisitsChart" aria-label="Doctor 7-Day Visit Volume" role="img"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-person-badge me-2 text-primary-teal"></i>Practitioner Profile</h3>
            <?php if ($doctorProfile !== null): ?>
                <dl class="row small mb-4">
                    <dt class="col-5 text-muted">Specialization</dt>
                    <dd class="col-7"><?= e($doctorProfile['specialization']) ?></dd>
                    <dt class="col-5 text-muted">License No.</dt>
                    <dd class="col-7"><code><?= e($doctorProfile['license_number']) ?></code></dd>
                    <dt class="col-5 text-muted">Qualification</dt>
                    <dd class="col-7"><?= e($doctorProfile['qualification'] ?: 'Not set') ?></dd>
                    <dt class="col-5 text-muted">Experience</dt>
                    <dd class="col-7"><?= e((string) ($doctorProfile['experience_years'] ?? 0)) ?> years</dd>
                    <dt class="col-5 text-muted">Consult Fee</dt>
                    <dd class="col-7"><?= e(format_money($doctorProfile['consultation_fee'])) ?></dd>
                    <dt class="col-5 text-muted">Room</dt>
                    <dd class="col-7"><?= e($doctorProfile['room_number'] ?: 'Unassigned') ?></dd>
                    <dt class="col-5 text-muted">Weekly Shifts</dt>
                    <dd class="col-7"><?= e((string) $activeShifts) ?> active windows</dd>
                </dl>
                <div class="d-grid gap-2 no-print">
                    <a href="<?= e(url('modules/consultations/index.php')) ?>" class="btn btn-primary btn-sm">
                        <i class="bi bi-clipboard2-pulse me-1"></i>Consultations Workspace
                    </a>
                    <a href="<?= e(url('modules/prescriptions/index.php')) ?>" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-capsule me-1"></i>Electronic Prescriptions
                    </a>
                    <a href="<?= e(url('modules/doctors/schedules.php')) ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-calendar-week me-1"></i>Configure Weekly Schedule
                    </a>
                    <a href="<?= e(url('modules/appointments/index.php')) ?>" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-calendar2-week me-1"></i>View My Appointments
                    </a>
                </div>
            <?php else: ?>
                <p class="small text-muted mb-0">
                    Your Doctor profile has not been linked yet. Contact the System Admin to configure your specialization and schedule.
                </p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($doctorProfile !== null): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (typeof Chart === 'undefined') return;
    const canvas = document.getElementById('doctorVisitsChart');
    if (!canvas) return;

    const getPalette = () => {
        const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        return {
            text: isDark ? '#cbd5e1' : '#475569',
            grid: isDark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)'
        };
    };

    const pal = getPalette();
    const chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels: <?= json_encode($trendLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            datasets: [{
                label: 'Visits',
                data: <?= json_encode($trendCounts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                borderColor: '#0284c7',
                backgroundColor: 'rgba(56, 189, 248, 0.20)',
                fill: true,
                tension: 0.35,
                pointRadius: 4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                x: { ticks: { color: pal.text }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { precision: 0, color: pal.text }, grid: { color: pal.grid } }
            }
        }
    });

    document.addEventListener('dpms:themechange', () => {
        const nextPal = getPalette();
        chart.options.scales.x.ticks.color = nextPal.text;
        chart.options.scales.y.ticks.color = nextPal.text;
        chart.options.scales.y.grid.color = nextPal.grid;
        chart.update();
    });
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
