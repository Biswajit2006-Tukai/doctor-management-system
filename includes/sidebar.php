<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

$user        = current_user();
$roleSlug    = $user['role_slug'] ?? '';
$activeMenu  = $activeMenu ?? 'dashboard';
$pageTitle   = $pageTitle ?? 'Dashboard';
$breadcrumbs = $breadcrumbs ?? [
    ['label' => 'Dashboard', 'href' => url(role_dashboard_path($roleSlug))],
];

$menuSections = [
    [
        'label' => 'Overview',
        'items' => [
            [
                'key'        => 'dashboard',
                'label'      => 'Dashboard',
                'icon'       => 'bi-speedometer2',
                'href'       => url(role_dashboard_path($roleSlug)),
                'comingSoon' => false,
            ],
        ],
    ],
];

if ($roleSlug === ROLE_ADMIN) {
    $menuSections[] = [
        'label' => 'Practice Operations',
        'items' => [
            ['key' => 'users', 'label' => 'Staff & Roles', 'icon' => 'bi-people', 'href' => url('modules/staff/index.php'), 'comingSoon' => false],
            ['key' => 'doctors', 'label' => 'Doctor Profiles', 'icon' => 'bi-heart-pulse', 'href' => url('modules/doctors/index.php'), 'comingSoon' => false],
            ['key' => 'schedules', 'label' => 'Doctor Schedules', 'icon' => 'bi-calendar-week', 'href' => url('modules/doctors/schedules.php'), 'comingSoon' => false],
            ['key' => 'patients', 'label' => 'Patient Directory', 'icon' => 'bi-person-vcard', 'href' => url('modules/patients/index.php'), 'comingSoon' => false],
            ['key' => 'appointments', 'label' => 'Appointments', 'icon' => 'bi-calendar2-week', 'href' => url('modules/appointments/index.php'), 'comingSoon' => false],
            ['key' => 'walkin', 'label' => 'Walk-In Tokens', 'icon' => 'bi-person-walking', 'href' => url('modules/queue/walkin.php'), 'comingSoon' => false],
            ['key' => 'queue', 'label' => 'Reception Queue', 'icon' => 'bi-door-open', 'href' => url('modules/queue/index.php'), 'comingSoon' => false],
            ['key' => 'consultations', 'label' => 'Consultations', 'icon' => 'bi-clipboard2-pulse', 'href' => url('modules/consultations/index.php'), 'comingSoon' => false],
            ['key' => 'prescriptions', 'label' => 'Prescriptions', 'icon' => 'bi-capsule', 'href' => url('modules/prescriptions/index.php'), 'comingSoon' => false],
        ],
    ];
    $menuSections[] = [
        'label' => 'Billing & Analytics',
        'items' => [
            ['key' => 'billing', 'label' => 'Billing & Invoices', 'icon' => 'bi-receipt', 'href' => url('modules/billing/index.php'), 'comingSoon' => false],
            ['key' => 'payments', 'label' => 'Payment Receipts', 'icon' => 'bi-cash-stack', 'href' => url('modules/billing/payments.php'), 'comingSoon' => false],
            ['key' => 'reports', 'label' => 'Revenue Reports', 'icon' => 'bi-graph-up-arrow', 'href' => url('modules/billing/reports.php'), 'comingSoon' => false],
            ['key' => 'audit', 'label' => 'Audit Logs', 'icon' => 'bi-shield-check', 'href' => url('modules/audit/index.php'), 'comingSoon' => false],
            ['key' => 'installer', 'label' => 'Schema Verification', 'icon' => 'bi-database-check', 'href' => url('setup.php'), 'comingSoon' => false],
        ],
    ];
} elseif ($roleSlug === ROLE_DOCTOR) {
    $menuSections[] = [
        'label' => 'Clinical Workspace',
        'items' => [
            ['key' => 'queue', 'label' => "Today's Queue", 'icon' => 'bi-calendar2-check', 'href' => url('modules/queue/index.php'), 'comingSoon' => false],
            ['key' => 'consultations', 'label' => 'Consultations', 'icon' => 'bi-clipboard2-pulse', 'href' => url('modules/consultations/index.php'), 'comingSoon' => false],
            ['key' => 'prescriptions', 'label' => 'Prescriptions', 'icon' => 'bi-capsule', 'href' => url('modules/prescriptions/index.php'), 'comingSoon' => false],
            ['key' => 'medicine_library', 'label' => 'Medicine Library', 'icon' => 'bi-journal-medical', 'href' => url('modules/prescriptions/library.php'), 'comingSoon' => false],
            ['key' => 'appointments', 'label' => 'My Appointments', 'icon' => 'bi-calendar2-week', 'href' => url('modules/appointments/index.php'), 'comingSoon' => false],
            ['key' => 'patients', 'label' => 'My Patients', 'icon' => 'bi-person-lines-fill', 'href' => url('modules/patients/index.php'), 'comingSoon' => false],
            ['key' => 'schedule', 'label' => 'My Availability', 'icon' => 'bi-clock-history', 'href' => url('modules/doctors/schedules.php'), 'comingSoon' => false],
        ],
    ];
} elseif ($roleSlug === ROLE_RECEPTIONIST) {
    $menuSections[] = [
        'label' => 'Front Desk',
        'items' => [
            ['key' => 'queue', 'label' => 'Reception Queue', 'icon' => 'bi-door-open', 'href' => url('modules/queue/index.php'), 'comingSoon' => false],
            ['key' => 'walkin', 'label' => 'Walk-In Registration', 'icon' => 'bi-person-walking', 'href' => url('modules/queue/walkin.php'), 'comingSoon' => false],
            ['key' => 'patients', 'label' => 'Patient Directory', 'icon' => 'bi-person-plus', 'href' => url('modules/patients/index.php'), 'comingSoon' => false],
            ['key' => 'appointments', 'label' => 'Appointments', 'icon' => 'bi-calendar-plus', 'href' => url('modules/appointments/index.php'), 'comingSoon' => false],
        ],
    ];
    $menuSections[] = [
        'label' => 'Billing Counter',
        'items' => [
            ['key' => 'billing', 'label' => 'Billing & Invoices', 'icon' => 'bi-receipt', 'href' => url('modules/billing/index.php'), 'comingSoon' => false],
            ['key' => 'payments', 'label' => 'Payment Receipts', 'icon' => 'bi-cash-stack', 'href' => url('modules/billing/payments.php'), 'comingSoon' => false],
        ],
    ];
}
?>
<div id="sidebarBackdrop" class="sidebar-backdrop"></div>

