<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$user = require_role([ROLE_ADMIN]);

$stats = [
    'total_users'        => 0,
    'active_users'       => 0,
    'active_doctors'     => 0,
    'total_patients'     => 0,
    'today_appointments' => 0,
    'today_walkins'      => 0,
    'today_completed'    => 0,
    'total_revenue'      => 0.0,
    'today_collections'  => 0.0,
    'pending_payments'   => 0.0,
    'total_invoices'     => 0,
];
$recentLogs    = [];
$roleSummary   = [];
$trendLabels   = [];
$trendBooked   = [];
$trendWalkIns  = [];
$revTrend      = [];
$todayStatuses = [];

try {
    $pdo = get_db();

    $stats['total_users']        = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $stats['active_users']       = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();
    $stats['active_doctors']     = (int) $pdo->query("SELECT COUNT(*) FROM doctors d INNER JOIN users u ON u.id = d.user_id WHERE u.status = 'active' AND d.is_available = 1")->fetchColumn();
    $stats['total_patients']     = (int) $pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
    $stats['today_appointments'] = (int) $pdo->query('SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE()')->fetchColumn();
    $stats['today_walkins']      = (int) $pdo->query('SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND is_walk_in = 1')->fetchColumn();
    $stats['today_completed']    = (int) $pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date = CURDATE() AND status = 'completed'")->fetchColumn();

    $stats['total_revenue']     = (float) $pdo->query('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments')->fetchColumn();
    $stats['today_collections'] = (float) $pdo->query('SELECT COALESCE(SUM(amount), 0) FROM invoice_payments WHERE DATE(paid_at) = CURDATE()')->fetchColumn();
    $stats['pending_payments']  = (float) $pdo->query("SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM invoices WHERE payment_status IN ('unpaid', 'partial')")->fetchColumn();
    $stats['total_invoices']    = (int) $pdo->query("SELECT COUNT(*) FROM invoices WHERE payment_status != 'void'")->fetchColumn();

    $roleSummary = $pdo->query(
        'SELECT r.name, r.slug, COUNT(u.id) AS user_count
         FROM roles r
         LEFT JOIN users u ON u.role_id = r.id
         GROUP BY r.id, r.name, r.slug
         ORDER BY r.id ASC'
    )->fetchAll();

    // Real 7-day visit trend (Appointments vs Walk-Ins)
    $trendStmt = $pdo->query(
        'SELECT appointment_date,
                SUM(CASE WHEN is_walk_in = 0 THEN 1 ELSE 0 END) AS booked_cnt,
                SUM(CASE WHEN is_walk_in = 1 THEN 1 ELSE 0 END) AS walkin_cnt
         FROM appointments
         WHERE appointment_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND CURDATE()
         GROUP BY appointment_date
         ORDER BY appointment_date ASC'
    );
    $byDate = [];
    foreach ($trendStmt->fetchAll() as $row) {
        $byDate[$row['appointment_date']] = $row;
    }

    // Real 7-day collections trend
    $revStmt = $pdo->query(
        'SELECT DATE(paid_at) AS pay_date, COALESCE(SUM(amount), 0) AS collected
         FROM invoice_payments
         WHERE DATE(paid_at) BETWEEN DATE_SUB(CURDATE(), INTERVAL 6 DAY) AND CURDATE()
         GROUP BY DATE(paid_at)'
    );
    $revByDate = [];
    foreach ($revStmt->fetchAll() as $rRow) {
        $revByDate[$rRow['pay_date']] = (float) $rRow['collected'];
    }

    for ($i = 6; $i >= 0; $i--) {
        $d              = date('Y-m-d', strtotime("-{$i} days"));
        $trendLabels[]  = date('M j', strtotime($d));
        $trendBooked[]  = isset($byDate[$d]) ? (int) $byDate[$d]['booked_cnt'] : 0;
        $trendWalkIns[] = isset($byDate[$d]) ? (int) $byDate[$d]['walkin_cnt'] : 0;
        $revTrend[]     = $revByDate[$d] ?? 0.0;
    }

    // Real today status distribution
    $statusStmt = $pdo->query(
        'SELECT status, COUNT(*) AS cnt FROM appointments WHERE appointment_date = CURDATE() GROUP BY status'
    );
    foreach ($statusStmt->fetchAll() as $stRow) {
        $todayStatuses[$stRow['status']] = (int) $stRow['cnt'];
    }

    $recentLogs = $pdo->query(
        'SELECT a.id, a.action, a.entity_type, a.details, a.ip_address, a.created_at, u.username
         FROM audit_logs a
         LEFT JOIN users u ON u.id = a.user_id
         ORDER BY a.id DESC
         LIMIT 10'
    )->fetchAll();
} catch (Throwable $e) {
    app_log_error('ADMIN_DASHBOARD', $e);
    set_flash('warning', 'Unable to load some dashboard statistics right now.');
}

