<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Escapes text safely for HTML output.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Builds an application URL relative to BASE_URL.
 */
function url(string $path = ''): string
{
    $trimmed = ltrim($path, '/');
    $base    = rtrim(BASE_URL, '/');

    if ($trimmed === '') {
        return $base === '' ? '/' : $base . '/';
    }

    return ($base === '' ? '' : $base) . '/' . $trimmed;
}

/**
 * Performs an HTTP redirect and terminates execution.
 */
function redirect(string $path): never
{
    $target = preg_match('#^https?://#i', $path) ? $path : url($path);
    header('Location: ' . $target);
    exit;
}

/**
 * Stores a flash message in the session.
 */
function set_flash(string $type, string $message): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION['_flashes'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

/**
 * Retrieves and clears all pending flash messages.
 *
 * @return array<int, array{type: string, message: string}>
 */
function get_flashes(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['_flashes'])) {
        return [];
    }

    $flashes = $_SESSION['_flashes'];
    unset($_SESSION['_flashes']);
    return $flashes;
}

/**
 * Returns true if the current HTTP request method is POST.
 */
function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/**
 * Returns the client IP address for logging/rate-limiting.
 */
function get_client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/**
 * Maps a role slug to its home dashboard path.
 */
function role_dashboard_path(string $roleSlug): string
{
    return match ($roleSlug) {
        ROLE_ADMIN        => 'dashboards/admin.php',
        ROLE_DOCTOR       => 'dashboards/doctor.php',
        ROLE_RECEPTIONIST => 'dashboards/receptionist.php',
        default           => 'unauthorized.php',
    };
}

/**
 * Returns a semantic role badge class suffix for each role.
 */
function role_badge_class(string $roleSlug): string
{
    return match ($roleSlug) {
        ROLE_ADMIN        => 'role-admin',
        ROLE_DOCTOR       => 'role-doctor',
        ROLE_RECEPTIONIST => 'role-receptionist',
        default           => 'neutral',
    };
}

/**
 * Returns the current script path relative to APP_ROOT (using forward slashes).
 */
function current_relative_path(): string
{
    $scriptFile = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '';
    $appRoot    = realpath(APP_ROOT) ?: APP_ROOT;

    $scriptNorm = str_replace('\\', '/', $scriptFile);
    $rootNorm   = rtrim(str_replace('\\', '/', $appRoot), '/') . '/';

    if ($scriptNorm !== '' && stripos($scriptNorm, $rootNorm) === 0) {
        return substr($scriptNorm, strlen($rootNorm));
    }

    return basename($_SERVER['SCRIPT_NAME'] ?? '');
}

/**
 * Logs an application exception or error privately to logs/app.log without exposing secrets to users.
 */