<aside class="app-sidebar" aria-label="Primary Navigation">
    <a href="<?= e(url(role_dashboard_path($roleSlug))) ?>" class="sidebar-brand">
        <span class="brand-mark"><i class="bi bi-hospital"></i></span>
        <div>
            <div class="sidebar-brand-title"><?= e(APP_NAME) ?></div>
            <div class="sidebar-brand-sub">Practice Management</div>
        </div>
    </a>

    <nav class="sidebar-nav">
        <?php foreach ($menuSections as $section): ?>
            <div class="sidebar-section-label"><?= e($section['label']) ?></div>
            <?php foreach ($section['items'] as $item): ?>
                <?php
                $isActive = ($activeMenu === $item['key']);
                $classes  = 'sidebar-link';
                if ($isActive) {
                    $classes .= ' active';
                }
                if (!empty($item['comingSoon'])) {
                    $classes .= ' disabled-coming-soon';
                }
                ?>
                <a
                    href="<?= e($item['href']) ?>"
                    class="<?= e($classes) ?>"
                    <?= $isActive ? 'aria-current="page"' : '' ?>
                    <?= !empty($item['comingSoon']) ? 'data-coming-soon="' . e($item['label']) . '" aria-disabled="true"' : '' ?>
                >
                    <span class="sidebar-link-main">
                        <i class="bi <?= e($item['icon']) ?>"></i>
                        <span><?= e($item['label']) ?></span>
                    </span>
                    <?php if (!empty($item['comingSoon'])): ?>
                        <span class="badge rounded-pill bg-secondary bg-opacity-50" style="font-size: 0.62rem;">Coming Soon</span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer">
        <div class="d-flex align-items-center justify-content-between">
            <span>Role Scope</span>
            <span class="badge bg-<?= e(role_badge_class($roleSlug)) ?>">
                <?= e($user['role_name'] ?? 'Guest') ?>
            </span>
        </div>
        <div class="mt-2 text-truncate" title="<?= e($user['email'] ?? '') ?>">
            <i class="bi bi-person-circle me-1"></i><?= e($user['full_name'] ?? '') ?>
        </div>
    </div>
