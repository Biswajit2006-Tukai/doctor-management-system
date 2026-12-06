<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';

$user = current_user();
if ($user === null || !in_array($user['role_slug'], [ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_DOCTOR], true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Unauthorized', 'slots' => []]);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$doctorId = isset($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : 0;
$date     = trim((string) ($_GET['date'] ?? ''));

if ($doctorId <= 0 || $date === '') {
    echo json_encode(['ok' => false, 'error' => 'Doctor and date are required.', 'slots' => []]);
    exit;
}

try {
    $pdo = get_db();

    // Ensure doctor is active and enabled
    $chk = $pdo->prepare(
        "SELECT d.id FROM doctors d
         INNER JOIN users u ON u.id = d.user_id
         WHERE d.id = ? AND u.status = 'active' AND d.is_available = 1
         LIMIT 1"
    );
    $chk->execute([$doctorId]);
    if (!$chk->fetchColumn()) {
        echo json_encode(['ok' => false, 'error' => 'Selected doctor is currently unavailable.', 'slots' => []]);
        exit;
    }

    $slots = get_doctor_available_slots($pdo, $doctorId, $date);
    echo json_encode(['ok' => true, 'slots' => $slots]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to load slots.', 'slots' => []]);
}
