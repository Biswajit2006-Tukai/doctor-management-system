<?php
declare(strict_types=1);

if (!defined('APP_BOOTSTRAPPED')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}

/**
 * Fetches the doctor profile joined with user details for a given user ID.
 */
function get_doctor_profile_by_user(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT d.*, u.full_name, u.username, u.email, u.phone, u.status AS user_status
         FROM doctors d
         INNER JOIN users u ON u.id = d.user_id
         WHERE d.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Checks whether a patient belongs to the given doctor's clinical panel
 * (has at least one appointment, consultation, or prescription with that doctor).
 */
function doctor_owns_patient(PDO $pdo, int $doctorId, int $patientId): bool
{
    if ($doctorId <= 0 || $patientId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare(
        'SELECT 1 FROM (
            SELECT id FROM appointments WHERE doctor_id = ? AND patient_id = ? LIMIT 1
         ) AS a
         UNION ALL
         SELECT 1 FROM (
            SELECT id FROM consultations WHERE doctor_id = ? AND patient_id = ? LIMIT 1
         ) AS c
         UNION ALL
         SELECT 1 FROM (
            SELECT id FROM prescriptions WHERE doctor_id = ? AND patient_id = ? LIMIT 1
         ) AS p
         LIMIT 1'
    );
    $stmt->execute([$doctorId, $patientId, $doctorId, $patientId, $doctorId, $patientId]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Returns Bootstrap badge metadata for a consultation status.
 *
 * @return array{label: string, badge: string}
 */
function consultation_status_meta(string $status): array
{
    return match ($status) {
        'completed'   => ['label' => 'Completed', 'badge' => 'status-completed'],
        'in_progress' => ['label' => 'In Progress', 'badge' => 'status-in-progress'],
        default       => ['label' => ucfirst(str_replace('_', ' ', $status)), 'badge' => 'neutral'],
    };
}

/**
 * Returns food instruction options for prescription medicine items.
 *
 * @return array<string, string>
 */
function food_instruction_options(): array
{
    return [
        'after_food'    => 'After Food',
        'before_food'   => 'Before Food',
        'with_food'     => 'With Food',
        'empty_stomach' => 'Empty Stomach',
        'as_directed'   => 'As Directed',
    ];
}

/**
 * Maps a food instruction code to its human-readable label.
 */
function food_instruction_label(?string $code): string
{
    if ($code === null || trim($code) === '') {
        return 'After Food';
    }
    $options = food_instruction_options();
    return $options[$code] ?? ucfirst(str_replace('_', ' ', $code));
}

/**
 * Generates a unique consultation number (CON-YYYYMMDD-NNNN).
 */
function generate_consultation_number(PDO $pdo): string
{
    $date = date('Ymd');
    $seq  = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM consultations')->fetchColumn()) + 1;

    for ($i = 0; $i < 25; $i++) {
        $candidate = sprintf('CON-%s-%04d', $date, $seq + $i);
        $chk       = $pdo->prepare('SELECT COUNT(*) FROM consultations WHERE consultation_number = ?');
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return sprintf('CON-%s-%s', $date, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Generates a unique electronic prescription number (RX-YYYYMMDD-NNNN).
 */
function generate_prescription_number(PDO $pdo): string
{
    $date = date('Ymd');
    $seq  = ((int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM prescriptions')->fetchColumn()) + 1;

    for ($i = 0; $i < 25; $i++) {
        $candidate = sprintf('RX-%s-%04d', $date, $seq + $i);
        $chk       = $pdo->prepare('SELECT COUNT(*) FROM prescriptions WHERE prescription_number = ?');
        $chk->execute([$candidate]);
        if ((int) $chk->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return sprintf('RX-%s-%s', $date, strtoupper(bin2hex(random_bytes(3))));
}

/**
 * Fetches arrived / waiting / in-consultation appointments for a doctor ready for consultation.
 *
 * @return array<int, array<string, mixed>>
 */
function get_arrived_patients_for_doctor(PDO $pdo, int $doctorId): array
{
    if ($doctorId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        "SELECT a.*, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.phone AS patient_phone,
                p.allergies, c.id AS existing_consultation_id, c.status AS consultation_status, c.consultation_number
         FROM appointments a
         INNER JOIN patients p ON p.id = a.patient_id
         LEFT JOIN consultations c ON c.appointment_id = a.id
         WHERE a.doctor_id = ?
           AND a.status IN ('arrived', 'waiting', 'checked_in', 'in_consultation', 'in_progress')
         ORDER BY
           CASE WHEN a.appointment_date = CURDATE() THEN 0 ELSE 1 END ASC,
           a.appointment_date DESC,
           CASE a.status
             WHEN 'in_consultation' THEN 1
             WHEN 'in_progress' THEN 1
             WHEN 'waiting' THEN 2
             WHEN 'checked_in' THEN 2
             WHEN 'arrived' THEN 3
             ELSE 4
           END ASC,
           COALESCE(a.token_number, 999999) ASC,
           a.appointment_time ASC"
    );
    $stmt->execute([$doctorId]);
    return $stmt->fetchAll();
}

/**
 * Fetches patients that belong to a doctor's panel (assigned via appointment, consultation, or prescription).
 *
 * @return array<int, array<string, mixed>>
 */
function get_doctor_patients_list(PDO $pdo, int $doctorId): array
{
    if ($doctorId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT p.id, p.patient_code, p.first_name, p.last_name, p.date_of_birth, p.gender, p.blood_group, p.phone, p.allergies
         FROM patients p
         WHERE EXISTS (SELECT 1 FROM appointments a WHERE a.patient_id = p.id AND a.doctor_id = ?)
            OR EXISTS (SELECT 1 FROM consultations c WHERE c.patient_id = p.id AND c.doctor_id = ?)
            OR EXISTS (SELECT 1 FROM prescriptions rx WHERE rx.patient_id = p.id AND rx.doctor_id = ?)
         ORDER BY p.last_name ASC, p.first_name ASC'
    );
    $stmt->execute([$doctorId, $doctorId, $doctorId]);
    return $stmt->fetchAll();
}

/**
 * Resolves active in-progress consultations and open appointments for a doctor's patients
 * so My Patients -> Start Consultation links directly to the right visit without duplicates.
 *
 * @param array<int, int|string> $patientIds
 * @return array<int, array{consultation_id: ?int, appointment_id: ?int, href: string}>
 */
function resolve_doctor_patient_consultation_map(PDO $pdo, int $doctorId, array $patientIds): array
{
    $cleanIds = [];
    foreach ($patientIds as $pid) {
        $id = (int) $pid;
        if ($id > 0) {
            $cleanIds[$id] = $id;
        }
    }
    $cleanIds = array_values($cleanIds);

    $result = [];
    if ($doctorId <= 0 || empty($cleanIds)) {
        return $result;
    }

    foreach ($cleanIds as $id) {
        $result[$id] = [
            'consultation_id' => null,
            'appointment_id'  => null,
            'href'            => 'modules/consultations/form.php?patient_id=' . $id,
        ];
    }

    $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));

    // 1. Check for existing in-progress consultations (prefer most recently updated / created)
    $conSql = "SELECT id, patient_id, appointment_id
               FROM consultations
               WHERE doctor_id = ?
                 AND patient_id IN ($placeholders)
                 AND status = 'in_progress'
               ORDER BY updated_at DESC, id DESC";
    $conStmt = $pdo->prepare($conSql);
    $conStmt->execute(array_merge([$doctorId], $cleanIds));
    foreach ($conStmt->fetchAll() as $row) {
        $pid = (int) $row['patient_id'];
        if ($result[$pid]['consultation_id'] === null) {
            $result[$pid]['consultation_id'] = (int) $row['id'];
            if (!empty($row['appointment_id'])) {
                $result[$pid]['appointment_id'] = (int) $row['appointment_id'];
            }
        }
    }

    // 2. Check for active/open appointments without a completed consultation
    $apptSql = "SELECT a.id, a.patient_id, c.id AS linked_consultation_id, c.status AS linked_consultation_status
                FROM appointments a
                LEFT JOIN consultations c ON c.appointment_id = a.id
                WHERE a.doctor_id = ?
                  AND a.patient_id IN ($placeholders)
                  AND a.status IN ('in_consultation', 'in_progress', 'waiting', 'checked_in', 'arrived', 'confirmed', 'scheduled')
                  AND (c.id IS NULL OR c.status != 'completed')
                ORDER BY
                  CASE
                    WHEN a.appointment_date = CURDATE() THEN 0
                    WHEN a.appointment_date > CURDATE() THEN 1
                    ELSE 2
                  END ASC,
                  CASE a.status
                    WHEN 'in_consultation' THEN 1
                    WHEN 'in_progress' THEN 1
                    WHEN 'waiting' THEN 2
                    WHEN 'checked_in' THEN 2
                    WHEN 'arrived' THEN 3
                    WHEN 'confirmed' THEN 4
                    ELSE 5
                  END ASC,
                  a.appointment_date ASC,
                  a.appointment_time ASC,
                  a.id DESC";
    $apptStmt = $pdo->prepare($apptSql);
    $apptStmt->execute(array_merge([$doctorId], $cleanIds));
    foreach ($apptStmt->fetchAll() as $row) {
        $pid = (int) $row['patient_id'];
        if ($result[$pid]['appointment_id'] === null) {
            $result[$pid]['appointment_id'] = (int) $row['id'];
            if ($result[$pid]['consultation_id'] === null && !empty($row['linked_consultation_id'])) {
                $result[$pid]['consultation_id'] = (int) $row['linked_consultation_id'];
            }
        }
    }

    // Build canonical consultation form URL
    foreach ($result as $pid => $ctx) {
        if ($ctx['consultation_id'] !== null) {
            $result[$pid]['href'] = 'modules/consultations/form.php?id=' . $ctx['consultation_id'] . '&patient_id=' . $pid;
        } elseif ($ctx['appointment_id'] !== null) {
            $result[$pid]['href'] = 'modules/consultations/form.php?appointment_id=' . $ctx['appointment_id'] . '&patient_id=' . $pid;
        }
    }

    return $result;
}

/**
 * Resolves consultation/appointment context for a single (doctor, patient) pair.
 *
 * @return array{consultation_id: ?int, appointment_id: ?int, href: string}
 */
function resolve_doctor_patient_consultation_context(PDO $pdo, int $doctorId, int $patientId): array
{
    $map = resolve_doctor_patient_consultation_map($pdo, $doctorId, [$patientId]);
    return $map[$patientId] ?? [
        'consultation_id' => null,
        'appointment_id'  => null,
        'href'            => 'modules/consultations/form.php?patient_id=' . $patientId,
    ];
}

/**
 * Fetches past consultations, prescriptions, and appointments for a patient (optionally scoped to a doctor).
 *
 * @return array{appointments: array, consultations: array, prescriptions: array}
 */
function get_patient_clinical_history(PDO $pdo, int $patientId, ?int $restrictDoctorId = null): array
{
    $apptSql = 'SELECT a.*, u.full_name AS doctor_name, d.specialization
                FROM appointments a
                INNER JOIN doctors d ON d.id = a.doctor_id
                INNER JOIN users u ON u.id = d.user_id
                WHERE a.patient_id = ?';
    $apptParams = [$patientId];
    if ($restrictDoctorId !== null) {
        $apptSql .= ' AND a.doctor_id = ?';
        $apptParams[] = $restrictDoctorId;
    }
    $apptSql .= ' ORDER BY a.appointment_date DESC, a.appointment_time DESC LIMIT 20';
    $apptStmt = $pdo->prepare($apptSql);
    $apptStmt->execute($apptParams);

    $conSql = 'SELECT c.*, u.full_name AS doctor_name, d.specialization, a.appointment_number, a.appointment_date
               FROM consultations c
               INNER JOIN doctors d ON d.id = c.doctor_id
               INNER JOIN users u ON u.id = d.user_id
               LEFT JOIN appointments a ON a.id = c.appointment_id
               WHERE c.patient_id = ?';
    $conParams = [$patientId];
    if ($restrictDoctorId !== null) {
        $conSql .= ' AND c.doctor_id = ?';
        $conParams[] = $restrictDoctorId;
    }
    $conSql .= ' ORDER BY c.created_at DESC, c.id DESC LIMIT 20';
    $conStmt = $pdo->prepare($conSql);
    $conStmt->execute($conParams);

    $rxSql = 'SELECT rx.*, u.full_name AS doctor_name, c.consultation_number,
                     (SELECT COUNT(*) FROM prescription_items pi WHERE pi.prescription_id = rx.id) AS item_count
              FROM prescriptions rx
              INNER JOIN doctors d ON d.id = rx.doctor_id
              INNER JOIN users u ON u.id = d.user_id
              LEFT JOIN consultations c ON c.id = rx.consultation_id
              WHERE rx.patient_id = ?';
    $rxParams = [$patientId];
    if ($restrictDoctorId !== null) {
        $rxSql .= ' AND rx.doctor_id = ?';
        $rxParams[] = $restrictDoctorId;
    }
    $rxSql .= ' ORDER BY rx.issued_at DESC, rx.id DESC LIMIT 20';
    $rxStmt = $pdo->prepare($rxSql);
    $rxStmt->execute($rxParams);

    return [
        'appointments'  => $apptStmt->fetchAll(),
        'consultations' => $conStmt->fetchAll(),
        'prescriptions' => $rxStmt->fetchAll(),
    ];
}

/**
 * Validates and saves (or completes) a consultation inside a database transaction.
 *
 * @return array{ok: bool, id?: int, consultation_number?: string, status?: string, error?: string}
 */
function save_consultation(PDO $pdo, array $data, int $doctorId, int $actorUserId): array
{
    $consultationId = (int) ($data['consultation_id'] ?? 0);
    $patientId      = (int) ($data['patient_id'] ?? 0);
    $appointmentId  = !empty($data['appointment_id']) ? (int) $data['appointment_id'] : null;
    $mode           = (string) ($data['submit_mode'] ?? 'save');
    $targetStatus   = ($mode === 'complete') ? 'completed' : 'in_progress';

    $chiefComplaint   = trim((string) ($data['chief_complaint'] ?? ''));
    $symptoms         = trim((string) ($data['symptoms'] ?? ''));
    $vitalsBp         = trim((string) ($data['vitals_bp'] ?? ''));
    $vitalsTemp       = trim((string) ($data['vitals_temp'] ?? ''));
    $vitalsPulse      = trim((string) ($data['vitals_pulse'] ?? ''));
    $vitalsWeight     = trim((string) ($data['vitals_weight'] ?? ''));
    $examinationNotes = trim((string) ($data['examination_notes'] ?? ''));
    $diagnosis        = trim((string) ($data['diagnosis'] ?? ''));
    $treatmentPlan    = trim((string) ($data['treatment_plan'] ?? ''));
    $clinicalNotes    = trim((string) ($data['clinical_notes'] ?? ''));
    $followUpDate     = trim((string) ($data['follow_up_date'] ?? ''));

    // Optional patient clinical baseline updates by doctor
    $updatePatientHistory = !empty($data['update_patient_history']);
    $patientAllergies     = trim((string) ($data['patient_allergies'] ?? ''));
    $patientMedHistory    = trim((string) ($data['patient_medical_history'] ?? ''));

    if ($doctorId <= 0) {
        return ['ok' => false, 'error' => 'Doctor profile is required to record consultations.'];
    }
    if ($patientId <= 0) {
        return ['ok' => false, 'error' => 'Please select a valid patient.'];
    }
    if ($chiefComplaint === '' || mb_strlen($chiefComplaint) > 255) {
        return ['ok' => false, 'error' => 'Chief complaint is required (maximum 255 characters).'];
    }
    if ($targetStatus === 'completed' && $diagnosis === '') {
        return ['ok' => false, 'error' => 'Diagnosis is required before completing a consultation.'];
    }
    if ($followUpDate !== '') {
        $fdt = DateTimeImmutable::createFromFormat('Y-m-d', $followUpDate);
        if (!$fdt || $fdt->format('Y-m-d') !== $followUpDate) {
            return ['ok' => false, 'error' => 'Follow-up date must be a valid YYYY-MM-DD date.'];
        }
    }
    if (mb_strlen($vitalsBp) > 20 || mb_strlen($vitalsTemp) > 20 || mb_strlen($vitalsPulse) > 20 || mb_strlen($vitalsWeight) > 20) {
        return ['ok' => false, 'error' => 'Vital sign values must be 20 characters or fewer.'];
    }

    try {
        $pdo->beginTransaction();

        // Verify patient exists
        $patStmt = $pdo->prepare('SELECT id, patient_code, first_name, last_name FROM patients WHERE id = ? LIMIT 1');
        $patStmt->execute([$patientId]);
        $patient = $patStmt->fetch();
        if (!$patient) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Selected patient record was not found.'];
        }

        // Verify appointment ownership if linked
        $appt = null;
        if ($appointmentId !== null) {
            $apptStmt = $pdo->prepare('SELECT * FROM appointments WHERE id = ? FOR UPDATE');
            $apptStmt->execute([$appointmentId]);
            $appt = $apptStmt->fetch();
            if (!$appt) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Linked appointment record was not found.'];
            }
            if ((int) $appt['doctor_id'] !== $doctorId) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Unauthorized: you cannot link another doctor\'s appointment.'];
            }
            if ((int) $appt['patient_id'] !== $patientId) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Linked appointment does not belong to the selected patient.'];
            }
        } elseif (!doctor_owns_patient($pdo, $doctorId, $patientId)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Unauthorized: you can only consult patients assigned to your practice.'];
        }

        $existing = null;
        if ($consultationId > 0) {
            $exStmt = $pdo->prepare('SELECT * FROM consultations WHERE id = ? FOR UPDATE');
            $exStmt->execute([$consultationId]);
            $existing = $exStmt->fetch();
            if (!$existing) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Consultation record not found.'];
            }
            if ((int) $existing['doctor_id'] !== $doctorId) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Unauthorized: you may only modify your own consultations.'];
            }
        } elseif ($appointmentId !== null) {
            $exApptStmt = $pdo->prepare('SELECT * FROM consultations WHERE appointment_id = ? FOR UPDATE');
            $exApptStmt->execute([$appointmentId]);
            $existing = $exApptStmt->fetch() ?: null;
            if ($existing) {
                $consultationId = (int) $existing['id'];
            }
        }

        $completedAt = null;
        if ($targetStatus === 'completed') {
            $completedAt = ($existing && !empty($existing['completed_at']))
                ? $existing['completed_at']
                : date('Y-m-d H:i:s');
        }

        if ($consultationId > 0 && $existing) {
            $consultNumber = $existing['consultation_number'] ?: generate_consultation_number($pdo);
            $upd = $pdo->prepare(
                'UPDATE consultations
                 SET consultation_number = ?, appointment_id = ?, patient_id = ?, chief_complaint = ?, symptoms = ?,
                     vitals_bp = ?, vitals_temp = ?, vitals_pulse = ?, vitals_weight = ?,
                     examination_notes = ?, diagnosis = ?, treatment_plan = ?, clinical_notes = ?,
                     follow_up_date = ?, status = ?, completed_at = ?
                 WHERE id = ? AND doctor_id = ?'
            );
            $upd->execute([
                $consultNumber,
                $appointmentId,
                $patientId,
                $chiefComplaint,
                $symptoms !== '' ? $symptoms : null,
                $vitalsBp !== '' ? $vitalsBp : null,
                $vitalsTemp !== '' ? $vitalsTemp : null,
                $vitalsPulse !== '' ? $vitalsPulse : null,
                $vitalsWeight !== '' ? $vitalsWeight : null,
                $examinationNotes !== '' ? $examinationNotes : null,
                $diagnosis,
                $treatmentPlan !== '' ? $treatmentPlan : null,
                $clinicalNotes !== '' ? $clinicalNotes : null,
                $followUpDate !== '' ? $followUpDate : null,
                $targetStatus,
                $completedAt,
                $consultationId,
                $doctorId,
            ]);
            $savedId = $consultationId;
        } else {
            $consultNumber = generate_consultation_number($pdo);
            $ins = $pdo->prepare(
                'INSERT INTO consultations
                 (consultation_number, appointment_id, patient_id, doctor_id, chief_complaint, symptoms,
                  vitals_bp, vitals_temp, vitals_pulse, vitals_weight,
                  examination_notes, diagnosis, treatment_plan, clinical_notes,
                  follow_up_date, status, completed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $consultNumber,
                $appointmentId,
                $patientId,
                $doctorId,
                $chiefComplaint,
                $symptoms !== '' ? $symptoms : null,
                $vitalsBp !== '' ? $vitalsBp : null,
                $vitalsTemp !== '' ? $vitalsTemp : null,
                $vitalsPulse !== '' ? $vitalsPulse : null,
                $vitalsWeight !== '' ? $vitalsWeight : null,
                $examinationNotes !== '' ? $examinationNotes : null,
                $diagnosis,
                $treatmentPlan !== '' ? $treatmentPlan : null,
                $clinicalNotes !== '' ? $clinicalNotes : null,
                $followUpDate !== '' ? $followUpDate : null,
                $targetStatus,
                $completedAt,
            ]);
            $savedId = (int) $pdo->lastInsertId();
        }

        // Update patient allergies / medical history if doctor chose to update them
        if ($updatePatientHistory) {
            $patUpd = $pdo->prepare('UPDATE patients SET allergies = ?, medical_history_notes = ? WHERE id = ?');
            $patUpd->execute([
                $patientAllergies !== '' ? $patientAllergies : null,
                $patientMedHistory !== '' ? $patientMedHistory : null,
                $patientId,
            ]);
        }

        // Synchronize linked appointment status cleanly
        if ($appt !== null) {
            $nowStr      = date('Y-m-d H:i:s');
            $arrivedAt   = $appt['arrived_at'] ?: $nowStr;
            $startedAt   = $appt['consultation_started_at'] ?: $nowStr;
            $apptCompAt  = $appt['completed_at'];
            $tokenNumber = $appt['token_number'] !== null ? (int) $appt['token_number'] : null;
            $tokenCode   = $appt['token_code'];

            if ($tokenNumber === null) {
                $token       = allocate_doctor_daily_token($pdo, $doctorId, $appt['appointment_date']);
                $tokenNumber = $token['token_number'];
                $tokenCode   = $token['token_code'];
            }

            if ($targetStatus === 'completed') {
                $newApptStatus = 'completed';
                $apptCompAt    = $apptCompAt ?: $nowStr;
            } else {
                $newApptStatus = ($appt['status'] === 'completed') ? 'completed' : 'in_consultation';
            }

            $apptUpd = $pdo->prepare(
                'UPDATE appointments
                 SET status = ?, token_number = ?, token_code = ?,
                     arrived_at = ?, consultation_started_at = ?, completed_at = ?
                 WHERE id = ?'
            );
            $apptUpd->execute([
                $newApptStatus,
                $tokenNumber,
                $tokenCode,
                $arrivedAt,
                $startedAt,
                $apptCompAt,
                (int) $appt['id'],
            ]);
        }

        $pdo->commit();

        log_audit(
            $actorUserId,
            $targetStatus === 'completed' ? 'consultation_completed' : 'consultation_saved',
            'consultation',
            $savedId,
            sprintf('%s (%s) for %s %s (%s)', $consultNumber, $targetStatus, $patient['first_name'], $patient['last_name'], $patient['patient_code'])
        );

        return [
            'ok'                  => true,
            'id'                  => $savedId,
            'consultation_number' => $consultNumber,
            'status'              => $targetStatus,
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('SAVE_CONSULTATION', $e);
        return ['ok' => false, 'error' => 'Unable to save consultation due to a database error.'];
    }
}

/**
 * Returns the configured application DateTimeZone (APP_TIMEZONE, falling back to UTC).
 */
function app_timezone(): DateTimeZone
{
    static $tz = null;
    if ($tz instanceof DateTimeZone) {
        return $tz;
    }

    $tzName = defined('APP_TIMEZONE') ? (string) APP_TIMEZONE : 'UTC';
    try {
        $tz = new DateTimeZone($tzName !== '' ? $tzName : 'UTC');
    } catch (Throwable $e) {
        $tz = new DateTimeZone('UTC');
    }
    return $tz;
}

/**
 * Returns today's calendar date (YYYY-MM-DD) in APP_TIMEZONE.
 */
function prescription_today_date(?DateTimeInterface $now = null): string
{
    $tz = app_timezone();
    $dt = $now !== null
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($tz)
        : new DateTimeImmutable('now', $tz);
    return $dt->format('Y-m-d');
}

/**
 * Extracts the prescription's creation calendar date (YYYY-MM-DD) in APP_TIMEZONE.
 */
function prescription_created_date(array $prescription): ?string
{
    $raw = trim((string) ($prescription['issued_at'] ?? ($prescription['created_at'] ?? '')));
    if ($raw === '') {
        return null;
    }

    $tz = app_timezone();
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
        $dt = DateTimeImmutable::createFromFormat($fmt, $raw, $tz);
        if ($dt instanceof DateTimeImmutable) {
            return $dt->format('Y-m-d');
        }
    }

    try {
        return (new DateTimeImmutable($raw, $tz))->format('Y-m-d');
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Checks whether a prescription can still be edited (only on its creation calendar day in APP_TIMEZONE).
 */
function is_prescription_editable(array $prescription, ?DateTimeInterface $now = null): bool
{
    $createdDate = prescription_created_date($prescription);
    if ($createdDate === null) {
        return false;
    }

    return $createdDate === prescription_today_date($now);
}

/**
 * Returns UI status metadata for a prescription's date-wise lock state.
 *
 * @return array{editable: bool, status: string, label: string, badge: string, icon: string, created_date: ?string}
 */
function prescription_lock_meta(array $prescription, ?DateTimeInterface $now = null): array
{
    $createdDate = prescription_created_date($prescription);
    $editable    = is_prescription_editable($prescription, $now);

    if ($editable) {
        return [
            'editable'     => true,
            'status'       => 'editable',
            'label'        => 'Editable Today',
            'badge'        => 'status-editable',
            'icon'         => 'bi-pencil-square',
            'created_date' => $createdDate,
        ];
    }

    return [
        'editable'     => false,
        'status'       => 'locked',
        'label'        => 'Locked – View Only',
        'badge'        => 'status-locked',
        'icon'         => 'bi-lock-fill',
        'created_date' => $createdDate,
    ];
}

/**
 * Validates and saves (creates or updates) an electronic prescription with multiple medicine items.
 *
 * @return array{ok: bool, id?: int, prescription_number?: string, locked?: bool, updated?: bool, error?: string}
 */
function save_prescription(PDO $pdo, array $data, int $doctorId, int $actorUserId, ?DateTimeInterface $now = null): array
{
    $tz               = app_timezone();
    $nowDt            = $now !== null
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($tz)
        : new DateTimeImmutable('now', $tz);
    $issuedAtStr      = $nowDt->format('Y-m-d H:i:s');

    $prescriptionId   = (int) ($data['prescription_id'] ?? 0);
    $patientId        = (int) ($data['patient_id'] ?? 0);
    $consultationId   = !empty($data['consultation_id']) ? (int) $data['consultation_id'] : null;
    $diagnosisSummary = trim((string) ($data['diagnosis_summary'] ?? ''));
    $followUpDate     = trim((string) ($data['follow_up_date'] ?? ''));
    $notes            = trim((string) ($data['notes'] ?? ''));
    $doctorSignature  = trim((string) ($data['doctor_signature'] ?? ''));
    $itemsInput       = $data['items'] ?? [];

    if ($doctorId <= 0) {
        return ['ok' => false, 'error' => 'Doctor profile is required to issue prescriptions.'];
    }
    if ($patientId <= 0) {
        return ['ok' => false, 'error' => 'Please select a patient.'];
    }
    if ($followUpDate !== '') {
        $fuCheck = validate_followup_date($followUpDate, $nowDt);
        if (!$fuCheck['ok']) {
            return ['ok' => false, 'error' => $fuCheck['error'] ?? 'Follow-up date is invalid.'];
        }
        $followUpDate = (string) $fuCheck['date'];
    }
    if (!is_array($itemsInput) || empty($itemsInput)) {
        return ['ok' => false, 'error' => 'Please add at least one medicine to the prescription.'];
    }

    $allowedFood = array_keys(food_instruction_options());
    $cleanItems  = [];
    foreach ($itemsInput as $idx => $item) {
        if (!is_array($item)) {
            continue;
        }
        $medName   = normalize_medicine_field((string) ($item['medication_name'] ?? ''));
        $strength  = normalize_medicine_field((string) ($item['strength'] ?? ''));
        $dosage    = normalize_medicine_field((string) ($item['dosage'] ?? ''));
        $frequency = normalize_medicine_field((string) ($item['frequency'] ?? ''));
        $durRaw    = normalize_medicine_field((string) ($item['duration'] ?? ''));
        $durValRaw = trim((string) ($item['duration_value'] ?? ''));
        $qtyRaw    = normalize_medicine_field((string) ($item['quantity'] ?? ''));
        $qtyValRaw = trim((string) ($item['quantity_value'] ?? ''));
        $food      = trim((string) ($item['food_instruction'] ?? 'after_food'));
        $inst      = trim((string) ($item['instructions'] ?? ''));
        $saveToLib = !empty($item['save_to_library']);

        // Skip completely blank trailing rows
        if ($medName === '' && $strength === '' && $dosage === '' && $frequency === '' && $durRaw === '' && $durValRaw === '' && $qtyRaw === '' && $qtyValRaw === '' && $inst === '') {
            continue;
        }
        if ($medName === '' || $dosage === '' || $frequency === '') {
            return ['ok' => false, 'error' => sprintf('Medicine row #%d requires medicine name, dosage, frequency, and duration.', $idx + 1)];
        }

        $durResolved = resolve_duration_input($item);
        if (!$durResolved['ok']) {
            return ['ok' => false, 'error' => sprintf('Medicine row #%d: %s', $idx + 1, $durResolved['error'] ?? 'Invalid duration.')];
        }
        $qtyResolved = resolve_quantity_input($item);
        if (!$qtyResolved['ok']) {
            return ['ok' => false, 'error' => sprintf('Medicine row #%d: %s', $idx + 1, $qtyResolved['error'] ?? 'Invalid quantity.')];
        }

        if (!in_array($food, $allowedFood, true)) {
            $food = 'after_food';
        }

        $cleanItems[] = [
            'medication_name'  => mb_substr($medName, 0, 150),
            'strength'         => $strength !== '' ? mb_substr($strength, 0, 60) : null,
            'dosage'           => mb_substr($dosage, 0, 80),
            'frequency'        => mb_substr($frequency, 0, 80),
            'duration'         => mb_substr((string) $durResolved['text'], 0, 80),
            'quantity'         => $qtyResolved['text'] !== null ? mb_substr((string) $qtyResolved['text'], 0, 40) : null,
            'food_instruction' => $food,
            'instructions'     => $inst !== '' ? mb_substr($inst, 0, 255) : null,
            'save_to_library'  => $saveToLib,
        ];
    }

    if (empty($cleanItems)) {
        return ['ok' => false, 'error' => 'Please add at least one complete medicine entry.'];
    }

    try {
        $pdo->beginTransaction();

        // Fetch doctor details for default signature
        $docStmt = $pdo->prepare(
            'SELECT d.id, d.qualification, d.signature_text, u.full_name
             FROM doctors d
             INNER JOIN users u ON u.id = d.user_id
             WHERE d.id = ? LIMIT 1'
        );
        $docStmt->execute([$doctorId]);
        $docRow = $docStmt->fetch();
        if (!$docRow) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Doctor profile not found.'];
        }
        if ($doctorSignature === '') {
            $doctorSignature = $docRow['signature_text']
                ?: ($docRow['full_name'] . (!empty($docRow['qualification']) ? ', ' . $docRow['qualification'] : ''));
        }

        // Verify patient exists & belongs to doctor
        $patStmt = $pdo->prepare('SELECT id, patient_code, first_name, last_name FROM patients WHERE id = ? LIMIT 1');
        $patStmt->execute([$patientId]);
        $patient = $patStmt->fetch();
        if (!$patient) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Selected patient not found.'];
        }
        if (!doctor_owns_patient($pdo, $doctorId, $patientId)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Unauthorized: you can only prescribe for your own patients.'];
        }

        // Verify consultation ownership & patient match if linked
        $conRow = null;
        if ($consultationId !== null) {
            $conStmt = $pdo->prepare('SELECT id, consultation_number, patient_id, doctor_id, diagnosis, follow_up_date FROM consultations WHERE id = ? LIMIT 1');
            $conStmt->execute([$consultationId]);
            $conRow = $conStmt->fetch();
            if (!$conRow) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Linked consultation record was not found.'];
            }
            if ((int) $conRow['doctor_id'] !== $doctorId) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Unauthorized: you cannot link another doctor\'s consultation.'];
            }
            if ((int) $conRow['patient_id'] !== $patientId) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Linked consultation does not belong to the selected patient.'];
            }
            if ($diagnosisSummary === '' && !empty($conRow['diagnosis'])) {
                $diagnosisSummary = mb_substr(trim((string) $conRow['diagnosis']), 0, 255);
            }
            if ($followUpDate === '' && !empty($conRow['follow_up_date'])) {
                $followUpDate = (string) $conRow['follow_up_date'];
            }
        }

        $existing = null;
        if ($prescriptionId > 0) {
            $exStmt = $pdo->prepare('SELECT * FROM prescriptions WHERE id = ? FOR UPDATE');
            $exStmt->execute([$prescriptionId]);
            $existing = $exStmt->fetch() ?: null;
            if (!$existing) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Prescription record not found.'];
            }
            if ((int) $existing['doctor_id'] !== $doctorId) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Unauthorized: you may only edit your own prescriptions.'];
            }
            if (!is_prescription_editable($existing, $nowDt)) {
                $pdo->rollBack();
                $createdDate = prescription_created_date($existing) ?? 'an earlier date';
                log_audit(
                    $actorUserId,
                    'prescription_edit_blocked',
                    'prescription',
                    $prescriptionId,
                    sprintf('Blocked edit attempt on locked prescription %s (created %s)', $existing['prescription_number'], $createdDate)
                );
                return [
                    'ok'     => false,
                    'locked' => true,
                    'error'  => sprintf(
                        'Locked – View Only: Prescription %s was created on %s and can no longer be edited or updated.',
                        $existing['prescription_number'],
                        $createdDate
                    ),
                ];
            }
        } elseif ($consultationId !== null) {
            // Prevent accidental same-day duplicate prescriptions for the same consultation;
            // never overwrite an older locked prescription.
            $conRxStmt = $pdo->prepare(
                'SELECT * FROM prescriptions
                 WHERE consultation_id = ? AND doctor_id = ?
                 ORDER BY issued_at DESC, id DESC
                 LIMIT 1
                 FOR UPDATE'
            );
            $conRxStmt->execute([$consultationId, $doctorId]);
            $existingConRx = $conRxStmt->fetch() ?: null;
            if ($existingConRx) {
                if (is_prescription_editable($existingConRx, $nowDt)) {
                    $existing       = $existingConRx;
                    $prescriptionId = (int) $existingConRx['id'];
                } else {
                    $pdo->rollBack();
                    $createdDate = prescription_created_date($existingConRx) ?? 'an earlier date';
                    log_audit(
                        $actorUserId,
                        'prescription_create_blocked',
                        'consultation',
                        $consultationId,
                        sprintf(
                            'Blocked new prescription on consultation #%d with locked prescription %s (created %s)',
                            $consultationId,
                            $existingConRx['prescription_number'],
                            $createdDate
                        )
                    );
                    return [
                        'ok'     => false,
                        'locked' => true,
                        'error'  => sprintf(
                            'Consultation %s already has a locked prescription (%s from %s). Please start a new consultation to issue a new prescription today.',
                            $conRow['consultation_number'] ?: ('#' . $consultationId),
                            $existingConRx['prescription_number'],
                            $createdDate
                        ),
                    ];
                }
            }
        }

        $isUpdate = ($prescriptionId > 0 && $existing !== null);
        if ($isUpdate) {
            $rxNumber = $existing['prescription_number'];
            $upd = $pdo->prepare(
                'UPDATE prescriptions
                 SET consultation_id = ?, patient_id = ?, diagnosis_summary = ?, follow_up_date = ?, notes = ?, doctor_signature = ?
                 WHERE id = ? AND doctor_id = ?'
            );
            $upd->execute([
                $consultationId,
                $patientId,
                $diagnosisSummary !== '' ? mb_substr($diagnosisSummary, 0, 255) : null,
                $followUpDate !== '' ? $followUpDate : null,
                $notes !== '' ? $notes : null,
                mb_substr($doctorSignature, 0, 150),
                $prescriptionId,
                $doctorId,
            ]);

            $delItems = $pdo->prepare('DELETE FROM prescription_items WHERE prescription_id = ?');
            $delItems->execute([$prescriptionId]);
            $savedId = $prescriptionId;
        } else {
            $rxNumber = generate_prescription_number($pdo);
            $ins = $pdo->prepare(
                'INSERT INTO prescriptions
                 (consultation_id, patient_id, doctor_id, prescription_number, diagnosis_summary, follow_up_date, notes, doctor_signature, issued_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $consultationId,
                $patientId,
                $doctorId,
                $rxNumber,
                $diagnosisSummary !== '' ? mb_substr($diagnosisSummary, 0, 255) : null,
                $followUpDate !== '' ? $followUpDate : null,
                $notes !== '' ? $notes : null,
                mb_substr($doctorSignature, 0, 150),
                $issuedAtStr,
            ]);
            $savedId = (int) $pdo->lastInsertId();
        }

        $itemIns = $pdo->prepare(
            'INSERT INTO prescription_items
             (prescription_id, medication_name, strength, dosage, frequency, duration, quantity, food_instruction, instructions)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $librarySavedCount      = 0;
        $librarySkippedDupNames = [];
        $libDupCheckStmt        = $pdo->prepare(
            'SELECT id FROM doctor_medicine_library
             WHERE doctor_id = ? AND LOWER(medicine_name) = LOWER(?) AND LOWER(strength) = LOWER(?)
             LIMIT 1'
        );
        $libInsertStmt          = $pdo->prepare(
            'INSERT INTO doctor_medicine_library
             (doctor_id, medicine_name, strength, dosage, frequency, duration, quantity, food_instruction, special_instructions)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($cleanItems as $ci) {
            $itemIns->execute([
                $savedId,
                $ci['medication_name'],
                $ci['strength'],
                $ci['dosage'],
                $ci['frequency'],
                $ci['duration'],
                $ci['quantity'],
                $ci['food_instruction'],
                $ci['instructions'],
            ]);

            if (!empty($ci['save_to_library'])) {
                $libStrength = (string) ($ci['strength'] ?? '');
                $libDupCheckStmt->execute([$doctorId, $ci['medication_name'], $libStrength]);
                if ($libDupCheckStmt->fetchColumn()) {
                    $librarySkippedDupNames[] = $ci['medication_name'] . ($libStrength !== '' ? ' (' . $libStrength . ')' : '');
                } else {
                    $libInsertStmt->execute([
                        $doctorId,
                        $ci['medication_name'],
                        $libStrength,
                        $ci['dosage'],
                        $ci['frequency'],
                        $ci['duration'],
                        $ci['quantity'],
                        $ci['food_instruction'],
                        $ci['instructions'],
                    ]);
                    $librarySavedCount++;
                }
            }
        }

        // Persist signature preference on doctor profile if changed
        $sigUpd = $pdo->prepare('UPDATE doctors SET signature_text = ? WHERE id = ?');
        $sigUpd->execute([mb_substr($doctorSignature, 0, 150), $doctorId]);

        $pdo->commit();

        log_audit(
            $actorUserId,
            $isUpdate ? 'prescription_updated' : 'prescription_created',
            'prescription',
            $savedId,
            sprintf('%s (%d medicines) for %s %s (%s)', $rxNumber, count($cleanItems), $patient['first_name'], $patient['last_name'], $patient['patient_code'])
        );

        if ($librarySavedCount > 0) {
            log_audit(
                $actorUserId,
                'medicine_library_saved_from_rx',
                'prescription',
                $savedId,
                sprintf('Saved %d medicine template(s) while issuing %s', $librarySavedCount, $rxNumber)
            );
        }

        return [
            'ok'                         => true,
            'id'                         => $savedId,
            'prescription_number'        => $rxNumber,
            'updated'                    => $isUpdate,
            'library_saved_count'        => $librarySavedCount,
            'library_skipped_duplicates' => $librarySkippedDupNames,
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('SAVE_PRESCRIPTION', $e);
        return ['ok' => false, 'error' => 'Unable to save prescription due to a database error.'];
    }
}

/**
 * Returns supported duration units.
 *
 * @return array<string, string>
 */
function duration_unit_options(): array
{
    return [
        'days'   => 'Days',
        'weeks'  => 'Weeks',
        'months' => 'Months',
        'years'  => 'Years',
    ];
}

/**
 * Normalizes a duration unit alias into 'days', 'weeks', 'months', or 'years'.
 */
function normalize_duration_unit(?string $unit): string
{
    $u = strtolower(trim((string) $unit));
    return match ($u) {
        'w', 'wk', 'wks', 'week', 'weeks'     => 'weeks',
        'm', 'mo', 'mos', 'month', 'months'   => 'months',
        'y', 'yr', 'yrs', 'year', 'years'     => 'years',
        default                                => 'days',
    };
}

/**
 * Formats a positive integer duration value and unit into a clean label (e.g. "5 days", "1 week", "2 years").
 */
function format_duration_value(int $value, string $unit): string
{
    $normUnit = normalize_duration_unit($unit);
    $singular = match ($normUnit) {
        'weeks'  => 'week',
        'months' => 'month',
        'years'  => 'year',
        default  => 'day',
    };
    return $value . ' ' . ($value === 1 ? $singular : $normUnit);
}

/**
 * Computes approximate day count for display purposes only (never used to auto-set quantity).
 */
function duration_equivalent_days(?int $value, string $unit): ?int
{
    if ($value === null || $value <= 0) {
        return null;
    }
    return match (normalize_duration_unit($unit)) {
        'weeks'  => $value * 7,
        'months' => $value * 30,
        'years'  => $value * 365,
        default  => $value,
    };
}

/**
 * Parses a stored duration string (e.g. "2 weeks", "5 days", "1 year", or legacy text) into structured parts.
 *
 * @return array{value: ?int, unit: string, text: string, is_custom_text: bool, equivalent_days: ?int}
 */
function parse_duration_parts(?string $raw): array
{
    $clean = normalize_medicine_field($raw);
    if ($clean === '') {
        return [
            'value'           => null,
            'unit'            => 'days',
            'text'            => '',
            'is_custom_text'  => false,
            'equivalent_days' => null,
        ];
    }

    if (preg_match('/^(\d{1,3})\s*(days?|d|weeks?|wks?|w|months?|mos?|mo|m|years?|yrs?|y)?$/i', $clean, $m)) {
        $val = (int) $m[1];
        if ($val > 0) {
            $unit = isset($m[2]) && $m[2] !== '' ? normalize_duration_unit($m[2]) : 'days';
            return [
                'value'           => $val,
                'unit'            => $unit,
                'text'            => format_duration_value($val, $unit),
                'is_custom_text'  => false,
                'equivalent_days' => duration_equivalent_days($val, $unit),
            ];
        }
    }

    return [
        'value'           => null,
        'unit'            => 'days',
        'text'            => $clean,
        'is_custom_text'  => true,
        'equivalent_days' => null,
    ];
}

/**
 * Resolves duration from structured UI fields (duration_value + duration_unit) or fallback duration string.
 *
 * @return array{ok: bool, text?: string, error?: string}
 */
function resolve_duration_input(array $item): array
{
    if (array_key_exists('duration_value', $item)) {
        $rawVal = trim((string) $item['duration_value']);
        if ($rawVal !== '') {
            if (!preg_match('/^\d+$/', $rawVal)) {
                return ['ok' => false, 'error' => 'Duration must be a positive whole number.'];
            }
            $num = (int) $rawVal;
            if ($num < 1 || $num > 999) {
                return ['ok' => false, 'error' => 'Duration must be between 1 and 999.'];
            }
            $unit = normalize_duration_unit((string) ($item['duration_unit'] ?? 'days'));
            return ['ok' => true, 'text' => format_duration_value($num, $unit)];
        }
    }

    $rawDuration = normalize_medicine_field((string) ($item['duration'] ?? ''));
    if ($rawDuration === '') {
        return ['ok' => false, 'error' => 'Duration is required.'];
    }
    $parsed = parse_duration_parts($rawDuration);
    return ['ok' => true, 'text' => $parsed['text']];
}

/**
 * Returns quick quantity suggestions for the prescription form.
 *
 * @return array<int, int>
 */
function quantity_quick_presets(): array
{
    return [5, 6, 10, 12, 14, 15, 20, 30, 60];
}

/**
 * Returns supported quantity units.
 *
 * @return array<string, string>
 */
function quantity_unit_options(): array
{
    return [
        'tablets'  => 'Tablets',
        'capsules' => 'Capsules',
        'ml'       => 'ml',
        'drops'    => 'Drops',
        'bottles'  => 'Bottles',
        'sachets'  => 'Sachets',
        'units'    => 'Units',
    ];
}

/**
 * Normalizes a quantity unit alias into a canonical key from quantity_unit_options().
 */
function normalize_quantity_unit(?string $unit): string
{
    $u = strtolower(trim((string) $unit));
    return match ($u) {
        'tab', 'tabs', 'tablet', 'tablets'        => 'tablets',
        'cap', 'caps', 'capsule', 'capsules'      => 'capsules',
        'ml', 'mls', 'milliliter', 'milliliters'  => 'ml',
        'drop', 'drops', 'gtt', 'gtts'            => 'drops',
        'bottle', 'bottles', 'btl', 'btls'        => 'bottles',
        'sachet', 'sachets', 'pack', 'packs'      => 'sachets',
        'unit', 'units', 'u'                      => 'units',
        default                                   => 'tablets',
    };
}

/**
 * Formats a positive numeric quantity and canonical unit (e.g. "10 Tablets", "100 ml").
 */
function format_quantity_value(string $numericValue, string $unit): string
{
    $numStr = trim($numericValue);
    if (str_contains($numStr, '.')) {
        $numStr = rtrim(rtrim($numStr, '0'), '.');
    }
    if ($numStr === '') {
        $numStr = $numericValue;
    }
    $isOne    = ((float) $numericValue) === 1.0;
    $normUnit = normalize_quantity_unit($unit);
    $label    = match ($normUnit) {
        'tablets'  => $isOne ? 'Tablet' : 'Tablets',
        'capsules' => $isOne ? 'Capsule' : 'Capsules',
        'ml'       => 'ml',
        'drops'    => $isOne ? 'Drop' : 'Drops',
        'bottles'  => $isOne ? 'Bottle' : 'Bottles',
        'sachets'  => $isOne ? 'Sachet' : 'Sachets',
        'units'    => $isOne ? 'Unit' : 'Units',
        default    => 'Tablets',
    };
    return $numStr . ' ' . $label;
}

/**
 * Parses a stored quantity string (e.g. "10 tabs", "100 ml", "2 Bottles") into structured parts.
 *
 * @return array{value: ?string, unit: string, text: string, is_custom_text: bool}
 */
function parse_quantity_parts(?string $raw): array
{
    $clean = normalize_medicine_field($raw);
    if ($clean === '') {
        return [
            'value'          => null,
            'unit'           => 'tablets',
            'text'           => '',
            'is_custom_text' => false,
        ];
    }

    if (preg_match('/^(\d+(?:\.\d{1,2})?)\s*(tabs?|tablets?|caps?|capsules?|mls?|milliliters?|drops?|gtts?|bottles?|btls?|sachets?|packs?|units?|u)?$/i', $clean, $m)) {
        $numFloat = (float) $m[1];
        if ($numFloat > 0) {
            $unit = isset($m[2]) && $m[2] !== '' ? normalize_quantity_unit($m[2]) : 'tablets';
            return [
                'value'          => $m[1],
                'unit'           => $unit,
                'text'           => format_quantity_value($m[1], $unit),
                'is_custom_text' => false,
            ];
        }
    }

    return [
        'value'          => null,
        'unit'           => 'tablets',
        'text'           => $clean,
        'is_custom_text' => true,
    ];
}

/**
 * Resolves optional quantity from structured UI fields (quantity_value + quantity_unit) or fallback string.
 * Never infers quantity from duration.
 *
 * @return array{ok: bool, text: ?string, error?: string}
 */
function resolve_quantity_input(array $item): array
{
    if (array_key_exists('quantity_value', $item)) {
        $rawVal = trim((string) $item['quantity_value']);
        if ($rawVal !== '') {
            if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $rawVal)) {
                return ['ok' => false, 'error' => 'Quantity must be a positive number.'];
            }
            $numFloat = (float) $rawVal;
            if ($numFloat <= 0 || $numFloat > 99999) {
                return ['ok' => false, 'error' => 'Quantity must be greater than 0 and at most 99999.'];
            }
            $unit = normalize_quantity_unit((string) ($item['quantity_unit'] ?? 'tablets'));
            return ['ok' => true, 'text' => format_quantity_value($rawVal, $unit)];
        }
        $fallback = normalize_medicine_field((string) ($item['quantity'] ?? ''));
        if ($fallback === '') {
            return ['ok' => true, 'text' => null];
        }
        $parsed = parse_quantity_parts($fallback);
        return ['ok' => true, 'text' => $parsed['is_custom_text'] ? $fallback : null];
    }

    $rawQty = normalize_medicine_field((string) ($item['quantity'] ?? ''));
    return ['ok' => true, 'text' => $rawQty !== '' ? $rawQty : null];
}

