<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Returns the canonical list of global date filter presets.
 *
 * @return array<string, string>
 */
function date_filter_presets(): array
{
    return [
        'today'     => 'Today',
        'yesterday' => 'Yesterday',
        'last_7'    => 'Last 7 Days',
        'last_20'   => 'Last 20 Days',
        'last_30'   => 'Last 30 Days',
        'last_90'   => 'Last 90 Days',
        'last_180'  => 'Last 180 Days',
        'last_365'  => 'Last 365 Days',
        'all'       => 'All Time',
        'custom'    => 'Custom Date Range',
    ];
}

/**
 * Validates a YYYY-MM-DD calendar date strictly in APP_TIMEZONE.
 */
function is_valid_ymd_date(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $tz = app_timezone();
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
    return $dt instanceof DateTimeImmutable && $dt->format('Y-m-d') === $date;
}

/**
 * Computes half-open datetime bounds [from 00:00:00, (to + 1 day) 00:00:00) in APP_TIMEZONE.
 *
 * @return array{from_datetime: string, to_exclusive_datetime: string}
 */
function compute_date_bounds(string $from, string $to): array
{
    $tz     = app_timezone();
    $fromDt = $from !== '' ? ($from . ' 00:00:00') : '';
    $toExcl = '';

    if ($to !== '' && is_valid_ymd_date($to)) {
        $dt     = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $tz);
        $toExcl = $dt->add(new DateInterval('P1D'))->format('Y-m-d') . ' 00:00:00';
    }

    return [
        'from_datetime'         => $fromDt,
        'to_exclusive_datetime' => $toExcl,
    ];
}

/**
 * Resolves a global date filter state from GET/array input using APP_TIMEZONE.
 *
 * @param array<string, mixed>|null $source
 * @return array{
 *   preset: string,
 *   preset_label: string,
 *   from: string,
 *   to: string,
 *   raw_from: string,
 *   raw_to: string,
 *   from_datetime: string,
 *   to_exclusive_datetime: string,
 *   active: bool,
 *   is_default: bool,
 *   summary_label: string,
 *   error: ?string
 * }
 */
