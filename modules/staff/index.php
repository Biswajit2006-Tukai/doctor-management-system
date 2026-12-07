<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$currentUser = require_role([ROLE_ADMIN]);
$pdo         = get_db();

$roles = $pdo->query('SELECT id, slug, name FROM roles ORDER BY id ASC')->fetchAll();
$roleById = [];
foreach ($roles as $r) {
    $roleById[(int) $r['id']] = $r;
}

$errors  = [];
$editId  = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = null;

if (is_post()) {
    require_valid_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'toggle_status') {
        $targetId  = (int) ($_POST['user_id'] ?? 0);
        $newStatus = (string) ($_POST['new_status'] ?? '');

        if ($targetId === (int) $currentUser['id'] && $newStatus !== 'active') {
            set_flash('danger', 'You cannot deactivate your own active System Admin account.');
            redirect('modules/staff/index.php');
        }

        if ($targetId > 0 && in_array($newStatus, ['active', 'inactive', 'suspended'], true)) {
            $stmt = $pdo->prepare('SELECT id, username, status FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$targetId]);
            $target = $stmt->fetch();

            if ($target) {
                $upd = $pdo->prepare('UPDATE users SET status = ? WHERE id = ?');
                $upd->execute([$newStatus, $targetId]);
                log_audit(
                    (int) $currentUser['id'],
                    'staff_status_changed',
                    'user',
                    $targetId,
                    sprintf('Changed @%s status from %s to %s', $target['username'], $target['status'], $newStatus)
                );
                set_flash('success', sprintf('Updated account @%s to %s.', $target['username'], $newStatus));
            }
        }
        redirect('modules/staff/index.php');
    }

    if ($action === 'save_staff') {
        $staffId   = (int) ($_POST['staff_id'] ?? 0);
        $fullName  = trim((string) ($_POST['full_name'] ?? ''));
        $username  = trim((string) ($_POST['username'] ?? ''));
        $email     = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone     = trim((string) ($_POST['phone'] ?? ''));
        $roleId    = (int) ($_POST['role_id'] ?? 0);
        $status    = (string) ($_POST['status'] ?? 'active');
        $password  = (string) ($_POST['password'] ?? '');

        if ($fullName === '' || mb_strlen($fullName) < 2) {
            $errors[] = 'Full name is required (at least 2 characters).';
        }
        if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
            $errors[] = 'Username must be 3-50 characters (letters, numbers, dot, underscore, hyphen).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        }
        if (!isset($roleById[$roleId])) {
            $errors[] = 'Please select a valid role.';
        }
        if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
            $errors[] = 'Invalid account status.';
        }

        if ($staffId === 0) {
            if ($pwErr = validate_password_strength($password)) {
                $errors[] = $pwErr;
            }
        } elseif ($password !== '') {
            if ($pwErr = validate_password_strength($password)) {
                $errors[] = $pwErr;
            }
        }

        if ($staffId === (int) $currentUser['id']) {
            if ($status !== 'active') {
                $errors[] = 'You cannot deactivate your own account.';
            }
            if (isset($roleById[$roleId]) && $roleById[$roleId]['slug'] !== ROLE_ADMIN) {
                $errors[] = 'You cannot remove your own System Admin role.';
            }
        }

        // Duplicate username/email check
        if (empty($errors)) {
            $dup = $pdo->prepare('SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ? LIMIT 1');
            $dup->execute([$username, $email, $staffId]);
            if ($dup->fetchColumn()) {
                $errors[] = 'Username or email is already assigned to another staff member.';
            }
        }

        if (empty($errors)) {
            if ($staffId === 0) {
                $ins = $pdo->prepare(
                    'INSERT INTO users (role_id, full_name, username, email, phone, password_hash, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $roleId,
                    $fullName,
                    $username,
                    $email,
                    $phone !== '' ? $phone : null,
                    password_hash($password, PASSWORD_DEFAULT),
                    $status,
                ]);
                $newStaffId = (int) $pdo->lastInsertId();

                log_audit(
                    (int) $currentUser['id'],
                    'staff_created',
                    'user',
                    $newStaffId,
                    sprintf('Created staff @%s with role %s', $username, $roleById[$roleId]['name'])
                );
                set_flash('success', sprintf('Staff member %s (@%s) created successfully.', $fullName, $username));
            } else {
                if ($password !== '') {
                    $upd = $pdo->prepare(
                        'UPDATE users SET role_id = ?, full_name = ?, username = ?, email = ?, phone = ?, password_hash = ?, status = ? WHERE id = ?'
                    );
                    $upd->execute([
                        $roleId,
                        $fullName,
                        $username,
                        $email,
                        $phone !== '' ? $phone : null,
                        password_hash($password, PASSWORD_DEFAULT),
                        $status,
                        $staffId,
                    ]);
                } else {
                    $upd = $pdo->prepare(
                        'UPDATE users SET role_id = ?, full_name = ?, username = ?, email = ?, phone = ?, status = ? WHERE id = ?'
                    );
                    $upd->execute([
                        $roleId,
                        $fullName,
                        $username,
                        $email,
                        $phone !== '' ? $phone : null,
                        $status,
                        $staffId,
                    ]);
                }

                log_audit(
                    (int) $currentUser['id'],
                    'staff_updated',
                    'user',
                    $staffId,
                    sprintf('Updated staff @%s (%s, status: %s)', $username, $roleById[$roleId]['name'], $status)
                );
                set_flash('success', sprintf('Staff member %s updated.', $fullName));
            }

            redirect('modules/staff/index.php');
        } else {
            $editId = $staffId;
            $editRow = [
                'id'        => $staffId,
                'full_name' => $fullName,
                'username'  => $username,
                'email'     => $email,
                'phone'     => $phone,
                'role_id'   => $roleId,
                'status'    => $status,
            ];
        }
    }
}