function app_log_error(string $context, Throwable $e): void
{
    try {
        if (!is_dir(LOGS_DIR)) {
            @mkdir(LOGS_DIR, 0750, true);
        }
        $logFile = LOGS_DIR . '/app.log';
        $line    = sprintf(
            "[%s] [%s] %s in %s:%d\n",
            date('Y-m-d H:i:s'),
            $context,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    } catch (Throwable $ignored) {
        // Never crash during error logging
    }
}

/**
 * Returns the supported server-side page sizes.
 *
 * @return array<int, int>
 */
function allowed_per_page_options(): array
{
    return [10, 20, 50, 100];
}

/**
 * Resolves and validates the requested per-page size against allowed values.
 */
function resolve_per_page(int $defaultPerPage = 20, string $param = 'per_page'): int
{
    $allowed = allowed_per_page_options();
    if (isset($_GET[$param]) && is_scalar($_GET[$param])) {
        $requested = (int) $_GET[$param];
        if (in_array($requested, $allowed, true)) {
            return $requested;
        }
    }
    if (in_array($defaultPerPage, $allowed, true)) {
        return $defaultPerPage;
    }
    return 20;
}

/**
 * Computes pagination metadata for list views.
 *
 * @return array{page: int, per_page: int, total_rows: int, total_pages: int, offset: int, from_row: int, to_row: int, per_page_param: string}
 */
function paginate_params(
    int $totalRows,
    int $perPage = 20,
    string $pageParam = 'page',
    string $perPageParam = 'per_page'
): array {
    $resolvedPerPage = resolve_per_page($perPage, $perPageParam);
    $totalRows       = max(0, $totalRows);
    $totalPages      = max(1, (int) ceil($totalRows / $resolvedPerPage));
    $page            = isset($_GET[$pageParam]) ? (int) $_GET[$pageParam] : 1;
    $page            = max(1, min($totalPages, $page));

    $fromRow = $totalRows === 0 ? 0 : (($page - 1) * $resolvedPerPage) + 1;
    $toRow   = $totalRows === 0 ? 0 : min($totalRows, $page * $resolvedPerPage);

    return [
        'page'           => $page,
        'per_page'       => $resolvedPerPage,
        'total_rows'     => $totalRows,
        'total_pages'    => $totalPages,
        'offset'         => ($page - 1) * $resolvedPerPage,
        'from_row'       => $fromRow,
        'to_row'         => $toRow,
        'per_page_param' => $perPageParam,
    ];
}

/**
 * Renders accessible Bootstrap 5 pagination links with per-page selector (10/20/50/100)
 * and First/Previous/Numbered/Next/Last controls while preserving active query parameters.
 */
function render_pagination(string $route, array $meta, array $queryParams = [], string $pageParam = 'page'): string
{
    $totalRows    = (int) ($meta['total_rows'] ?? 0);
    $current      = (int) ($meta['page'] ?? 1);
    $totalPages   = (int) ($meta['total_pages'] ?? 1);
    $perPage      = (int) ($meta['per_page'] ?? 20);
    $fromRow      = (int) ($meta['from_row'] ?? 0);
    $toRow        = (int) ($meta['to_row'] ?? 0);
    $perPageParam = (string) ($meta['per_page_param'] ?? 'per_page');

    $cleanParams = array_filter($queryParams, static fn($v): bool => $v !== '' && $v !== null && $v !== 0);
    unset($cleanParams[$pageParam]);
    $cleanParams[$perPageParam] = $perPage;

    $buildUrl = static function (int $targetPage) use ($route, $cleanParams, $pageParam): string {
        $params             = $cleanParams;
        $params[$pageParam] = $targetPage;
        return url($route) . '?' . http_build_query($params);
    };

    $start = max(1, $current - 2);
    $end   = min($totalPages, $current + 2);

    $html  = '<div class="dpms-pagination-bar d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-2 border-top no-print">';
    $html .= '<div class="text-muted small">';
    if ($totalRows === 0) {
        $html .= 'Showing <strong>0</strong> records';
    } else {
        $html .= 'Showing <strong>' . $fromRow . '&ndash;' . $toRow . '</strong> of <strong>' . $totalRows . '</strong> records'
            . ' &middot; Page <strong>' . $current . '</strong> of <strong>' . $totalPages . '</strong>';
    }
    $html .= '</div>';

    $html .= '<div class="d-flex flex-wrap align-items-center gap-2">';

    // Per-page selector (resets page to 1 cleanly on change)
    $perPageParams = $cleanParams;
    unset($perPageParams[$perPageParam]);
    $html .= '<form method="get" action="' . e(url($route)) . '" class="d-inline-flex align-items-center gap-1 m-0 dpms-per-page-form">';
    foreach ($perPageParams as $k => $v) {
        if (is_scalar($v)) {
            $html .= '<input type="hidden" name="' . e((string) $k) . '" value="' . e((string) $v) . '">';
        }
    }
    $html .= '<label class="text-muted small mb-0 text-nowrap" for="perPage_' . e(md5($route . $perPageParam)) . '">Rows:</label>';
    $html .= '<select id="perPage_' . e(md5($route . $perPageParam)) . '" name="' . e($perPageParam) . '" class="form-select form-select-sm dpms-per-page-select" style="width:auto;" aria-label="Records per page">';
    foreach (allowed_per_page_options() as $optSize) {
        $html .= '<option value="' . $optSize . '"' . ($perPage === $optSize ? ' selected' : '') . '>' . $optSize . '</option>';
    }
    $html .= '</select>';
    $html .= '<noscript><button type="submit" class="btn btn-outline-secondary btn-sm">Go</button></noscript>';
    $html .= '</form>';

    if ($totalPages > 1) {
        $html .= '<nav aria-label="Table pagination">';
        $html .= '<ul class="pagination pagination-sm mb-0">';

        $prevDisabled = $current <= 1 ? ' disabled' : '';
        $html .= '<li class="page-item' . $prevDisabled . '"><a class="page-link" href="' . e($buildUrl(1)) . '" aria-label="First page" title="First page">&laquo;&laquo;</a></li>';
        $html .= '<li class="page-item' . $prevDisabled . '"><a class="page-link" href="' . e($buildUrl(max(1, $current - 1))) . '" aria-label="Previous page" title="Previous page">&lsaquo; Prev</a></li>';

        if ($start > 1) {
            $html .= '<li class="page-item"><a class="page-link" href="' . e($buildUrl(1)) . '">1</a></li>';
            if ($start > 2) {
                $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            }
        }

        for ($p = $start; $p <= $end; $p++) {
            $active = $p === $current ? ' active' : '';
            $html .= '<li class="page-item' . $active . '"><a class="page-link" href="' . e($buildUrl($p)) . '">' . $p . '</a></li>';
        }

        if ($end < $totalPages) {
            if ($end < $totalPages - 1) {
                $html .= '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            }
            $html .= '<li class="page-item"><a class="page-link" href="' . e($buildUrl($totalPages)) . '">' . $totalPages . '</a></li>';
        }

        $nextDisabled = $current >= $totalPages ? ' disabled' : '';
        $html .= '<li class="page-item' . $nextDisabled . '"><a class="page-link" href="' . e($buildUrl(min($totalPages, $current + 1))) . '" aria-label="Next page" title="Next page">Next &rsaquo;</a></li>';
        $html .= '<li class="page-item' . $nextDisabled . '"><a class="page-link" href="' . e($buildUrl($totalPages)) . '" aria-label="Last page" title="Last page">&raquo;&raquo;</a></li>';
        $html .= '</ul></nav>';
    }

    $html .= '</div></div>';
    return $html;
}

/**
 * Renders a sortable table column header link.
 */
function sort_link(string $route, string $column, string $label, string $currentSort, string $currentDir, array $queryParams = []): string
{
    $nextDir = ($currentSort === $column && $currentDir === 'asc') ? 'desc' : 'asc';
    $params  = array_filter($queryParams, static fn($v): bool => $v !== '' && $v !== null && $v !== 0);
    $params['sort'] = $column;
    $params['dir']  = $nextDir;
    unset($params['page']);

    $icon = '<i class="bi bi-arrow-down-up text-muted ms-1" style="font-size:0.72rem;"></i>';
    if ($currentSort === $column) {
        $icon = $currentDir === 'asc'
            ? '<i class="bi bi-sort-up text-primary-teal ms-1"></i>'
            : '<i class="bi bi-sort-down text-primary-teal ms-1"></i>';
    }

    $href = url($route) . '?' . http_build_query($params);
    return '<a href="' . e($href) . '" class="text-decoration-none text-reset d-inline-flex align-items-center fw-semibold">' . e($label) . $icon . '</a>';
}

/**
 * Validates minimum password complexity (8+ chars, at least one letter and one digit).
 */
function validate_password_strength(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        return 'Password must include at least one letter and one number.';
    }
    return null;
}

/**
 * Formats a numeric monetary amount with the configured currency symbol.
 */
function format_money(float|int|string|null $amount): string
{
    $val = is_numeric($amount) ? (float) $amount : 0.0;
    return APP_CURRENCY_SYMBOL . number_format($val, 2);
}

/**
 * Neutralizes CSV spreadsheet formula injection characters before export.
 */
function csv_safe_cell(mixed $value): string
{
    $str = (string) ($value ?? '');
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Renders the standardized MedCore "View All" Bootstrap 5 dropdown action menu for table rows.
 *
 * @param array{
 *   id: string,
 *   aria_label: string,
 *   header_title?: string,
 *   header_subtitle?: string,
 *   items: array<int, array<string, mixed>>
 * } $config
 */
function render_table_actions_dropdown(array $config): string
{
    $btnId          = (string) ($config['id'] ?? 'rowActionsBtn');
    $ariaLabel      = (string) ($config['aria_label'] ?? 'View all actions');
    $headerTitle    = trim((string) ($config['header_title'] ?? ''));
    $headerSubtitle = trim((string) ($config['header_subtitle'] ?? ''));
    $rawItems       = $config['items'] ?? [];

    // Normalize dividers so there are never leading, trailing, or consecutive dividers
    $items = [];
    foreach ($rawItems as $item) {
        if (($item['type'] ?? '') === 'divider') {
            if (!empty($items) && ($items[count($items) - 1]['type'] ?? '') !== 'divider') {
                $items[] = $item;
            }
        } else {
            $items[] = $item;
        }
    }
    while (!empty($items) && ($items[count($items) - 1]['type'] ?? '') === 'divider') {
        array_pop($items);
    }

    if (empty($items)) {
        return '';
    }

    $html  = '<div class="dropdown d-inline-block patient-actions-dropdown no-print">';
    $html .= '<button type="button" class="btn btn-outline-primary btn-sm dropdown-toggle patient-actions-toggle"'
        . ' id="' . e($btnId) . '"'
        . ' data-bs-toggle="dropdown"'
        . ' data-bs-popper-config=\'{"strategy":"fixed"}\''
        . ' aria-expanded="false"'
        . ' aria-label="' . e($ariaLabel) . '">';
    $html .= '<i class="bi bi-grid me-1" aria-hidden="true"></i>View All';
    $html .= '</button>';
    $html .= '<ul class="dropdown-menu dropdown-menu-end patient-actions-menu shadow-sm" aria-labelledby="' . e($btnId) . '">';

    if ($headerTitle !== '') {
        $html .= '<li class="dropdown-header patient-actions-header">';
        $html .= '<span class="fw-semibold d-block text-truncate">' . e($headerTitle) . '</span>';
        if ($headerSubtitle !== '') {
            $html .= '<span class="font-monospace opacity-75" style="font-size: 0.7rem;">' . e($headerSubtitle) . '</span>';
        }
        $html .= '</li>';
        $html .= '<li><hr class="dropdown-divider my-1"></li>';
    }

    foreach ($items as $item) {
        $type = (string) ($item['type'] ?? 'link');
        if ($type === 'divider') {
            $html .= '<li><hr class="dropdown-divider my-1"></li>';
            continue;
        }

        if ($type === 'section') {
            $html .= '<li class="dropdown-header text-uppercase text-muted py-1 px-2" style="font-size: 0.66rem; letter-spacing: 0.05em;">' . e((string) ($item['label'] ?? '')) . '</li>';
            continue;
        }

        $iconHtml = !empty($item['icon'])
            ? '<i class="bi ' . e((string) $item['icon']) . (!empty($item['icon_class']) ? ' ' . e((string) $item['icon_class']) : '') . '" aria-hidden="true"></i>'
            : '';
        $labelHtml = '<span>' . e((string) ($item['label'] ?? '')) . '</span>';
        $badgeHtml = '';
        if (!empty($item['badge']['text'])) {
            $badgeHtml = '<span class="badge ' . e((string) ($item['badge']['class'] ?? 'bg-teal-soft')) . ' ms-auto" style="font-size: 0.65rem;">' . e((string) $item['badge']['text']) . '</span>';
        }

        if ($type === 'post') {
            $actionUrl = (string) ($item['action_url'] ?? '');
            $confirm   = isset($item['confirm']) ? (string) $item['confirm'] : '';
            $variant   = isset($item['confirm_variant']) ? (string) $item['confirm_variant'] : 'primary';
            $itemCls   = !empty($item['item_class']) ? ' ' . e((string) $item['item_class']) : '';

            $html .= '<li><form method="post" action="' . e($actionUrl) . '" class="m-0"';
            if ($confirm !== '') {
                $html .= ' data-confirm="' . e($confirm) . '" data-confirm-variant="' . e($variant) . '"';
            }
            $html .= '>';
            $html .= csrf_field();
            foreach (($item['fields'] ?? []) as $fieldName => $fieldVal) {
                $html .= '<input type="hidden" name="' . e((string) $fieldName) . '" value="' . e((string) $fieldVal) . '">';
            }
            $html .= '<button type="submit" class="dropdown-item patient-action-item' . $itemCls . '">' . $iconHtml . $labelHtml . $badgeHtml . '</button>';
            $html .= '</form></li>';
            continue;
        }

        $href    = (string) ($item['href'] ?? '#');
        $itemCls = !empty($item['item_class']) ? ' ' . e((string) $item['item_class']) : '';
        $html   .= '<li><a class="dropdown-item patient-action-item' . $itemCls . '" href="' . e($href) . '">' . $iconHtml . $labelHtml . $badgeHtml . '</a></li>';
    }

    $html .= '</ul></div>';
    return $html;
}