/**
 * Adds calendar months with end-of-month clamping (e.g. Jan 31 + 1 month => Feb 28/29).
 */
function add_calendar_months(DateTimeImmutable $date, int $months): DateTimeImmutable
{
    $year  = (int) $date->format('Y');
    $month = (int) $date->format('n');
    $day   = (int) $date->format('j');

    $totalMonths = ($year * 12) + ($month - 1) + $months;
    $targetYear  = intdiv($totalMonths, 12);
    $targetMonth = ($totalMonths % 12) + 1;
    if ($targetMonth <= 0) {
        $targetMonth += 12;
        $targetYear--;
    }

    $firstOfTarget = $date->setDate($targetYear, $targetMonth, 1);
    $daysInTarget  = (int) $firstOfTarget->format('t');
    $clampedDay    = min($day, $daysInTarget);

    return $date->setDate($targetYear, $targetMonth, $clampedDay);
}

/**
 * Returns quick follow-up date presets and their resolved YYYY-MM-DD dates in APP_TIMEZONE.
 *
 * @return array<int, array{key: string, label: string, date: string}>
 */
function followup_quick_presets(?DateTimeInterface $baseDate = null): array
{
    $tz   = app_timezone();
    $base = $baseDate !== null
        ? DateTimeImmutable::createFromInterface($baseDate)->setTimezone($tz)
        : new DateTimeImmutable('now', $tz);
    $base = $base->setTime(0, 0, 0);

    $specs = [
        ['key' => '3d',  'label' => '3 Days',  'days' => 3],
        ['key' => '5d',  'label' => '5 Days',  'days' => 5],
        ['key' => '7d',  'label' => '7 Days',  'days' => 7],
        ['key' => '10d', 'label' => '10 Days', 'days' => 10],
        ['key' => '14d', 'label' => '14 Days', 'days' => 14],
        ['key' => '1m',  'label' => '1 Month', 'months' => 1],
    ];

    $out = [];
    foreach ($specs as $spec) {
        if (isset($spec['days'])) {
            $dt = $base->add(new DateInterval('P' . $spec['days'] . 'D'));
        } else {
            $dt = add_calendar_months($base, (int) $spec['months']);
        }
        $out[] = [
            'key'   => $spec['key'],
            'label' => $spec['label'],
            'date'  => $dt->format('Y-m-d'),
        ];
    }

    return $out;
}

