<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN]);
$pdo         = get_db();

$dateState    = resolve_date_filter($_GET, 'all');
$search       = trim((string) ($_GET['q'] ?? ''));
$filterAction = trim((string) ($_GET['event_action'] ?? ''));
$filterUser   = trim((string) ($_GET['user_filter'] ?? ''));

$sortMap = [
    'id'         => 'a.id',
    'action'     => 'a.action',
    'user'       => 'u.username',
    'ip'         => 'a.ip_address',
    'created_at' => 'a.created_at',
];
$sort = (string) ($_GET['sort'] ?? 'created_at');
if (!isset($sortMap[$sort])) {
    $sort = 'created_at';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

date_filter_apply_sql('a.created_at', $dateState, 'datetime', $whereSql, $params);

if ($filterAction !== '') {
    $whereSql .= ' AND a.action = ?';
    $params[]  = $filterAction;
}

if ($filterUser === 'system') {
    $whereSql .= ' AND a.user_id IS NULL';
} elseif ($filterUser !== '' && ctype_digit($filterUser) && (int) $filterUser > 0) {
    $whereSql .= ' AND a.user_id = ?';
    $params[]  = (int) $filterUser;
}

if ($search !== '') {
    $whereSql .= ' AND (a.details LIKE ? OR a.action LIKE ? OR a.entity_type LIKE ? OR a.ip_address LIKE ? OR u.username LIKE ? OR u.full_name LIKE ?)';
    $like      = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}

// Handle CSV Export before outputting HTML
if (isset($_GET['export']) && $_GET['export'] === 'csv' && empty($dateState['error'])) {
    $filename = 'medcore_audit_logs_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Timestamp', 'Event Type', 'Username', 'User Full Name', 'Entity Type', 'Entity ID', 'Details', 'IP Address']);

    $exportSql = 'SELECT a.id, a.created_at, a.action, u.username, u.full_name, a.entity_type, a.entity_id, a.details, a.ip_address
                  FROM audit_logs a
                  LEFT JOIN users u ON u.id = a.user_id'
        . $whereSql
        . sprintf(' ORDER BY %s %s, a.id DESC', $sortMap[$sort], strtoupper($dir));
    $expStmt = $pdo->prepare($exportSql);
    $expStmt->execute($params);
    while ($row = $expStmt->fetch()) {
        fputcsv($out, [
            (int) $row['id'],
            csv_safe_cell($row['created_at']),
            csv_safe_cell($row['action']),
            csv_safe_cell($row['username'] ?? 'system'),
            csv_safe_cell($row['full_name'] ?? 'System'),
            csv_safe_cell($row['entity_type'] ?? ''),
            $row['entity_id'] !== null ? (int) $row['entity_id'] : '',
            csv_safe_cell($row['details'] ?? ''),
            csv_safe_cell($row['ip_address'] ?? ''),
        ]);
    }
    fclose($out);
    log_audit(
        (int) $currentUser['id'],
        'audit_logs_exported_csv',
        'audit_logs',
        null,
        sprintf('Exported audit logs CSV (%s)', $dateState['summary_label'])
    );
    exit;
}

$countStmt = $pdo->prepare(
    'SELECT COUNT(*)
     FROM audit_logs a
     LEFT JOIN users u ON u.id = a.user_id' . $whereSql
);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$pagination = paginate_params($totalRows, 20);

