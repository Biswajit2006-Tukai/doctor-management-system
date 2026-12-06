<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$user = require_role([ROLE_RECEPTIONIST]);
$pdo  = get_db();

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'quick_queue_status') {
        $apptId    = (int) ($_POST['appointment_id'] ?? 0);
        $newStatus = (string) ($_POST['new_status'] ?? '');
        $res       = update_appointment_status($pdo, $apptId, $newStatus, (int) $user['id']);
        if ($res['ok']) {
            $tokenNote = !empty($res['token_code']) ? ' (' . $res['token_code'] . ')' : '';
            set_flash('success', 'Updated status to ' . appointment_status_meta($newStatus)['label'] . $tokenNote . '.');
        } else {
            set_flash('danger', $res['error'] ?? 'Unable to update status.');
        }
        redirect('dashboards/receptionist.php');
    }
}

$metrics = [
    'today_appointments'  => 0,
    'waiting_queue'       => 0,
    'registered_patients' => 0,
    'today_walkins'       => 0,
    'today_collections'   => 0.0,
    'pending_payments'    => 0.0,
    'total_invoices'      => 0,
];
$todayQueue    = [];
$doctorLoad    = [];

try {
    $metrics['today_appointments']  = (int) $pdo->query('SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE()')->fetchColumn();
    $metrics['waiting_queue']       = (int) $pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status IN ('arrived','waiting','checked_in')")->fetchColumn();
    $metrics['registered_patients'] = (int) $pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
    $metrics['today_walkins']       = (int) $pdo->query('SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND is_walk_in = 1')->fetchColumn();
    $metrics['today_collections']   = (float) $pdo->query('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE DATE(paid_at) = CURDATE()')->fetchColumn();
    $metrics['pending_payments']    = (float) $pdo->query("SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM invoices WHERE payment_status IN ('unpaid', 'partial')")->fetchColumn();
    $metrics['total_invoices']      = (int) $pdo->query("SELECT COUNT(*) FROM invoices WHERE payment_status != 'void'")->fetchColumn();

    $todayQueue = $pdo->query(
        "SELECT a.*, p.patient_code, p.first_name, p.last_name, p.phone AS patient_phone, u.full_name AS doctor_name
         FROM appointments a
         INNER JOIN patients p ON p.id = a.patient_id
         INNER JOIN doctors d ON d.id = a.doctor_id
         INNER JOIN users u ON u.id = d.user_id
         WHERE a.appointment_date = CURDATE()
         ORDER BY
            CASE a.status
                WHEN 'in_consultation' THEN 1
                WHEN 'waiting' THEN 2
                WHEN 'arrived' THEN 3
                WHEN 'confirmed' THEN 4
                WHEN 'scheduled' THEN 5
                ELSE 6
            END ASC,
            COALESCE(a.token_number, 999999) ASC,
            a.appointment_time ASC
         LIMIT 15"
    )->fetchAll();

    $doctorLoad = $pdo->query(
        "SELECT u.full_name AS doctor_name,
                COUNT(a.id) AS total_today,
                SUM(CASE WHEN a.status IN ('arrived', 'waiting', 'checked_in') THEN 1 ELSE 0 END) AS waiting_cnt
         FROM doctors d
         INNER JOIN users u ON u.id = d.user_id
         LEFT JOIN appointments a ON a.doctor_id = d.id AND a.appointment_date = CURDATE() AND a.status != 'cancelled'
         WHERE u.status = 'active' AND d.is_available = 1
         GROUP BY d.id, u.full_name
         ORDER BY u.full_name ASC"
    )->fetchAll();
} catch (Throwable $e) {
    app_log_error('RECEPTIONIST_DASHBOARD', $e);
    set_flash('warning', 'Unable to load front-desk statistics right now.');
}