if ($editId > 0 && $editRow === null) {
    $eStmt = $pdo->prepare('SELECT id, role_id, full_name, username, email, phone, status FROM users WHERE id = ? LIMIT 1');
    $eStmt->execute([$editId]);
    $editRow = $eStmt->fetch() ?: null;
}

// Filters, Sorting & Pagination
$search       = trim((string) ($_GET['q'] ?? ''));
$filterRole   = trim((string) ($_GET['role'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));

$sortMap = [
    'name'       => 'u.full_name',
    'role'       => 'r.name',
    'status'     => 'u.status',
    'last_login' => 'u.last_login_at',
    'id'         => 'u.id',
];
$sort = (string) ($_GET['sort'] ?? 'id');
if (!isset($sortMap[$sort])) {
    $sort = 'id';
}
$dir = strtolower((string) ($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

$whereSql = ' WHERE 1=1';
$params   = [];

if ($search !== '') {
    $whereSql .= ' AND (u.full_name LIKE ? OR u.username LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($filterRole !== '') {
    $whereSql .= ' AND r.slug = ?';
    $params[] = $filterRole;
}
if ($filterStatus !== '') {
    $whereSql .= ' AND u.status = ?';
    $params[] = $filterStatus;
}

$countStmt = $pdo->prepare('SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id' . $whereSql);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$pagination = paginate_params($totalRows, 15);

$sql = 'SELECT u.*, r.slug AS role_slug, r.name AS role_name, d.id AS doctor_id
        FROM users u
        INNER JOIN roles r ON r.id = u.role_id
        LEFT JOIN doctors d ON d.user_id = u.id'
    . $whereSql
    . sprintf(' ORDER BY %s %s LIMIT %d OFFSET %d', $sortMap[$sort], strtoupper($dir), $pagination['per_page'], $pagination['offset']);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$staffList = $stmt->fetchAll();

$queryState = ['q' => $search, 'role' => $filterRole, 'status' => $filterStatus, 'sort' => $sort, 'dir' => $dir];

$pageTitle   = 'Staff & Role Management';
$activeMenu  = 'users';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => url('dashboards/admin.php')],
    ['label' => 'Staff & Roles'],
];
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h2 class="h4 fw-bold mb-1">Staff &amp; Role Management</h2>
        <p class="text-muted small mb-0">Create, edit, activate, and assign roles for System Admin, Doctor, and Receptionist accounts.</p>
    </div>
    <a href="<?= e(url('modules/doctors/index.php')) ?>" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-heart-pulse me-1"></i>Manage Doctor Profiles
    </a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($err) ?></div>
<?php endforeach; ?>

<div class="row g-4">
    <!-- Staff Form -->
    <div class="col-lg-4">
        <div class="card-clean p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="h6 fw-bold mb-0">
                    <i class="bi <?= $editRow ? 'bi-pencil-square' : 'bi-person-plus' ?> me-2 text-primary-teal"></i>
                    <?= $editRow ? 'Edit Staff Account' : 'Add New Staff Member' ?>
                </h3>
                <?php if ($editRow): ?>
                    <a href="<?= e(url('modules/staff/index.php')) ?>" class="btn btn-link btn-sm p-0">Cancel</a>
                <?php endif; ?>
            </div>

            <form method="post" action="<?= e(url('modules/staff/index.php')) ?>" class="needs-validation" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_staff">
                <input type="hidden" name="staff_id" value="<?= e((string) ($editRow['id'] ?? 0)) ?>">

                <div class="mb-3">
                    <label for="full_name" class="form-label small fw-semibold">Full Name *</label>
                    <input type="text" class="form-control form-control-sm" id="full_name" name="full_name" value="<?= e($editRow['full_name'] ?? '') ?>" required>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label for="username" class="form-label small fw-semibold">Username *</label>
                        <input type="text" class="form-control form-control-sm" id="username" name="username" value="<?= e($editRow['username'] ?? '') ?>" required>
                    </div>
                    <div class="col-6">
                        <label for="phone" class="form-label small fw-semibold">Phone</label>
                        <input type="text" class="form-control form-control-sm" id="phone" name="phone" value="<?= e($editRow['phone'] ?? '') ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label for="email" class="form-label small fw-semibold">Email Address *</label>
                    <input type="email" class="form-control form-control-sm" id="email" name="email" value="<?= e($editRow['email'] ?? '') ?>" required>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label for="role_id" class="form-label small fw-semibold">Assigned Role *</label>
                        <select class="form-select form-select-sm" id="role_id" name="role_id" required>
                            <?php foreach ($roles as $r): ?>
                                <option value="<?= e((string) $r['id']) ?>" <?= ((int) ($editRow['role_id'] ?? 0) === (int) $r['id']) ? 'selected' : '' ?>>
                                    <?= e($r['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label for="status" class="form-label small fw-semibold">Status *</label>
                        <select class="form-select form-select-sm" id="status" name="status" required>
                            <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'suspended' => 'Suspended'] as $val => $lbl): ?>
                                <option value="<?= e($val) ?>" <?= (($editRow['status'] ?? 'active') === $val) ? 'selected' : '' ?>>
                                    <?= e($lbl) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label small fw-semibold">
                        <?= $editRow ? 'Reset Password (optional)' : 'Password * (min 8 chars)' ?>
                    </label>
                    <div class="input-group input-group-sm">
                        <input type="password" class="form-control" id="password" name="password" <?= $editRow ? '' : 'required minlength="8"' ?>>
                        <button type="button" class="btn btn-outline-secondary" data-toggle-password="password"><i class="bi bi-eye"></i></button>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-sm w-100 fw-semibold">
                    <i class="bi bi-check2-circle me-1"></i>
                    <?= $editRow ? 'Save Staff Changes' : 'Create Staff Account' ?>
                </button>
            </form>
        </div>
    </div>

    <!-- Staff Directory -->
    <div class="col-lg-8">
        <div class="card-clean p-4">
            <form method="get" action="<?= e(url('modules/staff/index.php')) ?>" class="row g-2 mb-3">
                <div class="col-md-5">
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search name, username, email, phone...">
                </div>
                <div class="col-md-3">
                    <select class="form-select form-select-sm" name="role">
                        <option value="">All Roles</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= e($r['slug']) ?>" <?= $filterRole === $r['slug'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="status">
                        <option value="">All Status</option>
                        <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        <option value="suspended" <?= $filterStatus === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                    </select>
                </div>
                <div class="col-md-2 d-grid">
                    <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="bi bi-search me-1"></i>Filter</button>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-hover align-middle small mb-0">
                    <thead class="table-light">
                        <tr>
                            <th><?= sort_link('modules/staff/index.php', 'name', 'Staff Member', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/staff/index.php', 'role', 'Role', $sort, $dir, $queryState) ?></th>
                            <th>Contact</th>
                            <th><?= sort_link('modules/staff/index.php', 'status', 'Status', $sort, $dir, $queryState) ?></th>
                            <th><?= sort_link('modules/staff/index.php', 'last_login', 'Last Login', $sort, $dir, $queryState) ?></th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($staffList)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No staff accounts matched your filters.</td></tr>
                        <?php else: ?>
                            <?php foreach ($staffList as $row): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= e($row['full_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.78rem;">@<?= e($row['username']) ?></div>
                                    </td>
                                    <td>
                                        <span class="badge bg-<?= e(role_badge_class($row['role_slug'])) ?>">
                                            <?= e($row['role_name']) ?>
                                        </span>
                                        <?php if ($row['role_slug'] === ROLE_DOCTOR && empty($row['doctor_id'])): ?>
                                            <div><a href="<?= e(url('modules/doctors/index.php?user_id=' . (int) $row['id'])) ?>" class="text-warning small text-decoration-none"><i class="bi bi-exclamation-circle"></i> Add Doctor Profile</a></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><?= e($row['email']) ?></div>
                                        <div class="text-muted" style="font-size: 0.78rem;"><?= e($row['phone'] ?: '-') ?></div>
                                    </td>
                                    <td>
                                        <?php
                                        $sBadge = match ($row['status']) {
                                            'active'    => 'badge-status-active',
                                            'inactive'  => 'badge-status-inactive',
                                            'suspended' => 'badge-status-suspended',
                                            default     => 'badge-neutral',
                                        };
                                        ?>
                                        <span class="badge <?= e($sBadge) ?>"><?= e(ucfirst($row['status'])) ?></span>
                                    </td>
                                    <td class="text-muted text-nowrap"><?= e($row['last_login_at'] ?: 'Never') ?></td>
                                    <td class="text-end text-nowrap">
                                        <?php
                                        $staffId    = (int) $row['id'];
                                        $staffItems = [
                                            [
                                                'type'       => 'link',
                                                'label'      => 'Edit Staff Account',
                                                'href'       => url('modules/staff/index.php?edit=' . $staffId),
                                                'icon'       => 'bi-pencil-square',
                                                'icon_class' => 'text-primary',
                                            ],
                                        ];
                                        if ($staffId !== (int) $currentUser['id']) {
                                            $isActiveStaff = ($row['status'] === 'active');
                                            $staffItems[]  = ['type' => 'divider'];
                                            $staffItems[]  = [
                                                'type'            => 'post',
                                                'label'           => $isActiveStaff ? 'Deactivate Account' : 'Activate Account',
                                                'action_url'      => url('modules/staff/index.php'),
                                                'icon'            => $isActiveStaff ? 'bi-person-slash' : 'bi-person-check',
                                                'icon_class'      => $isActiveStaff ? 'text-warning' : 'text-success',
                                                'fields'          => [
                                                    'action'     => 'toggle_status',
                                                    'user_id'    => (string) $staffId,
                                                    'new_status' => $isActiveStaff ? 'inactive' : 'active',
                                                ],
                                                'confirm'         => $isActiveStaff
                                                    ? 'Deactivate staff account @' . $row['username'] . '? They will immediately lose portal access.'
                                                    : 'Reactivate staff account @' . $row['username'] . '?',
                                                'confirm_variant' => $isActiveStaff ? 'warning' : 'success',
                                            ];
                                        }
                                        echo render_table_actions_dropdown([
                                            'id'              => 'staffActionsBtn' . $staffId,
                                            'aria_label'      => 'View all actions for ' . $row['full_name'],
                                            'header_title'    => $row['full_name'],
                                            'header_subtitle' => '@' . $row['username'],
                                            'items'           => $staffItems,
                                        ]);
                                        ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_pagination('modules/staff/index.php', $pagination, $queryState) ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
