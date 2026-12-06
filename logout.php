<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!is_post()) {
    $user = current_user();
    if ($user !== null) {
        redirect(role_dashboard_path($user['role_slug']));
    }
    redirect('login.php');
}

require_valid_csrf();
logout_user();
set_flash('success', 'You have been securely signed out.');
redirect('login.php');