$pageTitle   = 'System Admin Dashboard';
$activeMenu  = 'dashboard';
$needsCharts = true;
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/admin.php')],
    ['label' => 'Overview'],
];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Welcome, <?= e($user['full_name']) ?></h2>
        <p class="text-muted small mb-0">
            Practice Operations, Staff Governance &amp; Security Overview
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/staff/index.php')) ?>" class="btn btn-primary btn-sm">
            <i class="bi bi-people me-1"></i>Staff &amp; Roles
        </a>
        <a href="<?= e(url('modules/billing/create.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-receipt-cutoff me-1"></i>New Invoice
        </a>
        <a href="<?= e(url('modules/billing/reports.php')) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-graph-up-arrow me-1"></i>Reports
        </a>
        <a href="<?= e(url('setup.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-database-check me-1"></i>Verify Schema
        </a>
    </div>
</div>

<!-- KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Staff Accounts</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $stats['total_users']) ?></div>
                </div>
                <span class="kpi-icon bg-teal-soft"><i class="bi bi-people"></i></span>
            </div>
            <div class="text-muted small mt-2"><?= e((string) $stats['active_users']) ?> active accounts</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Enabled Doctors</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $stats['active_doctors']) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-heart-pulse"></i></span>
            </div>
            <div class="text-muted small mt-2"><a href="<?= e(url('modules/doctors/index.php')) ?>" class="text-decoration-none">Manage profiles &amp; shifts &rarr;</a></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Registered Patients</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $stats['total_patients']) ?></div>
                </div>
                <span class="kpi-icon bg-info bg-opacity-10 text-info"><i class="bi bi-person-vcard"></i></span>
            </div>
            <div class="text-muted small mt-2"><a href="<?= e(url('modules/patients/index.php')) ?>" class="text-decoration-none">Open patient directory &rarr;</a></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Today's Visits</div>
                    <div class="fs-3 fw-bold mt-1"><?= e((string) $stats['today_appointments']) ?></div>
                </div>
                <span class="kpi-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-calendar2-week"></i></span>
            </div>
            <div class="text-muted small mt-2">
                <?= e((string) $stats['today_walkins']) ?> walk-ins &middot; <?= e((string) $stats['today_completed']) ?> completed
            </div>
        </div>
    </div>
</div>

<!-- Billing & Revenue KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Total Revenue</div>
                    <div class="fs-4 fw-bold mt-1 text-primary-sky"><?= e(format_money($stats['total_revenue'])) ?></div>
                </div>
                <span class="kpi-icon bg-sky-soft"><i class="bi bi-currency-rupee"></i></span>
            </div>
            <div class="text-muted small mt-2"><a href="<?= e(url('modules/billing/reports.php')) ?>" class="text-decoration-none">Open revenue reports &rarr;</a></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Today's Collections</div>
                    <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($stats['today_collections'])) ?></div>
                </div>
                <span class="kpi-icon bg-success bg-opacity-10 text-success"><i class="bi bi-cash-coin"></i></span>
            </div>
            <div class="text-muted small mt-2">Cash &amp; UPI receipts today</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Pending Payments</div>
                    <div class="fs-4 fw-bold mt-1 text-danger"><?= e(format_money($stats['pending_payments'])) ?></div>
                </div>
                <span class="kpi-icon bg-danger bg-opacity-10 text-danger"><i class="bi bi-exclamation-circle"></i></span>
            </div>
            <div class="text-muted small mt-2"><a href="<?= e(url('modules/billing/index.php?status=unpaid')) ?>" class="text-decoration-none">View unpaid invoices &rarr;</a></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="kpi-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="text-muted small fw-semibold">Total Invoices</div>
                    <div class="fs-4 fw-bold mt-1"><?= e((string) $stats['total_invoices']) ?></div>
                </div>
                <span class="kpi-icon bg-sky-soft"><i class="bi bi-receipt"></i></span>
            </div>
            <div class="text-muted small mt-2"><a href="<?= e(url('modules/billing/index.php')) ?>" class="text-decoration-none">Manage billing &rarr;</a></div>
        </div>
    </div>
