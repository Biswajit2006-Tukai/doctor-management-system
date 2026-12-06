<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

$isAuthLayout = $isAuthLayout ?? false;
$needsCharts  = $needsCharts ?? false;
?>
<?php if ($isAuthLayout): ?>
</div><!-- /.auth-wrapper -->
<?php else: ?>
    </main>

    <footer class="app-footer d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
        <span>&copy; <?= date('Y') ?> <?= e(APP_NAME) ?> &mdash; <?= e(APP_SUBTITLE) ?></span>
        <span>v<?= e(APP_VERSION) ?> &middot; Core PHP <?= e(PHP_VERSION) ?> &amp; PDO MySQL</span>
    </footer>
</div><!-- /.app-content-area -->
</div><!-- /.app-shell -->

<!-- Accessible Confirmation Dialog Modal -->
<div class="modal fade" id="confirmActionModal" tabindex="-1" aria-labelledby="confirmActionTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header border-0 pb-1">
                <h2 class="modal-title h6 fw-bold" id="confirmActionTitle">
                    <i class="bi bi-exclamation-circle text-warning me-2"></i>Confirm Action
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small text-muted" id="confirmActionMessage">
                Are you sure you want to proceed?
            </div>
            <div class="modal-footer border-0 pt-1">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="confirmActionProceed">Confirm</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
<?php if ($needsCharts): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<?php endif; ?>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
</body>
</html>