</aside>

<div class="app-content-area">
    <header class="app-topbar">
        <div class="d-flex align-items-center gap-3 min-width-0">
            <button
                type="button"
                id="sidebarToggle"
                class="btn btn-outline-secondary btn-sm"
                aria-label="Toggle navigation menu"
            >
                <i class="bi bi-list fs-5"></i>
            </button>
            <div class="min-width-0">
                <h1 class="h6 mb-0 fw-bold text-truncate"><?= e($pageTitle) ?></h1>
                <nav aria-label="Breadcrumb" class="d-none d-sm-block">
                    <ol class="breadcrumb topbar-breadcrumb">
                        <?php foreach ($breadcrumbs as $idx => $crumb): ?>
                            <?php $isLast = ($idx === count($breadcrumbs) - 1); ?>
                            <li class="breadcrumb-item <?= $isLast ? 'active' : '' ?>" <?= $isLast ? 'aria-current="page"' : '' ?>>
                                <?php if (!$isLast && !empty($crumb['href'])): ?>
                                    <a href="<?= e($crumb['href']) ?>" class="text-decoration-none text-muted"><?= e($crumb['label']) ?></a>
                                <?php else: ?>
                                    <?= e($crumb['label']) ?>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            </div>
        </div>

        <div class="d-flex align-items-center gap-2">
            <button
                type="button"
                id="themeToggle"
                class="btn btn-outline-secondary btn-sm"
                aria-label="Toggle dark mode"
                title="Switch Light / Dark theme"
            >
                <i class="bi bi-moon-stars" id="themeToggleIcon"></i>
            </button>

            <?php if ($user !== null): ?>
                <div class="dropdown">
                    <button
                        class="btn btn-outline-secondary btn-sm dropdown-toggle d-flex align-items-center gap-2"
                        type="button"
                        data-bs-toggle="dropdown"
                        aria-expanded="false"
                    >
                        <i class="bi bi-person-circle"></i>
                        <span class="d-none d-md-inline fw-semibold"><?= e($user['full_name']) ?></span>
                        <span class="badge bg-<?= e(role_badge_class($roleSlug)) ?>"><?= e($user['role_name']) ?></span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-sm small">
                        <li class="px-3 py-2 border-bottom">
                            <div class="fw-semibold"><?= e($user['full_name']) ?></div>
                            <div class="text-muted">@<?= e($user['username']) ?></div>
                        </li>
                        <li>
                            <a class="dropdown-item py-2" href="<?= e(url(role_dashboard_path($roleSlug))) ?>">
                                <i class="bi bi-speedometer2 me-2"></i>My Dashboard
                            </a>
                        </li>
                        <?php if ($roleSlug === ROLE_DOCTOR): ?>
                            <li>
                                <a class="dropdown-item py-2" href="<?= e(url('modules/doctors/schedules.php')) ?>">
                                    <i class="bi bi-clock-history me-2"></i>My Weekly Availability
                                </a>
                            </li>
                        <?php elseif ($roleSlug === ROLE_ADMIN): ?>
                            <li>
                                <a class="dropdown-item py-2" href="<?= e(url('setup.php')) ?>">
                                    <i class="bi bi-database-check me-2"></i>Schema Verification
                                </a>
                            </li>
                        <?php endif; ?>
                        <li><hr class="dropdown-divider"></li>
                        <li class="px-2">
                            <form method="post" action="<?= e(url('logout.php')) ?>" class="m-0">
                                <?= csrf_field() ?>
                                <button type="submit" class="dropdown-item text-danger rounded py-2">
                                    <i class="bi bi-box-arrow-right me-2"></i>Sign Out
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </header>

    <main id="mainContent" class="app-main">
        <?php foreach (get_flashes() as $flash): ?>
            <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show alert-auto-dismiss no-print" role="alert">
                <?= e($flash['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endforeach; ?>
