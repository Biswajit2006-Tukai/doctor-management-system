<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

http_response_code(403);
$user = current_user();

$pageTitle    = 'Access Denied';
$isAuthLayout = true;
require_once __DIR__ . '/includes/header.php';
?>
<div class="auth-card">
    <div class="p-4 p-sm-5 text-center">
        <div class="mx-auto mb-3 rounded-circle bg-danger bg-opacity-10 text-danger d-inline-flex align-items-center justify-content-center" style="width: 64px; height: 64px;">
            <i class="bi bi-shield-exclamation fs-2"></i>
        </div>
        <h1 class="h4 fw-bold mb-2">403 &mdash; Access Denied</h1>
        <p class="text-muted small mb-4">
            Your account role does not have permission to view the requested workspace.
        </p>

        <?php if ($user !== null): ?>
            <p class="small mb-4">
                Signed in as <strong><?= e($user['full_name']) ?></strong>
                (<span class="badge bg-<?= e(role_badge_class($user['role_slug'])) ?>"><?= e($user['role_name']) ?></span>)
            </p>
            <a href="<?= e(url(role_dashboard_path($user['role_slug']))) ?>" class="btn btn-primary w-100">
                <i class="bi bi-arrow-left me-2"></i>Return to My Dashboard
            </a>
        <?php else: ?>
            <a href="<?= e(url('login.php')) ?>" class="btn btn-primary w-100">
                <i class="bi bi-box-arrow-in-right me-2"></i>Go to Sign In
            </a>
        <?php endif; ?>
    </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