/**
 * Validates a follow-up YYYY-MM-DD date in APP_TIMEZONE (calendar validity and optional minimum date).
 *
 * @return array{ok: bool, date: ?string, error?: string}
 */
function validate_followup_date(string $rawDate, ?DateTimeInterface $minDate = null): array
{
    $clean = trim($rawDate);
    if ($clean === '') {
        return ['ok' => true, 'date' => null];
    }

    $tz  = app_timezone();
    $fdt = DateTimeImmutable::createFromFormat('!Y-m-d', $clean, $tz);
    if (!$fdt || $fdt->format('Y-m-d') !== $clean) {
        return ['ok' => false, 'date' => null, 'error' => 'Follow-up date must be a valid YYYY-MM-DD calendar date.'];
    }

    if ($minDate !== null) {
        $minDay = DateTimeImmutable::createFromInterface($minDate)->setTimezone($tz)->format('Y-m-d');
        if ($clean < $minDay) {
            return ['ok' => false, 'date' => null, 'error' => sprintf('Follow-up date cannot be earlier than %s.', $minDay)];
        }
    }

    return ['ok' => true, 'date' => $clean];
}

/**
 * Normalizes spacing in medicine text fields for clean storage and duplicate checks.
 */
function normalize_medicine_field(?string $value): string
{
    $trimmed = trim((string) $value);
    if ($trimmed === '') {
        return '';
    }
    return preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
}