function resolve_date_filter(?array $source = null, string $defaultPreset = 'all', string $prefix = ''): array
{
    $input   = $source ?? $_GET;
    $presets = date_filter_presets();
    if (!isset($presets[$defaultPreset])) {
        $defaultPreset = 'all';
    }

    $presetKey = $prefix . 'date_preset';
    $fromKey   = $prefix . 'from';
    $toKey     = $prefix . 'to';

    $rawPreset = isset($input[$presetKey]) && is_scalar($input[$presetKey])
        ? trim((string) $input[$presetKey])
        : '';
    $rawFrom   = isset($input[$fromKey]) && is_scalar($input[$fromKey])
        ? trim((string) $input[$fromKey])
        : '';
    $rawTo     = isset($input[$toKey]) && is_scalar($input[$toKey])
        ? trim((string) $input[$toKey])
        : '';

    if ($rawPreset === '') {
        $preset = ($rawFrom !== '' || $rawTo !== '') ? 'custom' : $defaultPreset;
    } elseif (isset($presets[$rawPreset])) {
        $preset = $rawPreset;
    } else {
        $preset = $defaultPreset;
    }

    $tz    = app_timezone();
    $today = (new DateTimeImmutable('now', $tz))->setTime(0, 0, 0);
    $from  = '';
    $to    = '';
    $error = null;

    if ($preset === 'today') {
        $d    = $today->format('Y-m-d');
        $from = $d;
        $to   = $d;
    } elseif ($preset === 'yesterday') {
        $d    = $today->sub(new DateInterval('P1D'))->format('Y-m-d');
        $from = $d;
        $to   = $d;
    } elseif (in_array($preset, ['last_7', 'last_20', 'last_30', 'last_90', 'last_180', 'last_365'], true)) {
        $daysMap = [
            'last_7'   => 6,
            'last_20'  => 19,
            'last_30'  => 29,
            'last_90'  => 89,
            'last_180' => 179,
            'last_365' => 364,
        ];
        $from = $today->sub(new DateInterval('P' . $daysMap[$preset] . 'D'))->format('Y-m-d');
        $to   = $today->format('Y-m-d');
    } elseif ($preset === 'all') {
        $from = '';
        $to   = '';
    } else {
        // Custom Date Range — any valid date range allowed without artificial day caps
        if ($rawFrom !== '' && !is_valid_ymd_date($rawFrom)) {
            $error = 'Start date must be a valid YYYY-MM-DD calendar date.';
        } elseif ($rawTo !== '' && !is_valid_ymd_date($rawTo)) {
            $error = 'End date must be a valid YYYY-MM-DD calendar date.';
        } elseif ($rawFrom !== '' && $rawTo !== '' && $rawFrom > $rawTo) {
            $error = sprintf('Invalid date range: Start date (%s) cannot be after End date (%s).', $rawFrom, $rawTo);
        } else {
            $from = $rawFrom;
            $to   = $rawTo;
            if ($from === '' && $to === '') {
                $preset = 'all';
            }
        }
    }

    $bounds = compute_date_bounds($from, $to);
    $active = ($from !== '' || $to !== '');

    if ($error !== null) {
        $summary = 'Invalid date filter';
    } elseif ($preset === 'all') {
        $summary = 'All Time';
    } elseif ($preset === 'today') {
        $summary = 'Today (' . $from . ')';
    } elseif ($preset === 'yesterday') {
        $summary = 'Yesterday (' . $from . ')';
    } elseif ($from !== '' && $to !== '') {
        $summary = ($preset !== 'custom' ? $presets[$preset] . ': ' : '') . $from . ' to ' . $to;
    } elseif ($from !== '') {
        $summary = 'From ' . $from . ' onwards';
    } else {
        $summary = 'Up to ' . $to;
    }

    return [
        'preset'                => $preset,
        'preset_label'          => $presets[$preset] ?? 'Custom Date Range',
        'from'                  => $from,
        'to'                    => $to,
        'raw_from'              => $rawFrom,
        'raw_to'                => $rawTo,
        'from_datetime'         => $bounds['from_datetime'],
        'to_exclusive_datetime' => $bounds['to_exclusive_datetime'],
        'active'                => $active,
        'is_default'            => ($preset === $defaultPreset && $error === null),
        'summary_label'         => $summary,
        'error'                 => $error,
    ];
}

/**
 * Appends index-friendly date range conditions to a SQL WHERE clause using prepared parameters.
 * Never wraps indexed timestamp/datetime columns in DATE().
 *
 * @param array<string, mixed> $dateState
 * @param array<int, mixed> $params
 */
function date_filter_apply_sql(
    string $columnSql,
    array $dateState,
    string $columnType,
    string &$whereSql,
    array &$params
): void {
    if (!empty($dateState['error'])) {
        $whereSql .= ' AND 1 = 0';
        return;
    }
    if (empty($dateState['active'])) {
        return;
    }

    if ($columnType === 'date') {
        if ($dateState['from'] !== '') {
            $whereSql .= " AND {$columnSql} >= ?";
            $params[]  = $dateState['from'];
        }
        if ($dateState['to'] !== '') {
            $whereSql .= " AND {$columnSql} <= ?";
            $params[]  = $dateState['to'];
        }
        return;
    }

    if ($dateState['from_datetime'] !== '') {
        $whereSql .= " AND {$columnSql} >= ?";
        $params[]  = $dateState['from_datetime'];
    }
    if ($dateState['to_exclusive_datetime'] !== '') {
        $whereSql .= " AND {$columnSql} < ?";
        $params[]  = $dateState['to_exclusive_datetime'];
    }
}

/**
 * Extracts URL query parameters representing the active date filter.
 *
 * @param array<string, mixed> $dateState
 * @return array<string, string>
 */
function date_filter_query_params(array $dateState, string $prefix = ''): array
{
    $out = [];
    if (!empty($dateState['preset'])) {
        $out[$prefix . 'date_preset'] = (string) $dateState['preset'];
    }
    if ($dateState['preset'] === 'custom') {
        if (($dateState['from'] ?? '') !== '') {
            $out[$prefix . 'from'] = (string) $dateState['from'];
        }
        if (($dateState['to'] ?? '') !== '') {
            $out[$prefix . 'to'] = (string) $dateState['to'];
        }
    }
    return $out;
}