$sql = 'SELECT a.id, a.user_id, a.action, a.entity_type, a.entity_id, a.details, a.ip_address, a.created_at,
               u.username, u.full_name
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id'
    . $whereSql
    . sprintf(' ORDER BY %s %s, a.id DESC LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Dropdown filter choices
$actionOptions = $pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action ASC')->fetchAll(PDO::FETCH_COLUMN);
$userOptions   = $pdo->query('SELECT id, username, full_name FROM users ORDER BY username ASC')->fetchAll();

$queryState = array_merge(
    [
        'q'            => $search,
        'event_action' => $filterAction,
        'user_filter'  => $filterUser,
        'sort'         => $sort,
        'dir'          => $dir,
        'per_page'     => $pagination['per_page'],
    ],
    date_filter_query_params($dateState)
);

$exportQuery = array_filter($queryState, static fn($v): bool => $v !== '' && $v !== null && $v !== 0);
unset($exportQuery['per_page']);
$exportQuery['export'] = 'csv';

$pageTitle   = 'Security & Audit Logs';
$activeMenu  = 'audit';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/admin.php')],
    ['label' => 'Audit Logs'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1"><i class="bi bi-shield-check me-2 text-primary-teal"></i>Security &amp; Audit Logs</h2>
        <p class="text-muted small mb-0">
            Complete historical trail of authentication, clinical, billing, and administrative events.
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <a href="<?= e(url('modules/audit/index.php') . '?' . http_build_query($exportQuery)) ?>" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-download me-1"></i>Export CSV
        </a>
        <a href="<?= e(url('dashboards/admin.php')) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Admin Dashboard
        </a>
    </div>
</div>

<!-- Summary KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Matching Audit Events</div>
            <div class="fs-4 fw-bold mt-1"><?= e((string) $totalRows) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-4">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Active Date Range</div>
            <div class="fs-6 fw-bold mt-2 text-primary-teal"><?= e($dateState['summary_label']) ?></div>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="kpi-card py-3">
            <div class="text-muted small fw-semibold">Page Overview</div>
            <div class="fs-6 fw-bold mt-2">
                Page <?= e((string) $pagination['page']) ?> of <?= e((string) $pagination['total_pages']) ?>
                <span class="text-muted fw-normal small">(<?= e((string) $pagination['per_page']) ?> / page)</span>
            </div>
        </div>
    </div>
</div>

<div class="card-clean p-4">
    <form method="get" action="<?= e(url('modules/audit/index.php')) ?>" class="mb-3">
        <input type="hidden" name="per_page" value="<?= e((string) $pagination['per_page']) ?>">
        <div class="row g-2">
            <div class="col-md-4">
                <label for="audit_q" class="form-label small fw-semibold mb-1">Search Details / IP / User</label>
                <input type="text" class="form-control form-control-sm" id="audit_q" name="q" value="<?= e($search) ?>" placeholder="Search details, entity, IP, or username...">
            </div>
            <div class="col-sm-6 col-md-3">
                <label for="audit_action" class="form-label small fw-semibold mb-1">Event Type</label>
                <select class="form-select form-select-sm" id="audit_action" name="event_action">
                    <option value="">All Event Types</option>
                    <?php foreach ($actionOptions as $act): ?>
                        <option value="<?= e($act) ?>" <?= $filterAction === $act ? 'selected' : '' ?>><?= e($act) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-6 col-md-3">
                <label for="audit_user" class="form-label small fw-semibold mb-1">User / Actor</label>
                <select class="form-select form-select-sm" id="audit_user" name="user_filter">
                    <option value="">All Users</option>
                    <option value="system" <?= $filterUser === 'system' ? 'selected' : '' ?>>System / Anonymous</option>
                    <?php foreach ($userOptions as $uo): ?>
                        <option value="<?= e((string) $uo['id']) ?>" <?= $filterUser === (string) $uo['id'] ? 'selected' : '' ?>>
                            @<?= e($uo['username']) ?> (<?= e($uo['full_name']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end gap-2">
                <button type="submit" name="date_preset" value="<?= e($dateState['preset']) ?>" class="btn btn-outline-secondary btn-sm flex-fill">
                    <i class="bi bi-search me-1"></i>Filter
                </button>
            </div>
        </div>

        <?= render_date_filter_bar([
            'state'      => $dateState,
            'clear_href' => url('modules/audit/index.php'),
            'label'      => 'Audit Date Range',
        ]) ?>
    </form>

    <div class="table-responsive">
        <table class="table table-hover align-middle small mb-0">
            <thead>
                <tr>
                    <th><?= sort_link('modules/audit/index.php', 'id', '#', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/audit/index.php', 'action', 'Event', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/audit/index.php', 'user', 'User', $sort, $dir, $queryState) ?></th>
                    <th>Entity</th>
                    <th>Details</th>
                    <th><?= sort_link('modules/audit/index.php', 'ip', 'IP Address', $sort, $dir, $queryState) ?></th>
                    <th><?= sort_link('modules/audit/index.php', 'created_at', 'Timestamp', $sort, $dir, $queryState) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-5">
                            <i class="bi bi-journal-x fs-2 d-block mb-2 opacity-75"></i>
                            No audit log records matched your active filters.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td class="font-monospace text-muted"><?= e((string) $log['id']) ?></td>
                            <td><span class="badge badge-neutral"><?= e($log['action']) ?></span></td>
                            <td>
                                <?php if (!empty($log['username'])): ?>
                                    <div class="fw-semibold">@<?= e($log['username']) ?></div>
                                    <div class="text-muted" style="font-size: 0.72rem;"><?= e($log['full_name'] ?? '') ?></div>
                                <?php else: ?>
                                    <span class="text-muted">system</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-nowrap">
                                <?php if (!empty($log['entity_type'])): ?>
                                    <code><?= e($log['entity_type']) ?></code><?= $log['entity_id'] !== null ? ' #' . e((string) $log['entity_id']) : '' ?>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td style="max-width: 340px;">
                                <div class="text-break"><?= e($log['details'] ?? '-') ?></div>
                            </td>
                            <td class="text-nowrap"><code><?= e($log['ip_address'] ?? '-') ?></code></td>
                            <td class="text-nowrap text-muted">
                                <div><?= e(date('M j, Y', strtotime((string) $log['created_at']))) ?></div>
                                <div style="font-size: 0.72rem;"><?= e(date('H:i:s', strtotime((string) $log['created_at']))) ?></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?= render_pagination('modules/audit/index.php', $pagination, $queryState) ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