/**
 * Formats a single medicine library row for JSON/UI consumption.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function format_medicine_library_row(array $row): array
{
    $foodCode = (string) ($row['food_instruction'] ?? 'after_food');
    $durParts = parse_duration_parts((string) ($row['duration'] ?? ''));
    $qtyParts = parse_quantity_parts((string) ($row['quantity'] ?? ''));

    return [
        'id'                       => (int) $row['id'],
        'doctor_id'                => (int) $row['doctor_id'],
        'medicine_name'            => (string) $row['medicine_name'],
        'strength'                 => (string) ($row['strength'] ?? ''),
        'dosage'                   => (string) $row['dosage'],
        'frequency'                => (string) $row['frequency'],
        'duration'                 => (string) $row['duration'],
        'duration_value'           => $durParts['value'],
        'duration_unit'            => $durParts['unit'],
        'duration_is_custom'       => $durParts['is_custom_text'],
        'duration_equivalent_days' => $durParts['equivalent_days'],
        'quantity'                 => (string) ($row['quantity'] ?? ''),
        'quantity_value'           => $qtyParts['value'],
        'quantity_unit'            => $qtyParts['unit'],
        'quantity_is_custom'       => $qtyParts['is_custom_text'],
        'food_instruction'         => $foodCode,
        'food_label'               => food_instruction_label($foodCode),
        'special_instructions'     => (string) ($row['special_instructions'] ?? ''),
        'created_at'               => (string) ($row['created_at'] ?? ''),
        'updated_at'               => (string) ($row['updated_at'] ?? ''),
    ];
}

/**
 * Counts a doctor's saved medicine templates matching an optional search query.
 */
