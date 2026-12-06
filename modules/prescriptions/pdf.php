<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/pdf_helper.php';

$currentUser = require_role([ROLE_DOCTOR, ROLE_ADMIN]);
$pdo         = get_db();

$isDoctorUser = ($currentUser['role_slug'] === ROLE_DOCTOR);
$ownDoctorId  = 0;
if ($isDoctorUser) {
    $docProfile  = get_doctor_profile_by_user($pdo, (int) $currentUser['id']);
    $ownDoctorId = $docProfile ? (int) $docProfile['id'] : 0;
}

$rxId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

$stmt = $pdo->prepare(
    'SELECT rx.*, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.blood_group, p.phone AS patient_phone, p.allergies,
            du.full_name AS doctor_name, d.specialization, d.qualification, d.license_number, d.room_number,
            c.consultation_number
     FROM prescriptions rx
     INNER JOIN patients p ON p.id = rx.patient_id
     INNER JOIN doctors d ON d.id = rx.doctor_id
     INNER JOIN users du ON du.id = d.user_id
     LEFT JOIN consultations c ON c.id = rx.consultation_id
     WHERE rx.id = ?
     LIMIT 1'
);
$stmt->execute([$rxId]);
$rx = $stmt->fetch();

if (!$rx) {
    set_flash('warning', 'Prescription record not found.');
    redirect('modules/prescriptions/index.php');
}

if ($isDoctorUser && (int) $rx['doctor_id'] !== $ownDoctorId) {
    log_audit((int) $currentUser['id'], 'access_denied', 'prescription_pdf', $rxId, 'Doctor attempted to download another doctor prescription PDF');
    redirect('unauthorized.php');
}

$itemStmt = $pdo->prepare('SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id ASC');
$itemStmt->execute([$rxId]);
$items = $itemStmt->fetchAll();

log_audit(
    (int) $currentUser['id'],
    'prescription_pdf_downloaded',
    'prescription',
    $rxId,
    sprintf('Downloaded PDF for %s', $rx['prescription_number'])
);

stream_prescription_pdf($rx, $items);
