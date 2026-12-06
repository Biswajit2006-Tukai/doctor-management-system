<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$status = check_system_status();
if (!$status['connected'] || !$status['schema_ready'] || !$status['admin_exists']) {
    redirect('setup.php');
}

$user = current_user();
if ($user !== null) {
    redirect(role_dashboard_path($user['role_slug']));
}

redirect('login.php');