function count_doctor_medicine_library(PDO $pdo, int $doctorId, string $search = ''): int
{
    if ($doctorId <= 0) {
        return 0;
    }

    $sql    = 'SELECT COUNT(*) FROM doctor_medicine_library WHERE doctor_id = ?';
    $params = [$doctorId];

    $cleanSearch = normalize_medicine_field($search);
    if ($cleanSearch !== '') {
        $like     = '%' . $cleanSearch . '%';
        $sql     .= ' AND (medicine_name LIKE ? OR strength LIKE ? OR dosage LIKE ? OR frequency LIKE ? OR special_instructions LIKE ?)';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Searches/lists saved medicine templates owned exclusively by the given doctor.
 *
 * @return array<int, array<string, mixed>>
 */
function get_doctor_medicine_library(
    PDO $pdo,
    int $doctorId,
    string $search = '',
    int $limit = 50,
    int $offset = 0
): array {
    if ($doctorId <= 0) {
        return [];
    }

    $limit  = max(1, min(200, $limit));
    $offset = max(0, $offset);

    $cleanSearch = normalize_medicine_field($search);
    if ($cleanSearch !== '') {
        $like   = '%' . $cleanSearch . '%';
        $prefix = $cleanSearch . '%';
        $stmt   = $pdo->prepare(
            "SELECT *
             FROM doctor_medicine_library
             WHERE doctor_id = ?
               AND (medicine_name LIKE ? OR strength LIKE ? OR dosage LIKE ? OR frequency LIKE ? OR special_instructions LIKE ?)
             ORDER BY
               CASE WHEN medicine_name LIKE ? THEN 0 ELSE 1 END ASC,
               medicine_name ASC,
               strength ASC,
               id ASC
             LIMIT $limit OFFSET $offset"
        );
        $stmt->execute([$doctorId, $like, $like, $like, $like, $like, $prefix]);
    } else {
        $stmt = $pdo->prepare(
            "SELECT *
             FROM doctor_medicine_library
             WHERE doctor_id = ?
             ORDER BY medicine_name ASC, strength ASC, id ASC
             LIMIT $limit OFFSET $offset"
        );
        $stmt->execute([$doctorId]);
    }

    return array_map('format_medicine_library_row', $stmt->fetchAll());
}

/**
 * Fetches a single medicine template owned by the specified doctor (enforces doctor ownership).
 *
 * @return array<string, mixed>|null
 */
function get_doctor_medicine_template(PDO $pdo, int $doctorId, int $templateId): ?array
{
    if ($doctorId <= 0 || $templateId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT * FROM doctor_medicine_library WHERE id = ? AND doctor_id = ? LIMIT 1'
    );
    $stmt->execute([$templateId, $doctorId]);
    $row = $stmt->fetch();
    return $row ? format_medicine_library_row($row) : null;
}

/**
 * Creates or updates a medicine template in a doctor's personal library with duplicate protection.
 *
 * @return array{ok: bool, id?: int, updated?: bool, duplicate?: bool, existing_id?: int, template?: array<string, mixed>, error?: string}
 */
function save_doctor_medicine_template(PDO $pdo, array $data, int $doctorId, int $actorUserId): array
{
    if ($doctorId <= 0) {
        return ['ok' => false, 'error' => 'Doctor profile is required to manage a medicine library.'];
    }

    $templateId          = (int) ($data['template_id'] ?? ($data['id'] ?? 0));
    $medicineName        = normalize_medicine_field((string) ($data['medicine_name'] ?? ($data['medication_name'] ?? '')));
    $strength            = normalize_medicine_field((string) ($data['strength'] ?? ''));
    $dosage              = normalize_medicine_field((string) ($data['dosage'] ?? ''));
    $frequency           = normalize_medicine_field((string) ($data['frequency'] ?? ''));
    $durResolved         = resolve_duration_input($data);
    $qtyResolved         = resolve_quantity_input($data);
    $foodInstruction     = trim((string) ($data['food_instruction'] ?? 'after_food'));
    $specialInstructions = trim((string) ($data['special_instructions'] ?? ($data['instructions'] ?? '')));

    if ($medicineName === '' || mb_strlen($medicineName) > 150) {
        return ['ok' => false, 'error' => 'Medicine name is required (maximum 150 characters).'];
    }
    if (mb_strlen($strength) > 60) {
        return ['ok' => false, 'error' => 'Strength must be 60 characters or fewer.'];
    }
    if ($dosage === '' || mb_strlen($dosage) > 80) {
        return ['ok' => false, 'error' => 'Dosage is required (maximum 80 characters).'];
    }
    if ($frequency === '' || mb_strlen($frequency) > 80) {
        return ['ok' => false, 'error' => 'Frequency is required (maximum 80 characters).'];
    }
    if (!$durResolved['ok']) {
        return ['ok' => false, 'error' => $durResolved['error'] ?? 'Duration is required.'];
    }
    $duration = (string) $durResolved['text'];
    if (mb_strlen($duration) > 80) {
        return ['ok' => false, 'error' => 'Duration must be 80 characters or fewer.'];
    }
    if (!$qtyResolved['ok']) {
        return ['ok' => false, 'error' => $qtyResolved['error'] ?? 'Quantity is invalid.'];
    }
    $quantity = (string) ($qtyResolved['text'] ?? '');
    if (mb_strlen($quantity) > 40) {
        return ['ok' => false, 'error' => 'Quantity must be 40 characters or fewer.'];
    }
    if (mb_strlen($specialInstructions) > 255) {
        return ['ok' => false, 'error' => 'Special instructions must be 255 characters or fewer.'];
    }

    $allowedFood = array_keys(food_instruction_options());
    if (!in_array($foodInstruction, $allowedFood, true)) {
        $foodInstruction = 'after_food';
    }

    $quantityVal     = $quantity !== '' ? $quantity : null;
    $instructionsVal = $specialInstructions !== '' ? $specialInstructions : null;

    try {
        if ($templateId > 0) {
            $ownStmt = $pdo->prepare('SELECT id FROM doctor_medicine_library WHERE id = ? AND doctor_id = ? LIMIT 1');
            $ownStmt->execute([$templateId, $doctorId]);
            if (!$ownStmt->fetch()) {
                return ['ok' => false, 'error' => 'Medicine template not found or access denied.'];
            }

            $dupStmt = $pdo->prepare(
                'SELECT id FROM doctor_medicine_library
                 WHERE doctor_id = ? AND LOWER(medicine_name) = LOWER(?) AND LOWER(strength) = LOWER(?) AND id != ?
                 LIMIT 1'
            );
            $dupStmt->execute([$doctorId, $medicineName, $strength, $templateId]);
            $dupId = $dupStmt->fetchColumn();
            if ($dupId) {
                $label = $medicineName . ($strength !== '' ? ' (' . $strength . ')' : '');
                return [
                    'ok'          => false,
                    'duplicate'   => true,
                    'existing_id' => (int) $dupId,
                    'error'       => sprintf('Duplicate entry prevented: "%s" already exists in your medicine library.', $label),
                ];
            }

            $updStmt = $pdo->prepare(
                'UPDATE doctor_medicine_library
                 SET medicine_name = ?, strength = ?, dosage = ?, frequency = ?, duration = ?,
                     quantity = ?, food_instruction = ?, special_instructions = ?
                 WHERE id = ? AND doctor_id = ?'
            );
            $updStmt->execute([
                $medicineName,
                $strength,
                $dosage,
                $frequency,
                $duration,
                $quantityVal,
                $foodInstruction,
                $instructionsVal,
                $templateId,
                $doctorId,
            ]);

            $savedTemplate = get_doctor_medicine_template($pdo, $doctorId, $templateId);
            log_audit(
                $actorUserId,
                'medicine_template_updated',
                'doctor_medicine_library',
                $templateId,
                sprintf('Updated medicine template: %s%s', $medicineName, $strength !== '' ? ' (' . $strength . ')' : '')
            );

            return [
                'ok'       => true,
                'id'       => $templateId,
                'updated'  => true,
                'template' => $savedTemplate,
            ];
        }

        $dupStmt = $pdo->prepare(
            'SELECT id FROM doctor_medicine_library
             WHERE doctor_id = ? AND LOWER(medicine_name) = LOWER(?) AND LOWER(strength) = LOWER(?)
             LIMIT 1'
        );
        $dupStmt->execute([$doctorId, $medicineName, $strength]);
        $dupId = $dupStmt->fetchColumn();
        if ($dupId) {
            $label = $medicineName . ($strength !== '' ? ' (' . $strength . ')' : '');
            return [
                'ok'          => false,
                'duplicate'   => true,
                'existing_id' => (int) $dupId,
                'error'       => sprintf('Duplicate entry prevented: "%s" is already saved in your medicine library.', $label),
            ];
        }

        $insStmt = $pdo->prepare(
            'INSERT INTO doctor_medicine_library
             (doctor_id, medicine_name, strength, dosage, frequency, duration, quantity, food_instruction, special_instructions)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insStmt->execute([
            $doctorId,
            $medicineName,
            $strength,
            $dosage,
            $frequency,
            $duration,
            $quantityVal,
            $foodInstruction,
            $instructionsVal,
        ]);
        $newId         = (int) $pdo->lastInsertId();
        $savedTemplate = get_doctor_medicine_template($pdo, $doctorId, $newId);

        log_audit(
            $actorUserId,
            'medicine_template_created',
            'doctor_medicine_library',
            $newId,
            sprintf('Saved medicine template: %s%s', $medicineName, $strength !== '' ? ' (' . $strength . ')' : '')
        );

        return [
            'ok'       => true,
            'id'       => $newId,
            'updated'  => false,
            'template' => $savedTemplate,
        ];
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000' || ((int) ($e->errorInfo[1] ?? 0) === 1062)) {
            $label = $medicineName . ($strength !== '' ? ' (' . $strength . ')' : '');
            return [
                'ok'        => false,
                'duplicate' => true,
                'error'     => sprintf('Duplicate entry prevented: "%s" is already saved in your medicine library.', $label),
            ];
        }
        app_log_error('SAVE_MEDICINE_TEMPLATE', $e);
        return ['ok' => false, 'error' => 'Unable to save medicine template due to a database error.'];
    }
}

/**
 * Deletes a medicine template strictly owned by the given doctor.
 *
 * @return array{ok: bool, error?: string}
 */
function delete_doctor_medicine_template(PDO $pdo, int $doctorId, int $templateId, int $actorUserId): array
{
    if ($doctorId <= 0 || $templateId <= 0) {
        return ['ok' => false, 'error' => 'Invalid medicine template selection.'];
    }

    try {
        $existing = get_doctor_medicine_template($pdo, $doctorId, $templateId);
        if (!$existing) {
            return ['ok' => false, 'error' => 'Medicine template not found or access denied.'];
        }

        $delStmt = $pdo->prepare('DELETE FROM doctor_medicine_library WHERE id = ? AND doctor_id = ? LIMIT 1');
        $delStmt->execute([$templateId, $doctorId]);
        if ($delStmt->rowCount() === 0) {
            return ['ok' => false, 'error' => 'Medicine template not found or access denied.'];
        }

        log_audit(
            $actorUserId,
            'medicine_template_deleted',
            'doctor_medicine_library',
            $templateId,
            sprintf(
                'Deleted medicine template: %s%s',
                $existing['medicine_name'],
                $existing['strength'] !== '' ? ' (' . $existing['strength'] . ')' : ''
            )
        );

        return ['ok' => true];
    } catch (PDOException $e) {
        app_log_error('DELETE_MEDICINE_TEMPLATE', $e);
        return ['ok' => false, 'error' => 'Unable to delete medicine template due to a database error.'];
    }
}