$pageTitle   = 'Receptionist Dashboard';
$activeMenu  = 'dashboard';
$needsCharts = true;
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/receptionist.php')],
    ['label' => 'Front Desk'],
];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Welcome, <?= e($user['full_name']) ?></h2>
        <p class="text-muted small mb-0">
            Front-Desk Operations &amp; Patient Flow &middot; <?= e(date('l, F j, Y')) ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/queue/walkin.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-person-walking me-1"></i>New Walk-In
        </a>
        <a href="<?= e(url('modules/appointments/index.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-calendar-plus me-1"></i>Book Appointment
        </a>
        <a href="<?= e(url('modules/billing/create.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-receipt-cutoff me-1"></i>Create Invoice
        </a>
    </div>
</div>

<!-- KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Today's Visits</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['today_appointments']) ?></div>
                </div>
                <span class="kpi-icon bg-teal-soft"><i class="bi bi-calendar-event"></i></span>
            </div>
            <div class="text-muted small mt-2">Appointments + walk-ins</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Arrived / Waiting</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['waiting_queue']) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-door-open"></i></span>
            </div>
            <div class="text-muted small mt-2">In waiting room</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Registered Patients</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $metrics['registered_patients']) ?></div>
                </div>
                <span class="kpi-icon bg-info bg-opacity-10 text-info"><i class="bi bi-people"></i></span>
            </div>
            <div class="text-muted small mt-2"><a href="<?= e(url('modules/patients/index.php')) ?>" class="text-decoration-none">Open directory &rarr;</a></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Today's Collections</div>
                    <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($metrics['today_collections'])) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-cash-coin"></i></span>
            </div>
            <div class="text-muted small mt-2">
                Pending: <strong class="text-danger"><?= e(format_money($metrics['pending_payments'])) ?></strong> &middot;
                <a href="<?= e(url('modules/billing/index.php')) ?>" class="text-decoration-none"><?= e((string) $metrics['total_invoices']) ?> invoices</a>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card-clean p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-calendar2-week me-2 text-primary-teal"></i>Today's Live Reception Queue</h3>
                <a href="<?= e(url('modules/queue/index.php')) ?>" class="btn btn-outline-secondary btn-sm no-print">Open Full Queue Board</a>
            </div>

            <?php if (empty($todayQueue)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="bi bi-clipboard2-check fs-1 d-block mb-3 text-primary-teal opacity-75"></i>
                    <p class="fw-semibold mb-1">No Visits Scheduled or Checked-In Today</p>
                    <p class="small mb-0">Book an appointment or register a walk-in patient to populate today's queue.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead>
                            <tr>
                                <th>Token</th>
                                <th>Patient</th>
                                <th>Doctor</th>
                                <th>Time</th>
                                <th>Status</th>
                                <th class="text-end no-print">Quick Controls</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($todayQueue as $q): ?>
                                <?php $meta = appointment_status_meta($q['status']); ?>
                                <tr>
                                    <td>
                                        <?= !empty($q['token_code'])
                                            ? '<span class="token-pill">' . e($q['token_code']) . '</span>'
                                            : '<span class="badge badge-neutral">--</span>' ?>
                                    </td>
                                    <td>
                                        <a href="<?= e(url('modules/patients/view.php?id=' . (int) $q['patient_id'])) ?>" class="fw-semibold text-decoration-none">
                                            <?= e($q['first_name'] . ' ' . $q['last_name']) ?>
                                        </a>
                                        <div class="text-muted" style="font-size: 0.74rem;"><?= e($q['patient_code']) ?></div>
                                    </td>
                                    <td><?= e($q['doctor_name']) ?></td>
                                    <td class="text-nowrap"><?= e(format_time_12h($q['appointment_time'])) ?></td>
                                    <td><span class="badge bg-<?= e($meta['badge']) ?>"><?= e($meta['label']) ?></span></td>
                                    <td class="text-end text-nowrap no-print">
                                        <?php foreach (['arrived' => 'Arrived', 'waiting' => 'Wait', 'in_consultation' => 'Consult', 'completed' => 'Done', 'no_show' => 'No-show'] as $st => $lbl): ?>
                                            <?php if ($q['status'] === $st) continue; ?>
                                            <form
                                                method="post"
                                                action="<?= e(url('dashboards/receptionist.php')) ?>"
                                                class="d-inline"
                                                <?= $st === 'no_show' ? 'data-confirm="Mark this patient as No-show?" data-confirm-variant="danger"' : '' ?>
                                            >
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="quick_queue_status">
                                                <input type="hidden" name="appointment_id" value="<?= e((string) $q['id']) ?>">
                                                <input type="hidden" name="new_status" value="<?= e($st) ?>">
                                                <button type="submit" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size: 0.75rem;">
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
    </div>

    <div class="col-lg-4">
        <div class="card-clean p-4 mb-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-lightning-charge me-2 text-primary-teal"></i>Reception Controls</h3>
            <div class="d-grid gap-2">
                <a href="<?= e(url('modules/patients/index.php')) ?>" class="btn btn-outline-primary text-start d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-person-plus me-2"></i>Register / Search Patient</span>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <a href="<?= e(url('modules/appointments/index.php')) ?>" class="btn btn-outline-primary text-start d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-calendar-plus me-2"></i>Book Appointment</span>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <a href="<?= e(url('modules/queue/walkin.php')) ?>" class="btn btn-outline-primary text-start d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-person-walking me-2"></i>Walk-In &amp; Token Issue</span>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <a href="<?= e(url('modules/queue/index.php')) ?>" class="btn btn-outline-primary text-start d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-door-open me-2"></i>Reception Queue Board</span>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <a href="<?= e(url('modules/billing/create.php')) ?>" class="btn btn-outline-primary text-start d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-receipt-cutoff me-2"></i>Create Patient Invoice</span>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <a href="<?= e(url('modules/billing/index.php')) ?>" class="btn btn-outline-primary text-start d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-wallet2 me-2"></i>Billing &amp; Cash/UPI Counter</span>
                    <i class="bi bi-chevron-right"></i>
                </a>
            </div>
        </div>

        <div class="card-clean p-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-bar-chart me-2 text-primary-teal"></i>Today's Load by Doctor</h3>
            <?php if (empty($doctorLoad)): ?>
                <p class="small text-muted mb-0">No active doctors configured.</p>
            <?php else: ?>
                <div class="chart-container" style="height: 185px;">
                    <canvas id="receptionDoctorLoadChart" aria-label="Doctor Load Today" role="img"></canvas>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!empty($doctorLoad)): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (typeof Chart === 'undefined') return;
    const canvas = document.getElementById('receptionDoctorLoadChart');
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
        type: 'bar',
        data: {
            labels: <?= json_encode(array_column($doctorLoad, 'doctor_name'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            datasets: [
                {
                    label: 'Total Today',
                    data: <?= json_encode(array_map('intval', array_column($doctorLoad, 'total_today')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    backgroundColor: '#0f4c81',
                    borderRadius: 5
                },
                {
                    label: 'Waiting',
                    data: <?= json_encode(array_map('intval', array_column($doctorLoad, 'waiting_cnt')), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    backgroundColor: '#38bdf8',
                    borderRadius: 5
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom', labels: { color: pal.text, boxWidth: 10 } } },
            scales: {
                x: { ticks: { color: pal.text }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { precision: 0, color: pal.text }, grid: { color: pal.grid } }
            }
        }
    });

    document.addEventListener('dpms:themechange', () => {
        const nextPal = getPalette();
        chart.options.plugins.legend.labels.color = nextPal.text;
        chart.options.scales.x.ticks.color = nextPal.text;
        chart.options.scales.y.ticks.color = nextPal.text;
        chart.options.scales.y.grid.color = nextPal.grid;
        chart.update();
    });
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
