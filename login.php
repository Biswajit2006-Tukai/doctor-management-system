<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$status = check_system_status();
if (!$status['connected'] || !$status['schema_ready'] || !$status['admin_exists']) {
    set_flash('info', 'Please complete the initial non-destructive setup before signing in.');
    redirect('setup.php');
}

$existingUser = current_user();
if ($existingUser !== null) {
    redirect(role_dashboard_path($existingUser['role_slug']));
}

$identifier = '';
$errorMsg   = null;

if (is_post()) {
    require_valid_csrf();

    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');

    $result = attempt_login($identifier, $password);
    if ($result['ok'] && $result['user'] !== null) {
        set_flash('success', 'Welcome back, ' . $result['user']['full_name'] . '.');
        redirect(role_dashboard_path($result['user']['role_slug']));
    }

    $errorMsg = $result['error'] ?? 'Authentication failed.';
}

$pageTitle    = 'Sign In';
$isAuthLayout = true;
require_once __DIR__ . '/includes/header.php';
?>
<div class="auth-card">
    <div class="p-4 p-sm-5">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex align-items-center gap-3">
                <span class="brand-mark"><i class="bi bi-hospital"></i></span>
                <div>
                    <h1 class="h5 fw-bold mb-0"><?= e(APP_NAME) ?></h1>
                    <p class="text-muted small mb-0"><?= e(APP_SUBTITLE) ?></p>
                </div>
            </div>
            <button type="button" id="themeToggle" class="btn btn-outline-secondary btn-sm" aria-label="Toggle dark mode" title="Switch Light / Dark theme">
                <i class="bi bi-moon-stars" id="themeToggleIcon"></i>
            </button>
        </div>

        <h2 class="h5 fw-semibold mb-1">Portal Sign In</h2>
        <p class="text-muted small mb-4">Sign in with your Doctor, Receptionist, or System Admin account.</p>

        <?php foreach (get_flashes() as $flash): ?>
            <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show small" role="alert">
                <?= e($flash['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endforeach; ?>

        <?php if ($errorMsg !== null): ?>
            <div class="alert alert-danger small" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($errorMsg) ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('login.php')) ?>" class="needs-validation" novalidate>
            <?= csrf_field() ?>

            <div class="mb-3">
                <label for="identifier" class="form-label small fw-semibold">Username or Email</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-person"></i></span>
                    <input
                        type="text"
                        class="form-control"
                        id="identifier"
                        name="identifier"
                        value="<?= e($identifier) ?>"
                        placeholder="e.g. admin or user@clinic.local"
                        autocomplete="username"
                        required
                        autofocus
                    >
                    <div class="invalid-feedback">Please enter your username or email.</div>
                </div>
            </div>

            <div class="mb-4">
                <label for="password" class="form-label small fw-semibold">Password</label>
                <div class="input-group">
                    <span class="input-group-text bg-light"><i class="bi bi-lock"></i></span>
                    <input
                        type="password"
                        class="form-control"
                        id="password"
                        name="password"
                        placeholder="Enter your password"
                        autocomplete="current-password"
                        required
                    >
                    <button
                        type="button"
                        class="btn btn-outline-secondary"
                        data-toggle-password="password"
                        aria-label="Toggle password visibility"
                    >
                        <i class="bi bi-eye"></i>
                    </button>
                    <div class="invalid-feedback">Please enter your password.</div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold">
                <i class="bi bi-box-arrow-in-right me-2"></i>Sign In
            </button>
        </form>

        <hr class="my-4">

        <div class="d-flex justify-content-between align-items-center small text-muted">
            <span><i class="bi bi-shield-lock me-1 text-primary-teal"></i>CSRF &amp; Session Protected</span>
            <span>v<?= e(APP_VERSION) ?></span>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