</div>

<!-- Analytics Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-5">
        <div class="card-clean p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-bar-chart-line me-2 text-primary-sky"></i>7-Day Visit Volume</h3>
                    <div class="text-muted small">Appointments vs. walk-in visits</div>
                </div>
                <a href="<?= e(url('modules/appointments/index.php')) ?>" class="small text-decoration-none">View All</a>
            </div>
            <div class="chart-container">
                <canvas id="adminVisitsChart" aria-label="7-Day Practice Visit Volume Chart" role="img"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card-clean p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-graph-up-arrow me-2 text-primary-sky"></i>7-Day Collections</h3>
                    <div class="text-muted small">Daily receipts (<?= e(APP_CURRENCY_SYMBOL) ?>)</div>
                </div>
                <a href="<?= e(url('modules/billing/reports.php')) ?>" class="small text-decoration-none">Reports</a>
            </div>
            <div class="chart-container">
                <canvas id="adminRevenueChart" aria-label="7-Day Collections Chart" role="img"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-3">
        <div class="card-clean p-4 h-100">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-pie-chart me-2 text-primary-teal"></i>Today's Visit Breakdown</h3>
            <?php if (empty($todayStatuses)): ?>
                <div class="text-center text-muted py-5 small">
                    <i class="bi bi-calendar2-x fs-2 d-block mb-2 opacity-75"></i>
                    No visits recorded for <?= e(date('M j, Y')) ?> yet.
                </div>
            <?php else: ?>
                <div class="chart-container" style="height: 200px;">
                    <canvas id="adminStatusChart" aria-label="Today's Visit Breakdown Chart" role="img"></canvas>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- Role Distribution & Security Posture -->
    <div class="col-lg-5">
        <div class="card-clean p-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0"><i class="bi bi-person-badge me-2 text-primary-teal"></i>Role-Based Access Distribution</h3>
                <a href="<?= e(url('modules/staff/index.php')) ?>" class="small text-decoration-none">Manage</a>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($roleSummary as $roleRow): ?>
                    <div class="list-group-item bg-transparent px-0 d-flex justify-content-between align-items-center">
                        <div>
                            <span class="badge bg-<?= e(role_badge_class($roleRow['slug'])) ?> me-2"><?= e($roleRow['name']) ?></span>
                            <span class="text-muted small"><code><?= e($roleRow['slug']) ?></code></span>
                        </div>
                        <span class="fw-bold"><?= e((string) $roleRow['user_count']) ?> users</span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="card-clean p-4">
            <h3 class="h6 fw-bold mb-3"><i class="bi bi-shield-lock me-2 text-primary-teal"></i>Security &amp; Reliability Controls</h3>
            <ul class="list-unstyled small mb-0 d-grid gap-2">
                <li class="d-flex justify-content-between">
                    <span>PDO Prepared Statements</span>
                    <span class="badge badge-status-active">Enabled</span>
                </li>
                <li class="d-flex justify-content-between">
                    <span>CSRF Token Validation</span>
                    <span class="badge badge-status-active">Active</span>
                </li>
                <li class="d-flex justify-content-between">
                    <span>Password Hashing</span>
                    <span class="badge badge-status-active">PASSWORD_DEFAULT</span>
                </li>
                <li class="d-flex justify-content-between">
                    <span>Session Idle Timeout</span>
                    <span class="badge badge-neutral"><?= e((string) (SESSION_IDLE_TIMEOUT / 60)) ?> mins</span>
                </li>
                <li class="d-flex justify-content-between">
                    <span>Brute-Force Lockout</span>
                    <span class="badge badge-neutral"><?= e((string) LOGIN_MAX_ATTEMPTS) ?> attempts / <?= e((string) LOGIN_LOCKOUT_MINUTES) ?>m</span>
                </li>
                <li class="d-flex justify-content-between">
                    <span>Backup &amp; Restore Guide</span>
                    <span class="badge badge-neutral">docs/BACKUP_AND_RESTORE.md</span>
                </li>
            </ul>
        </div>
    </div>

    <!-- Audit Logs -->
    <div class="col-lg-7" id="audit-logs">
        <div class="card-clean p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div class="d-flex align-items-center gap-2">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-journal-text me-2 text-primary-teal"></i>Recent Security &amp; Audit Events</h3>
                    <span class="badge badge-neutral">Latest 10</span>
                </div>
                <a href="<?= e(url('modules/audit/index.php')) ?>" class="small text-decoration-none fw-semibold">
                    View All <i class="bi bi-arrow-right ms-1"></i>
                </a>
            </div>

            <?php if (empty($recentLogs)): ?>
                <div class="text-center text-muted py-5 small">
                    <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                    No audit events recorded yet.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle small mb-0">
                        <thead>
                            <tr>
                                <th>Event</th>
                                <th>User</th>
                                <th>Details</th>
                                <th>IP</th>
                                <th>Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentLogs as $log): ?>
                                <tr>
                                    <td><span class="badge badge-neutral"><?= e($log['action']) ?></span></td>
                                    <td><?= e($log['username'] ?? 'system') ?></td>
                                    <td class="text-muted"><?= e($log['details'] ?? '-') ?></td>
                                    <td><code><?= e($log['ip_address'] ?? '-') ?></code></td>
                                    <td class="text-nowrap text-muted"><?= e($log['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    if (typeof Chart === 'undefined') return;

    const getPalette = () => {
        const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        return {
            text: isDark ? '#cbd5e1' : '#475569',
            grid: isDark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)'
        };
    };

    const visitsCanvas = document.getElementById('adminVisitsChart');
    let visitsChart = null;
    if (visitsCanvas) {
        const pal = getPalette();
        visitsChart = new Chart(visitsCanvas, {
            type: 'bar',
            data: {
                labels: <?= json_encode($trendLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                datasets: [
                    {
                        label: 'Scheduled Appointments',
                        data: <?= json_encode($trendBooked, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                        backgroundColor: '#0f4c81',
                        borderRadius: 6
                    },
                    {
                        label: 'Walk-Ins',
                        data: <?= json_encode($trendWalkIns, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                        backgroundColor: '#38bdf8',
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { labels: { color: pal.text } } },
                scales: {
                    x: { ticks: { color: pal.text }, grid: { display: false } },
                    y: { beginAtZero: true, ticks: { precision: 0, color: pal.text }, grid: { color: pal.grid } }
                }
            }
        });
    }

    const revCanvas = document.getElementById('adminRevenueChart');
    let revChart = null;
    if (revCanvas) {
        const pal = getPalette();
        revChart = new Chart(revCanvas, {
            type: 'line',
            data: {
                labels: <?= json_encode($trendLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                datasets: [{
                    label: 'Collected (<?= e(APP_CURRENCY_SYMBOL) ?>)',
                    data: <?= json_encode($revTrend, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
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
                    y: { beginAtZero: true, ticks: { color: pal.text }, grid: { color: pal.grid } }
                }
            }
        });
    }

    const statusCanvas = document.getElementById('adminStatusChart');
    let statusChart = null;
    <?php if (!empty($todayStatuses)): ?>
    if (statusCanvas) {
        const pal = getPalette();
        statusChart = new Chart(statusCanvas, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode(array_map(static fn(string $s): string => appointment_status_meta($s)['label'], array_keys($todayStatuses)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                datasets: [{
                    data: <?= json_encode(array_values($todayStatuses), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                    backgroundColor: ['#0f4c81', '#38bdf8', '#f59e0b', '#10b981', '#ef4444', '#64748b'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom', labels: { color: pal.text, boxWidth: 12 } } }
            }
        });
    }
    <?php endif; ?>

    document.addEventListener('dpms:themechange', () => {
        const pal = getPalette();
        if (visitsChart) {
            visitsChart.options.plugins.legend.labels.color = pal.text;
            visitsChart.options.scales.x.ticks.color = pal.text;
            visitsChart.options.scales.y.ticks.color = pal.text;
            visitsChart.options.scales.y.grid.color = pal.grid;
            visitsChart.update();
        }
        if (revChart) {
            revChart.options.scales.x.ticks.color = pal.text;
            revChart.options.scales.y.ticks.color = pal.text;
            revChart.options.scales.y.grid.color = pal.grid;
            revChart.update();
        }
        if (statusChart) {
            statusChart.options.plugins.legend.labels.color = pal.text;
            statusChart.update();
        }
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