/**
 * Renders the reusable MedCore Global Date Filter Bar (quick presets + custom date range).
 * Must be placed inside an active <form method="get">.
 *
 * @param array{
 *   state: array<string, mixed>,
 *   clear_href: string,
 *   prefix?: string,
 *   label?: string,
 *   hide_presets?: array<int, string>
 * } $config
 */
function render_date_filter_bar(array $config): string
{
    $state       = $config['state'];
    $clearHref   = (string) ($config['clear_href'] ?? '#');
    $prefix      = (string) ($config['prefix'] ?? '');
    $label       = trim((string) ($config['label'] ?? 'Date Range'));
    $hidePresets = $config['hide_presets'] ?? [];

    $presets     = date_filter_presets();
    $fromName    = $prefix . 'from';
    $toName      = $prefix . 'to';
    $presetName  = $prefix . 'date_preset';
    $fromVal     = ($state['error'] !== null) ? (string) ($state['raw_from'] ?? '') : (string) ($state['from'] ?? '');
    $toVal       = ($state['error'] !== null) ? (string) ($state['raw_to'] ?? '') : (string) ($state['to'] ?? '');
    $curPreset   = (string) ($state['preset'] ?? 'all');

    $html  = '<div class="dpms-date-filter-panel rounded border p-2 p-md-3 mt-2" data-date-filter-panel>';
    $html .= '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">';
    $html .= '<div class="d-flex flex-wrap align-items-center gap-2">';
    $html .= '<span class="small fw-semibold"><i class="bi bi-calendar-range me-1 text-primary-teal"></i>' . e($label) . '</span>';
    $html .= '<span class="badge ' . ($state['active'] ? 'bg-teal-soft' : 'badge-neutral') . '">' . e((string) $state['summary_label']) . '</span>';
    $html .= '</div>';
    $html .= '<a href="' . e($clearHref) . '" class="btn btn-outline-danger btn-sm py-0 px-2"><i class="bi bi-x-lg me-1"></i>Clear Filter</a>';
    $html .= '</div>';

    // Quick preset pills
    $html .= '<div class="rx-quick-chips mb-2" role="group" aria-label="Quick date filters">';
    foreach ($presets as $pKey => $pLabel) {
        if ($pKey === 'custom' || in_array($pKey, $hidePresets, true)) {
            continue;
        }
        $isSelected = ($curPreset === $pKey && empty($state['error']));
        $html .= '<button type="submit" name="' . e($presetName) . '" value="' . e($pKey) . '" class="btn btn-sm rx-quick-chip' . ($isSelected ? ' is-selected' : '') . '">';
        $html .= e($pLabel);
        $html .= '</button>';
    }
    $html .= '</div>';

    // Custom Date Range inputs + Apply
    $html .= '<div class="row g-2 align-items-end">';
    $html .= '<div class="col-6 col-sm-4 col-md-3">';
    $html .= '<label class="form-label small fw-semibold mb-1" for="' . e($fromName) . '">Start Date</label>';
    $html .= '<input type="date" class="form-control form-control-sm dpms-df-from" id="' . e($fromName) . '" name="' . e($fromName) . '" value="' . e($fromVal) . '">';
    $html .= '</div>';
    $html .= '<div class="col-6 col-sm-4 col-md-3">';
    $html .= '<label class="form-label small fw-semibold mb-1" for="' . e($toName) . '">End Date</label>';
    $html .= '<input type="date" class="form-control form-control-sm dpms-df-to" id="' . e($toName) . '" name="' . e($toName) . '" value="' . e($toVal) . '">';
    $html .= '</div>';
    $html .= '<div class="col-12 col-sm-4 col-md-auto d-flex gap-2">';
    $html .= '<button type="submit" name="' . e($presetName) . '" value="custom" class="btn btn-primary btn-sm"><i class="bi bi-funnel me-1"></i>Apply Filter</button>';
    $html .= '</div>';
    $html .= '</div>';

    if (!empty($state['error'])) {
        $html .= '<div class="alert alert-danger py-1 px-2 small mt-2 mb-0"><i class="bi bi-exclamation-triangle-fill me-1"></i>' . e((string) $state['error']) . '</div>';
    }

    $html .= '</div>';
    return $html;
}
