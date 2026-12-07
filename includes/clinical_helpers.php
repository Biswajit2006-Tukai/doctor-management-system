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
        $fdt = DateTimeImmutable::createFromFormat('Y-m-d', $followUpDate);
        if (!$fdt || $fdt->format('Y-m-d') !== $followUpDate) {
            return ['ok' => false, 'error' => 'Follow-up date must be a valid YYYY-MM-DD date.'];
        }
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
        $medName   = trim((string) ($item['medication_name'] ?? ''));
        $dosage    = trim((string) ($item['dosage'] ?? ''));
        $frequency = trim((string) ($item['frequency'] ?? ''));
        $duration  = trim((string) ($item['duration'] ?? ''));
        $quantity  = trim((string) ($item['quantity'] ?? ''));
        $food      = trim((string) ($item['food_instruction'] ?? 'after_food'));
        $inst      = trim((string) ($item['instructions'] ?? ''));

        // Skip completely blank trailing rows
        if ($medName === '' && $dosage === '' && $frequency === '' && $duration === '' && $quantity === '' && $inst === '') {
            continue;
        }
        if ($medName === '' || $dosage === '' || $frequency === '' || $duration === '') {
            return ['ok' => false, 'error' => sprintf('Medicine row #%d requires medicine name, dosage, frequency, and duration.', $idx + 1)];
        }
        if (!in_array($food, $allowedFood, true)) {
            $food = 'after_food';
        }

        $cleanItems[] = [
            'medication_name'  => mb_substr($medName, 0, 150),
            'dosage'           => mb_substr($dosage, 0, 80),
            'frequency'        => mb_substr($frequency, 0, 80),
            'duration'         => mb_substr($duration, 0, 80),
            'quantity'         => $quantity !== '' ? mb_substr($quantity, 0, 40) : null,
            'food_instruction' => $food,
            'instructions'     => $inst !== '' ? mb_substr($inst, 0, 255) : null,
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
             (prescription_id, medication_name, dosage, frequency, duration, quantity, food_instruction, instructions)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($cleanItems as $ci) {
            $itemIns->execute([
                $savedId,
                $ci['medication_name'],
                $ci['dosage'],
                $ci['frequency'],
                $ci['duration'],
                $ci['quantity'],
                $ci['food_instruction'],
                $ci['instructions'],
            ]);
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

        return [
            'ok'                  => true,
            'id'                  => $savedId,
            'prescription_number' => $rxNumber,
            'updated'             => $isUpdate,
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log_error('SAVE_PRESCRIPTION', $e);
        return ['ok' => false, 'error' => 'Unable to save prescription due to a database error.'];
    }
}
