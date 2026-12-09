<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$jsonFail = static function (int $statusCode, string $message, array $extra = []): never {
    http_response_code($statusCode);
    echo json_encode(array_merge(['ok' => false, 'error' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
};

$currentUser = current_user();
if ($currentUser === null) {
    $jsonFail(401, 'Authentication required.');
}

if ($currentUser['role_slug'] !== ROLE_DOCTOR) {
    log_audit(
        (int) $currentUser['id'],
        'access_denied',
        'medicine_library_api',
        null,
        'Non-doctor role attempted access to medicine library API: ' . $currentUser['role_slug']
    );
    $jsonFail(403, 'Access denied. Only doctors can access their personal medicine library.');
}

$pdo           = get_db();
$doctorProfile = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
if (!$doctorProfile) {
    $jsonFail(403, 'Doctor profile not found.');
}
$ownDoctorId = (int) $doctorProfile['id'];

if (!is_post()) {
    $search = (string) ($_GET['q'] ?? '');
    $limit  = isset($_GET['limit']) ? (int) $_GET['limit'] : 30;
    $limit  = max(1, min(100, $limit));

    $items = get_doctor_medicine_library($pdo, $ownDoctorId, $search, $limit, 0);
    echo json_encode([
        'ok'    => true,
        'items' => $items,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Parse JSON or form-encoded POST payload
$payload     = $_POST;
$contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($contentType, 'application/json') !== false) {
    $rawBody = file_get_contents('php://input');
    $decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}

$submittedCsrf = isset($payload['_csrf_token']) && is_string($payload['_csrf_token'])
    ? $payload['_csrf_token']
    : null;

if (!verify_csrf_token($submittedCsrf)) {
    $jsonFail(403, 'Security validation failed (invalid or expired CSRF token). Please refresh and try again.');
}

$action = (string) ($payload['action'] ?? 'save');

if ($action === 'save' || $action === 'update') {
    if ($action === 'save') {
        unset($payload['template_id'], $payload['id']);
    } else {
        $tid = (int) ($payload['template_id'] ?? ($payload['id'] ?? 0));
        if ($tid <= 0) {
            $jsonFail(422, 'Template ID is required for update.');
        }
        $payload['template_id'] = $tid;
    }

    $res = save_doctor_medicine_template($pdo, $payload, $ownDoctorId, (int) $currentUser['id']);
    if (!$res['ok']) {
        $status = !empty($res['duplicate']) ? 409 : 422;
        $jsonFail($status, $res['error'] ?? 'Unable to save medicine template.', [
            'duplicate'   => !empty($res['duplicate']),
            'existing_id' => $res['existing_id'] ?? null,
        ]);
    }

    echo json_encode([
        'ok'       => true,
        'updated'  => !empty($res['updated']),
        'template' => $res['template'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'delete') {
    $tid = (int) ($payload['template_id'] ?? ($payload['id'] ?? 0));
    $res = delete_doctor_medicine_template($pdo, $ownDoctorId, $tid, (int) $currentUser['id']);
    if (!$res['ok']) {
        $jsonFail(404, $res['error'] ?? 'Unable to delete medicine template.');
    }

    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

$jsonFail(400, 'Unsupported medicine library action.');
